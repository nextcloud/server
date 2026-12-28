<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token;

use OC\Authentication\Exceptions\ExpiredTokenException;
use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Exceptions\PasswordlessTokenException;
use OC\Authentication\Exceptions\TokenMaxLifetimeExpiredException;
use OC\Authentication\Exceptions\TokenPasswordExpiredException;
use OC\Authentication\Exceptions\WipeTokenException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Events\TokenInvalidatedEvent;
use OCP\Authentication\Token\IToken as OCPIToken;
use OCP\Cache\CappedMemoryCache;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Security\IHasher;
use Psr\Log\LoggerInterface;

class PublicKeyTokenProvider implements IProvider {
	public const TOKEN_MIN_LENGTH = 22;

	/** Token cache TTL in seconds */
	private const int TOKEN_CACHE_TTL = 10;

	/**
	 * Maximum plaintext size for a 2048-bit RSA key using OAEP with SHA-1:
	 * 256 - (2 * 20) - 2 = 214 bytes.
	 */
	private const int RSA_2048_OAEP_MAX_PLAINTEXT_LENGTH = 214;

	use TTransactional;

	/** @var ICache */
	private $cache;

	/**
	 * Results of password hash checks done during this request, so that the
	 * same (deliberately slow) check is not repeated within one login.
	 *
	 * Maps a password hash to [password fingerprint, matches]. The fingerprint
	 * is an HMAC with a per-instance random key, so the plain password is
	 * never kept here.
	 *
	 * Bounded so a request that touches many passwords cannot grow it without
	 * limit; the oldest entries are evicted once the cap is reached.
	 *
	 * @var CappedMemoryCache<array{0: string, 1: bool}>
	 */
	private CappedMemoryCache $passwordHashChecks;
	private ?string $passwordHashCheckKey = null;

	public function __construct(
		private PublicKeyTokenMapper $mapper,
		private ICrypto $crypto,
		private IConfig $config,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private ITimeFactory $time,
		private IHasher $hasher,
		ICacheFactory $cacheFactory,
		private IEventDispatcher $eventDispatcher,
	) {
		$this->cache = $cacheFactory->isLocalCacheAvailable()
			? $cacheFactory->createLocal('authtoken_')
			: $cacheFactory->createInMemory();
		$this->passwordHashChecks = new CappedMemoryCache(16);
	}

	/**
	 * {@inheritDoc}
	 */
	#[\Override]
	public function generateToken(string $token,
		string $uid,
		string $loginName,
		?string $password,
		string $name,
		int $type = OCPIToken::TEMPORARY_TOKEN,
		int $remember = OCPIToken::DO_NOT_REMEMBER,
		?array $scope = null,
		?int $expires = null,
		?TokenOrigin $origin = null,
	): OCPIToken {
		if (strlen($token) < self::TOKEN_MIN_LENGTH) {
			$exception = new InvalidTokenException('Token is too short, minimum of ' . self::TOKEN_MIN_LENGTH . ' characters is required, ' . strlen($token) . ' characters given');
			$this->logger->error('Invalid token provided when generating new token', ['exception' => $exception]);
			throw $exception;
		}

		if (mb_strlen($name) > 128) {
			$name = mb_substr($name, 0, 120) . '…';
		}

		// We need to check against one old token to see if there is a password
		// hash that we can reuse for detecting outdated passwords
		$randomOldToken = $this->mapper->getFirstTokenForUser($uid);
		$oldTokenMatches = $randomOldToken && $randomOldToken->getPasswordHash() && $password !== null && $this->verifyPasswordHash($password, $randomOldToken->getPasswordHash());

		// Reuse the matching hash instead of computing a new one that would be discarded
		$dbToken = $this->newToken($token, $uid, $loginName, $password, $name, $type, $remember, $expires,
			$oldTokenMatches ? $randomOldToken->getPasswordHash() : null);
		$dbToken->setOrigin($origin?->value);

		if ($scope !== null) {
			$dbToken->setScope($scope);
		}

		$this->mapper->insert($dbToken);

		if (!$oldTokenMatches && $password !== null) {
			$this->updatePasswords($uid, $password);
		}

		// Add the token to the cache
		$this->cacheToken($dbToken);

		return $dbToken;
	}

