<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\IdentityProof;

use OC\Files\AppData\Factory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

class Manager {
	private IAppData $appData;

	protected ICache $cache;

	public function __construct(
		Factory $appDataFactory,
		private ICrypto $crypto,
		private IConfig $config,
		private LoggerInterface $logger,
		private ICacheFactory $cacheFactory,
		private ILockingProvider $lockingProvider,
	) {
		$this->appData = $appDataFactory->get('identityproof');
		$this->cache = $this->cacheFactory->createDistributed('identityproof::');
	}

	/**
	 * Generate a public and private key pair using OpenSSL.
	 *
	 * @param array{algorithm?: string, bits?: int, type?: int} $options
	 *        OpenSSL digest algorithm, private key size, and key type.
	 * @return array{string, string} PEM-encoded public and private keys, respectively.
	 * @throws \RuntimeException if OpenSSL fails to generate or export the key.
	 */
	protected function generateKeyPair(array $options = []): array {
		$config = [
			'digest_alg' => $options['algorithm'] ?? 'sha512',
			'private_key_bits' => $options['bits'] ?? 2048,
			'private_key_type' => $options['type'] ?? OPENSSL_KEYTYPE_RSA,
		];

		$res = openssl_pkey_new($config);
		if ($res === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		if (openssl_pkey_export($res, $privateKey, null, $config) === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		$publicKey = openssl_pkey_get_details($res);
		$publicKey = $publicKey['key'];

		return [$publicKey, $privateKey];
	}

	/**
	 * Generate a key pair for an ID, overwriting any existing pair.
	 *
	 * @param string $id key ID
	 * @param array{algorithm?: string, bits?: int, type?: int} $options See generateKeyPair().
	 * @throws \RuntimeException if OpenSSL fails to generate or export the key.
	 *
	 * @TODO: check/document exceptions
	 */
	protected function generateKey(string $id, array $options = []): Key {
		[$publicKey, $privateKey] = $this->generateKeyPair($options);
		return $this->storeKey($id, $publicKey, $privateKey);
	}

	private function storeKey(string $id, string $publicKey, string $privateKey): Key {
		$encryptedPrivateKey = $this->crypto->encrypt($privateKey);
		$folder = $this->appData->newFolder($id);
		$folder->newFile('private', $encryptedPrivateKey);
		$folder->newFile('public', $publicKey);

		$this->invalidateCachedKey($id);
		return new Key($publicKey, $privateKey);
	}

	/**
	 * Return the key pair for an ID, generating it if its folder is absent.
	 *
	 * An incomplete stored pair or a storage or decryption failure is
	 * propagated; it does not cause an existing identity to be replaced.
	 */
	protected function retrieveKey(string $id): Key {
		$cached = $this->readCachedKey($id);
		if ($cached !== null) {
			return $cached;
		}

		return $this->withKeyLock($id, function () use ($id): Key {
			// Another worker may have filled the cache while we waited.
			$cached = $this->readCachedKey($id);
			if ($cached !== null) {
				return $cached;
			}

			$root = $this->appData->getFolder('/');
			try {
				// Look up the child directly: AppData caches missing folders.
				$folder = $root->getFolder($id);
			} catch (NotFoundException) {
				return $this->generateKey($id);
			}

			$privateKey = $folder->getFile('private')->getContent();
			$publicKey = $folder->getFile('public')->getContent();
			$decryptedPrivateKey = $this->crypto->decrypt($privateKey);

			try {
				if (!$this->cache->set('pair-v1:' . $id, [$publicKey, $privateKey], 60)) {
					$this->logger->debug('Identity proof key pair was not cached');
				}
			} catch (\Exception $e) {
				$this->logger->warning('Could not cache identity proof key pair', ['exception' => $e]);
			}
			return new Key($publicKey, $decryptedPrivateKey);
		});
	}

	private function readCachedKey(string $id): ?Key {
		try {
			$pair = $this->cache->get('pair-v1:' . $id);
			if ($pair === null) {
				return null;
			}

			if (!is_array($pair) || !is_string($pair[0] ?? null) || !is_string($pair[1] ?? null)) {
				$this->logger->warning('Invalid cached identity proof key pair');
				return null;
			}

			$privateKey = $pair[1];
			$publicKey = $pair[0];
			$decryptedPrivateKey = $this->crypto->decrypt($privateKey);

			return new Key($publicKey, $decryptedPrivateKey);
		} catch (\Exception $e) {
			$this->logger->warning('Could not read cached identity proof key pair', ['exception' => $e]);
			return null;
		}
	}

	private function invalidateCachedKey(string $id): void {
		try {
			$this->cache->remove('pair-v1:' . $id);
		} catch (\Exception $e) {
			$this->logger->warning('Could not invalidate cached identity proof key pair', ['exception' => $e]);
		}
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private function withKeyLock(string $id, callable $callback): mixed {
		$lock = hash('sha256', 'identityproof/' . $id);
		for ($attempt = 0; ; $attempt++) {
			try {
				$this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
				break;
			} catch (LockedException $e) {
				if ($attempt >= 40) {
					throw $e;
				}
				usleep(25_000);
			}
		}

		try {
			return $callback();
		} finally {
			$this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Get public and private key for $user
	 *
	 * @throws \RuntimeException
	 */
	public function getKey(IUser $user): Key {
		$uid = $user->getUID();
		return $this->retrieveKey('user-' . $uid);
	}

	/**
	 * Set public key for $user
	 */
	public function setPublicKey(IUser $user, string $publicKey): void {
		$id = 'user-' . $user->getUID();

		$this->withKeyLock($id, function () use ($id, $publicKey): void {
			$this->getKeyFolder($id)->newFile('public', $publicKey);
			$this->invalidateCachedKey($id);
		});
	}

	/**
	 * Get instance wide public and private key
	 *
	 * @throws \RuntimeException
	 */
	public function getSystemKey(): Key {
		$instanceId = $this->config->getSystemValue('instanceid', null);
		if ($instanceId === null) {
			throw new \RuntimeException('no instance id!');
		}
		return $this->retrieveKey('system-' . $instanceId);
	}

	/**
	 * Check that both key files exist, without validating their contents.
	 */
	public function hasAppKey(string $app, string $name): bool {
		$id = $this->generateAppKeyId($app, $name);
		try {
			$folder = $this->getKeyFolder($id);
			return ($folder->fileExists('public') && $folder->fileExists('private'));
		} catch (NotFoundException) {
			return false;
		}
	}

	public function getAppKey(string $app, string $name): Key {
		return $this->retrieveKey($this->generateAppKeyId($app, $name));
	}

	public function generateAppKey(string $app, string $name, array $options = []): Key {
		$id = $this->generateAppKeyId($app, $name);
		return $this->withKeyLock($id, fn (): Key => $this->generateKey($id, $options));
	}

	/**
	 * Generate an ECDSA P-256 (prime256v1, SECG/JOSE ES256 curve) key pair.
	 * Returns a Key containing PEM-encoded public and private keys and
	 * overwrites any existing pair. The private key is encrypted in AppData.
	 *
	 * @throws \RuntimeException
	 */
	public function generateEcdsaP256AppKey(string $app, string $name): Key {
		$res = openssl_pkey_new([
			'private_key_type' => OPENSSL_KEYTYPE_EC,
			'curve_name' => 'prime256v1',
		]);
		if ($res === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}
		if (openssl_pkey_export($res, $privateKey) === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}
		$details = openssl_pkey_get_details($res);
		if ($details === false || !isset($details['key'])) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}
		$publicKey = $details['key'];

		$id = $this->generateAppKeyId($app, $name);
		return $this->withKeyLock($id, fn (): Key => $this->storeKey($id, $publicKey, $privateKey));
	}

	public function deleteAppKey(string $app, string $name): bool {
		$id = $this->generateAppKeyId($app, $name);

		return $this->withKeyLock($id, function () use ($id): bool {
			try {
				$folder = $this->getKeyFolder($id);
			} catch (NotFoundException) {
				$this->invalidateCachedKey($id);
				return false;
			}
			$folder->delete();
			$this->invalidateCachedKey($id);
			return true;
		});
	}

	private function getKeyFolder(string $id): ISimpleFolder {
		return $this->appData->getFolder('/')->getFolder($id);
	}

	private function generateAppKeyId(string $app, string $name): string {
		return 'app-' . $app . '-' . $name;
	}

	private function logOpensslError(): void {
		$errors = [];
		while ($error = openssl_error_string()) {
			$errors[] = $error;
		}
		$this->logger->critical('Something is wrong with your openssl setup: ' . implode(', ', $errors));
	}
}