	#[\Override]
	public function getToken(string $tokenId, bool $allowReadFromCache = true): OCPIToken {
		/**
		 * Token length: 72
		 * @see \OC\Core\Controller\ClientFlowLoginController::generateAppPassword
		 * @see \OC\Core\Controller\AppPasswordController::getAppPassword
		 * @see \OC\Core\Command\User\AddAppPassword::execute
		 * @see \OC\Core\Service\LoginFlowV2Service::flowDone
		 * @see \OCA\Talk\MatterbridgeManager::generatePassword
		 * @see \OCA\Preferred_Providers\Controller\PasswordController::generateAppPassword
		 * @see \OCA\GlobalSiteSelector\TokenHandler::generateAppPassword
		 *
		 * Token length: 22-256 - https://www.php.net/manual/en/session.configuration.php#ini.session.sid-length
		 * @see \OC\User\Session::createSessionToken
		 *
		 * Token length: 29
		 * @see \OCA\Settings\Controller\AuthSettingsController::generateRandomDeviceToken
		 * @see \OCA\Registration\Service\RegistrationService::generateAppPassword
		 */
		if (strlen($tokenId) < self::TOKEN_MIN_LENGTH) {
			throw new InvalidTokenException('Token is too short for a generated token, should be the password during basic auth');
		}

		$tokenHash = $this->hashToken($tokenId);
		if ($allowReadFromCache) {
			if ($token = $this->getTokenFromCache($tokenHash)) {
				$this->checkToken($token);
				return $token;
			}
		}

		try {
			$token = $this->mapper->getToken($tokenHash);
			$this->cacheToken($token);
		} catch (DoesNotExistException $ex) {
			try {
				$token = $this->mapper->getToken($this->hashTokenWithEmptySecret($tokenId));
				$token = $this->rotate($token, $tokenId, $tokenId);
			} catch (DoesNotExistException) {
				$this->cacheInvalidHash($tokenHash);
				throw new InvalidTokenException('Token does not exist: ' . $ex->getMessage(), 0, $ex);
			}
		}

		$this->checkToken($token);

		return $token;
	}

	/**
	 * @throws InvalidTokenException when token doesn't exist
	 */
	private function getTokenFromCache(string $tokenHash): ?PublicKeyToken {
		$serializedToken = $this->cache->get($tokenHash);
		if ($serializedToken === false) {
			return null;
		}

		if ($serializedToken === null) {
			return null;
		}

		$token = unserialize($serializedToken, [
			'allowed_classes' => [PublicKeyToken::class],
		]);

		return $token instanceof PublicKeyToken ? $token : null;
	}

	private function cacheToken(PublicKeyToken $token): void {
		$this->cache->set($token->getToken(), serialize($token), self::TOKEN_CACHE_TTL);
	}

	private function cacheInvalidHash(string $tokenHash): void {
		// Invalid entries can be kept longer in cache since it’s unlikely to reuse them
		$this->cache->set($tokenHash, false, self::TOKEN_CACHE_TTL * 2);
	}

	#[\Override]
	public function getTokenById(int $tokenId): OCPIToken {
		try {
			$token = $this->mapper->getTokenById($tokenId);
		} catch (DoesNotExistException $ex) {
			throw new InvalidTokenException("Token with ID $tokenId does not exist: " . $ex->getMessage(), 0, $ex);
		}

		$this->checkToken($token);

		return $token;
	}

	private function checkToken($token): void {
		if ($token->getType() === OCPIToken::WIPE_TOKEN) {
			throw new WipeTokenException($token);
		}

		// Checked before expires: OAuth2 refreshes tokens that are only past their expires date
		if ($token instanceof PublicKeyToken && (int)$token->getMaxExpires() !== 0 && $token->getMaxExpires() < $this->time->getTime()) {
			throw new TokenMaxLifetimeExpiredException($token);
		}

		if ((int)$token->getExpires() !== 0 && $token->getExpires() < $this->time->getTime()) {
			throw new ExpiredTokenException($token);
		}

		if ($token->getPasswordInvalid() === true) {
			//The password is invalid we should throw an TokenPasswordExpiredException
			throw new TokenPasswordExpiredException($token);
		}
	}

	#[\Override]
	public function renewSessionToken(string $oldSessionId, string $sessionId): OCPIToken {
		return $this->atomic(function () use ($oldSessionId, $sessionId) {
			$token = $this->getToken($oldSessionId, allowReadFromCache:false);

			if (!($token instanceof PublicKeyToken)) {
				throw new InvalidTokenException('Invalid token type');
			}

			$password = null;
			if (!is_null($token->getPassword())) {
				$privateKey = $this->decrypt($token->getPrivateKey(), $oldSessionId);
				$password = $this->decryptPassword($token->getPassword(), $privateKey);
			}

			$scope = $token->getScope() === '' ? null : $token->getScopeAsArray();
			$newToken = $this->generateToken(
				$sessionId,
				$token->getUID(),
				$token->getLoginName(),
				$password,
				$token->getName(),
				OCPIToken::TEMPORARY_TOKEN,
				$token->getRemember(),
				$scope,
				$token->getExpires(),
			);
			$this->cacheToken($newToken);

			// Pending second factors are tracked by token id
			// @see \OC\Authentication\TwoFactorAuth\Manager::needsSecondFactor()
			$uid = $token->getUID();
			$oldId = (string)$token->getId();
			if (in_array($oldId, $this->config->getUserKeys($uid, 'login_token_2fa'), true)) {
				$pendingSince = $this->config->getUserValue($uid, 'login_token_2fa', $oldId);
				$this->config->setUserValue($uid, 'login_token_2fa', (string)$newToken->getId(), $pendingSince);
				$this->config->deleteUserValue($uid, 'login_token_2fa', $oldId);
			}

			$this->cacheInvalidHash($token->getToken());
			$this->mapper->delete($token);

			return $newToken;
		}, $this->db);
	}

	#[\Override]
	public function invalidateToken(string $token) {
		$tokenHash = $this->hashToken($token);
		$tokenEntry = null;
		try {
			$tokenEntry = $this->mapper->getToken($tokenHash);
		} catch (DoesNotExistException) {
		}
		$this->mapper->invalidate($this->hashToken($token));
		$this->mapper->invalidate($this->hashTokenWithEmptySecret($token));
		$this->cacheInvalidHash($tokenHash);
		if ($tokenEntry !== null) {
			$this->eventDispatcher->dispatchTyped(new TokenInvalidatedEvent($tokenEntry));
		}
	}

	#[\Override]
	public function invalidateTokenById(string $uid, int $id) {
		$token = $this->mapper->getTokenById($id);
		if ($token->getUID() !== $uid) {
			return;
		}
		$this->mapper->invalidate($token->getToken());
		$this->cacheInvalidHash($token->getToken());
		$this->eventDispatcher->dispatchTyped(new TokenInvalidatedEvent($token));
	}

	#[\Override]
	public function invalidateOldTokens() {
		$olderThan = $this->time->getTime() - $this->config->getSystemValueInt('session_lifetime', 60 * 60 * 24);
		$this->logger->debug('Invalidating session tokens older than ' . date('c', $olderThan), ['app' => 'cron']);
		$this->mapper->invalidateOld($olderThan, OCPIToken::TEMPORARY_TOKEN, OCPIToken::DO_NOT_REMEMBER);

		$rememberThreshold = $this->time->getTime() - $this->config->getSystemValueInt('remember_login_cookie_lifetime', 60 * 60 * 24 * 15);
		$this->logger->debug('Invalidating remembered session tokens older than ' . date('c', $rememberThreshold), ['app' => 'cron']);
		$this->mapper->invalidateOld($rememberThreshold, OCPIToken::TEMPORARY_TOKEN, OCPIToken::REMEMBER);

		$wipeThreshold = $this->time->getTime() - $this->config->getSystemValueInt('token_auth_wipe_token_retention', 60 * 60 * 24 * 60);
		$this->logger->debug('Invalidating auth tokens marked for remote wipe older than ' . date('c', $wipeThreshold), ['app' => 'cron']);
		$this->mapper->invalidateOld($wipeThreshold, OCPIToken::WIPE_TOKEN);

		$authTokenThreshold = $this->time->getTime() - $this->config->getSystemValueInt('token_auth_token_retention', 60 * 60 * 24 * 365);
		$this->logger->debug('Invalidating auth tokens older than ' . date('c', $authTokenThreshold), ['app' => 'cron']);
		$this->mapper->invalidateOld($authTokenThreshold, OCPIToken::PERMANENT_TOKEN);

		// Tokens past their explicit expiration date can't be used anymore. They are kept for a grace period,
		// so a client still sending one is rejected quietly instead of counting as a failed login.
		$expiredThreshold = $this->time->getTime() - $this->config->getSystemValueInt('token_auth_expired_token_retention', 60 * 60 * 24 * 7);
		$this->logger->debug('Deleting auth tokens that expired before ' . date('c', $expiredThreshold), ['app' => 'cron']);
		$this->mapper->invalidateExpired($expiredThreshold);
	}

	#[\Override]
	public function invalidateLastUsedBefore(string $uid, int $before): void {
		$this->mapper->invalidateLastUsedBefore($uid, $before);
	}

	#[\Override]
	public function updateToken(OCPIToken $token) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}
		$this->mapper->update($token);
		$this->cacheToken($token);
	}

	#[\Override]
	public function updateTokenActivity(OCPIToken $token) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$activityInterval = $this->config->getSystemValueInt('token_auth_activity_update', 60);
		$activityInterval = min(max($activityInterval, 0), 300);

		/** @var PublicKeyToken $token */
		$now = $this->time->getTime();
		if ($token->getLastActivity() < ($now - $activityInterval)) {
			$token->setLastActivity($now);
			$this->mapper->updateActivity($token, $now);
			$this->cacheToken($token);
		}
	}

	#[\Override]
	public function getTokenByUser(string $uid): array {
		return $this->mapper->getTokenByUser($uid);
	}

	#[\Override]
	public function getAllTokensByUser(string $uid): iterable {
		return $this->mapper->getAllTokensByUser($uid);
	}

	#[\Override]
	public function getPassword(OCPIToken $savedToken, string $tokenId): string {
		if (!($savedToken instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		if ($savedToken->getPassword() === null) {
			throw new PasswordlessTokenException();
		}

		// Decrypt private key with tokenId
		$privateKey = $this->decrypt($savedToken->getPrivateKey(), $tokenId);

		// Decrypt password with private key
		return $this->decryptPassword($savedToken->getPassword(), $privateKey);
	}

	#[\Override]
	public function setPassword(OCPIToken $token, string $tokenId, string $password) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$this->atomic(function () use ($password, $token): void {
			// When changing passwords all temp tokens are deleted
			$this->mapper->deleteTempToken($token);

			// Update the password for all tokens
			$tokens = $this->mapper->getTokenByUser($token->getUID());
			$hashedPassword = $this->hashPassword($password);
			foreach ($tokens as $t) {
				$publicKey = $t->getPublicKey();
				$t->setPassword($this->encryptPassword($password, $publicKey));
				$t->setPasswordHash($hashedPassword);
				$this->updateToken($t);
			}
		}, $this->db);
	}

	private function hashPassword(string $password): string {
		$hash = $this->hasher->hash(sha1($password) . $password);
		// A hash we just created matches by construction, no need to verify it again
		$this->rememberPasswordHashCheck($password, $hash, true);
		return $hash;
	}

	private function verifyPasswordHash(string $password, string $hash): bool {
		$fingerprint = $this->passwordFingerprint($password);
		if (isset($this->passwordHashChecks[$hash]) && hash_equals($this->passwordHashChecks[$hash][0], $fingerprint)) {
			return $this->passwordHashChecks[$hash][1];
		}

		$matches = $this->hasher->verify(sha1($password) . $password, $hash);
		$this->rememberPasswordHashCheck($password, $hash, $matches);
		return $matches;
	}

	private function rememberPasswordHashCheck(string $password, string $hash, bool $matches): void {
		$this->passwordHashChecks[$hash] = [$this->passwordFingerprint($password), $matches];
	}

	private function passwordFingerprint(string $password): string {
		$this->passwordHashCheckKey ??= random_bytes(32);
		return hash_hmac('sha256', $password, $this->passwordHashCheckKey);
	}

	#[\Override]
	public function rotate(OCPIToken $token, string $oldTokenId, string $newTokenId): OCPIToken {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		// The given token might come from the cache, so rotate what is stored:
		// it might have been invalidated, rotated or changed in the meantime
		$oldTokenHash = $token->getToken();
		try {
			$token = $this->mapper->getToken($oldTokenHash);
		} catch (DoesNotExistException $ex) {
			$this->cacheInvalidHash($oldTokenHash);
			throw new InvalidTokenException('Token does not exist: ' . $ex->getMessage(), 0, $ex);
		}
		if ($token->getType() === OCPIToken::WIPE_TOKEN) {
			$this->cacheToken($token);
			throw new WipeTokenException($token);
		}

		// Decrypt private key with oldTokenId
		$privateKey = $this->decrypt($token->getPrivateKey(), $oldTokenId);
		// Encrypt with the new token
		$token->setPrivateKey($this->encrypt($privateKey, $newTokenId));

		$newTokenHash = $this->hashToken($newTokenId);
		$token->setToken($newTokenHash);
		$this->updateToken($token);

		if ($oldTokenHash !== $newTokenHash) {
			$this->cacheInvalidHash($oldTokenHash);
		}

		return $token;
	}

	private function encrypt(string $plaintext, string $token): string {
		$secret = $this->config->getSystemValueString('secret');
		return $this->crypto->encrypt($plaintext, $token . $secret);
	}

	/**
	 * @throws InvalidTokenException
	 */
	private function decrypt(string $cipherText, string $token): string {
		$secret = $this->config->getSystemValueString('secret');
		try {
			return $this->crypto->decrypt($cipherText, $token . $secret);
		} catch (\Exception $ex) {
			// Retry with empty secret as a fallback for instances where the secret might not have been set by accident
			try {
				return $this->crypto->decrypt($cipherText, $token);
			} catch (\Exception $ex2) {
				// Delete the invalid token
				$this->invalidateToken($token);
				throw new InvalidTokenException('Could not decrypt token password: ' . $ex->getMessage(), 0, $ex2);
			}
		}
	}

	private function encryptPassword(string $password, string $publicKey): string {
		if (!openssl_public_encrypt($password, $encryptedPassword, $publicKey, OPENSSL_PKCS1_OAEP_PADDING)) {
			// Never store missing or invalid ciphertext when password encryption fails.
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		return base64_encode($encryptedPassword);
	}

	private function decryptPassword(string $encryptedPassword, string $privateKey): string {
		$encryptedPassword = base64_decode($encryptedPassword);
		openssl_private_decrypt($encryptedPassword, $password, $privateKey, OPENSSL_PKCS1_OAEP_PADDING);

		return $password;
	}

	private function hashToken(string $token): string {
		$secret = $this->config->getSystemValueString('secret');
		return hash('sha512', $token . $secret);
	}

	/**
	 * @deprecated 26.0.0 Fallback for instances where the secret might not have been set by accident
	 */
	private function hashTokenWithEmptySecret(string $token): string {
		return hash('sha512', $token);
	}

	/**
	 * @throws \RuntimeException when the password cannot be stored or OpenSSL reports a problem
	 */
	private function newToken(
		string $token,
		string $uid,
		string $loginName,
		?string $password,
		string $name,
		int $type,
		int $remember,
		?int $expires,
		?string $passwordHash = null,
	): PublicKeyToken {
		$dbToken = new PublicKeyToken();
		$dbToken->setUid($uid);
		$dbToken->setLoginName($loginName);

		$storeCryptedPassword = $password !== null
			&& $this->config->getSystemValueBool('auth.storeCryptedPassword', true);
		$passwordLength = $storeCryptedPassword ? strlen($password) : 0;

		if ($storeCryptedPassword && $passwordLength > IUserManager::MAX_PASSWORD_LENGTH) {
			throw new \RuntimeException(sprintf(
				'Storing an encrypted password longer than %d bytes in an authentication token is not supported.',
				IUserManager::MAX_PASSWORD_LENGTH,
			));
		}

		$requiredKeySize = $storeCryptedPassword
			&& $passwordLength > self::RSA_2048_OAEP_MAX_PLAINTEXT_LENGTH
			? 4096
			: 2048;

		$config = array_merge([
			'digest_alg' => 'sha512',
			'private_key_bits' => $requiredKeySize,
		], $this->config->getSystemValue('openssl', []));

		// Generate new key
		$res = openssl_pkey_new($config);
		if ($res === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		if (openssl_pkey_export($res, $privateKey, null, $config) === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		// Extract the public key from $res to $pubKey
		$publicKey = openssl_pkey_get_details($res);
		$publicKey = $publicKey['key'];

		$dbToken->setPublicKey($publicKey);
		$dbToken->setPrivateKey($this->encrypt($privateKey, $token));

		if ($storeCryptedPassword) {
			$dbToken->setPassword($this->encryptPassword($password, $publicKey));
			$dbToken->setPasswordHash($passwordHash ?? $this->hashPassword($password));
		}

		$dbToken->setName($name);
		$dbToken->setToken($this->hashToken($token));
		$dbToken->setType($type);
		$dbToken->setRemember($remember);
		$dbToken->setLastActivity($this->time->getTime());
		$dbToken->setLastCheck($this->time->getTime());
		$dbToken->setVersion(PublicKeyToken::VERSION);

		$maxLifetime = $this->config->getSystemValueInt('token_auth_max_lifetime', 0);
		if ($type === OCPIToken::PERMANENT_TOKEN && $maxLifetime > 0) {
			$maxExpires = $this->time->getTime() + $maxLifetime;
			$dbToken->setMaxExpires($maxExpires);
			if (!$expires || $expires > $maxExpires) {
				$expires = $maxExpires;
			}
		}

		if ($expires !== null) {
			$dbToken->setExpires($expires);
		} elseif ($type === OCPIToken::ONETIME_TOKEN) {
			// Minimum duration is 2 minutes as shown in the UI
			$expirationDuration = max(120, $this->config->getSystemValueInt('auth_onetime_token_validity', 120));
			$dbToken->setExpires($this->time->getTime() + $expirationDuration);
		}

		return $dbToken;
	}

	#[\Override]
	public function markPasswordInvalid(OCPIToken $token, string $tokenId) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$token->setPasswordInvalid(true);
		$this->mapper->update($token);
		$this->cacheToken($token);
	}

	#[\Override]
	public function updatePasswords(string $uid, string $password) {
		// prevent setting an empty pw as result of pw-less-login
		if ($password === '' || !$this->config->getSystemValueBool('auth.storeCryptedPassword', true)) {
			return;
		}

		$this->atomic(function () use ($password, $uid): void {
			// Update the password for all tokens
			$tokens = $this->mapper->getTokenByUser($uid);
			$newPasswordHash = null;

			/**
			 * - true: The password hash could not be verified anymore
			 *     and the token needs to be updated with the newly encrypted password
			 * - false: The hash could still be verified
			 * - missing: The hash needs to be verified
			 */
			$hashNeedsUpdate = [];

			foreach ($tokens as $t) {
				$passwordHash = $t->getPasswordHash();
				if ($passwordHash === null) {
					$hashNeedsUpdate[''] = true;
					$needsUpdating = true;
				} elseif (!isset($hashNeedsUpdate[$passwordHash])) {
					if (!$this->verifyPasswordHash($password, $passwordHash)) {
						$hashNeedsUpdate[$passwordHash] = true;
					} else {
						$hashNeedsUpdate[$passwordHash] = false;
					}
					$needsUpdating = $hashNeedsUpdate[$passwordHash] ?? true;
				} else {
					$needsUpdating = $hashNeedsUpdate[$passwordHash];
				}

				if ($needsUpdating && $passwordHash !== null && $t->getType() === OCPIToken::TEMPORARY_TOKEN) {
					// Only app passwords follow a password change. A session that was
					// opened with another password is deleted (like in setPassword),
					// otherwise it would outlive the password change
					$this->mapper->invalidate($t->getToken());
					$this->cacheInvalidHash($t->getToken());
					$this->eventDispatcher->dispatchTyped(new TokenInvalidatedEvent($t));
					continue;
				}

				if ($needsUpdating) {
					if ($newPasswordHash === null) {
						$newPasswordHash = $this->hashPassword($password);
					}

					$publicKey = $t->getPublicKey();
					$t->setPassword($this->encryptPassword($password, $publicKey));
					$t->setPasswordHash($newPasswordHash);
					$t->setPasswordInvalid(false);
					$this->updateToken($t);
				} elseif ($t->getPasswordInvalid()) {
					// Unchanged password, so the rejection was temporary (e.g. a locked account)
					$t->setPasswordInvalid(false);
					$this->updateToken($t);
				}
			}

			// If password hashes are different we update them all to be equal so
			// that the next execution only needs to verify once
			if (count($hashNeedsUpdate) > 1) {
				$newPasswordHash = $this->hashPassword($password);
				$this->mapper->updateHashesForUser($uid, $newPasswordHash);
			}
		}, $this->db);
	}

	private function logOpensslError() {
		$errors = [];
		while ($error = openssl_error_string()) {
			$errors[] = $error;
		}
		$this->logger->critical('Something is wrong with your openssl setup: ' . implode(', ', $errors));
	}
}
