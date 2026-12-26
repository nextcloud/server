<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Security\IdentityProof;

use OC\Files\AppData\AppData;
use OC\Files\AppData\Factory;
use OC\Security\IdentityProof\Key;
use OC\Security\IdentityProof\Manager;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ManagerTest extends TestCase {
	private Factory&MockObject $factory;
	private IAppData&MockObject $appData;
	private ICrypto&MockObject $crypto;
	private Manager&MockObject $manager;
	private IConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;
	private ICacheFactory&MockObject $cacheFactory;
	private ICache&MockObject $cache;
	private ILockingProvider&MockObject $lockingProvider;
	private ISimpleFolder&MockObject $rootFolder;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		/** @var Factory|\PHPUnit\Framework\MockObject\MockObject $factory */
		$this->factory = $this->createMock(Factory::class);
		$this->appData = $this->createMock(AppData::class);
		$this->config = $this->createMock(IConfig::class);
		$this->factory->expects($this->any())
			->method('get')
			->with('identityproof')
			->willReturn($this->appData);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cache = $this->createMock(ICache::class);
		$this->lockingProvider = $this->createMock(ILockingProvider::class);
		$this->rootFolder = $this->createMock(ISimpleFolder::class);
		$this->appData->method('getFolder')->with('/')->willReturn($this->rootFolder);

		$this->cacheFactory->expects($this->any())
			->method('createDistributed')
			->willReturn($this->cache);

		$this->crypto = $this->createMock(ICrypto::class);
		$this->manager = $this->getManager(['generateKeyPair']);
	}

	/**
	 * create manager object
	 *
	 * @param array $setMethods
	 * @return Manager|\PHPUnit\Framework\MockObject\MockObject
	 */
	protected function getManager($setMethods = []) {
		if (empty($setMethods)) {
			return new Manager(
				$this->factory,
				$this->crypto,
				$this->config,
				$this->logger,
				$this->cacheFactory,
				$this->lockingProvider,
			);
		} else {
			return $this->getMockBuilder(Manager::class)
				->setConstructorArgs([
					$this->factory,
					$this->crypto,
					$this->config,
					$this->logger,
					$this->cacheFactory,
					$this->lockingProvider,
				])
				->onlyMethods($setMethods)
				->getMock();
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('cacheFailureCases')]
	public function testGetKeyWithExistingKey(string $cacheState): void {
		$user = $this->createMock(IUser::class);
		$user
			->expects($this->once())
			->method('getUID')
			->willReturn('MyUid');
		$folder = $this->createMock(ISimpleFolder::class);
		$privateFile = $this->createMock(ISimpleFile::class);
		$privateFile
			->expects($this->once())
			->method('getContent')
			->willReturn('EncryptedPrivateKey');
		$publicFile = $this->createMock(ISimpleFile::class);
		$publicFile
			->expects($this->once())
			->method('getContent')
			->willReturn('MyPublicKey');
		$this->crypto->method('decrypt')->willReturnCallback(static function (string $ciphertext): string {
			if ($ciphertext === 'BadCiphertext') {
				throw new \RuntimeException('Cannot decrypt cached key');
			}
			self::assertSame('EncryptedPrivateKey', $ciphertext);
			return 'MyPrivateKey';
		});
		$folder
			->expects($this->exactly(2))
			->method('getFile')
			->willReturnMap([
				['private', $privateFile],
				['public', $publicFile],
			]);
		$this->rootFolder
			->expects($this->once())
			->method('getFolder')
			->with('user-MyUid')
			->willReturn($folder);
		$this->appData->expects($this->never())->method('newFolder');
		$get = $this->cache->expects($this->exactly(2))->method('get')->with('pair-v1:user-MyUid');
		match ($cacheState) {
			'miss' => $get->willReturn(null),
			'unavailable' => $get->willThrowException(new \RuntimeException('Cache unavailable')),
			'bad ciphertext' => $get->willReturn(['OldPublicKey', 'BadCiphertext']),
		};
		$this->cache->expects($this->once())
			->method('set')->with('pair-v1:user-MyUid', ['MyPublicKey', 'EncryptedPrivateKey'])
			->willReturn(true);

		$expected = new Key('MyPublicKey', 'MyPrivateKey');
		$this->assertEquals($expected, $this->manager->getKey($user));
	}

	public static function cacheFailureCases(): array {
		return [
			'cache miss' => ['miss'],
			'cache unavailable' => ['unavailable'],
			'undecryptable cache entry' => ['bad ciphertext'],
		];
	}

	public function testGetKeyWithExistingKeyCached(): void {
		$user = $this->createMock(IUser::class);
		$user
			->expects($this->once())
			->method('getUID')
			->willReturn('MyUid');
		$this->crypto
			->expects($this->once())
			->method('decrypt')
			->with('EncryptedPrivateKey')
			->willReturn('MyPrivateKey');
		$this->cache
			->expects($this->once())
			->method('get')
			->with('pair-v1:user-MyUid')
			->willReturn(['MyPublicKey', 'EncryptedPrivateKey']);

		$expected = new Key('MyPublicKey', 'MyPrivateKey');
		$this->assertEquals($expected, $this->manager->getKey($user));
	}

	public function testGetKeyUsesCacheFilledWhileWaitingForLock(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('MyUid');

		$lock = hash('sha256', 'identityproof/user-MyUid');
		$cacheFilled = false;
		$this->lockingProvider->expects($this->once())->method('acquireLock')
			->with($lock, ILockingProvider::LOCK_EXCLUSIVE)
			->willReturnCallback(static function () use (&$cacheFilled): void {
				$cacheFilled = true;
			});
		$this->lockingProvider->expects($this->once())->method('releaseLock')
			->with($lock, ILockingProvider::LOCK_EXCLUSIVE);
		$this->cache->expects($this->exactly(2))->method('get')
			->with('pair-v1:user-MyUid')
			->willReturnCallback(static function () use (&$cacheFilled): ?array {
				return $cacheFilled ? ['MyPublicKey', 'EncryptedPrivateKey'] : null;
			});
		$this->cache->expects($this->never())->method('set');
		$this->appData->expects($this->never())->method('getFolder');
		$this->crypto->expects($this->once())->method('decrypt')
			->with('EncryptedPrivateKey')->willReturn('MyPrivateKey');

		$expected = new Key('MyPublicKey', 'MyPrivateKey');
		$this->assertEquals($expected, $this->manager->getKey($user));
	}

	public function testSetPublicKey(): void {
		$user = $this->createMock(IUser::class);
		$user
			->expects($this->exactly(1))
			->method('getUID')
			->willReturn('MyUid');
		$publicFile = $this->createMock(ISimpleFile::class);
		$folder = $this->createMock(ISimpleFolder::class);
		$folder
			->expects($this->once())
			->method('newFile')
			->willReturnMap([
				['public', 'MyNewPublicKey', $publicFile],
			]);
		$this->rootFolder
			->expects($this->once())
			->method('getFolder')
			->with('user-MyUid')
			->willReturn($folder);
		$this->cache
			->expects($this->once())
			->method('remove')
			->with('pair-v1:user-MyUid');

		$this->manager->setPublicKey($user, 'MyNewPublicKey');
	}

	public function testGetKeyWithNotExistingKey(): void {
		$user = $this->createMock(IUser::class);
		$user
			->expects($this->once())
			->method('getUID')
			->willReturn('MyUid');
		$this->manager
			->expects($this->once())
			->method('generateKeyPair')
			->willReturn(['MyNewPublicKey', 'MyNewPrivateKey']);
		$folder = $this->createMock(ISimpleFolder::class);
		$this->appData
			->expects($this->once())
			->method('newFolder')
			->with('user-MyUid')
			->willReturn($folder);
		$this->crypto
			->expects($this->once())
			->method('encrypt')
			->with('MyNewPrivateKey')
			->willReturn('MyNewEncryptedPrivateKey');
		$privateFile = $this->createMock(ISimpleFile::class);
		$publicFile = $this->createMock(ISimpleFile::class);
		$folder
			->expects($this->exactly(2))
			->method('newFile')
			->willReturnMap([
				['private', 'MyNewEncryptedPrivateKey', $privateFile],
				['public', 'MyNewPublicKey', $publicFile],
			]);
		$this->rootFolder
			->expects($this->once())
			->method('getFolder')
			->with('user-MyUid')
			->willThrowException(new NotFoundException());

		$expected = new Key('MyNewPublicKey', 'MyNewPrivateKey');
		$this->assertEquals($expected, $this->manager->getKey($user));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('storedFailureCases')]
	public function testStoredKeyFailureDoesNotGenerate(bool $missingPrivateFile): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('MyUid');
		$folder = $this->createMock(ISimpleFolder::class);
		$this->rootFolder->method('getFolder')->with('user-MyUid')->willReturn($folder);
		$this->manager->expects($this->never())->method('generateKeyPair');
		$this->appData->expects($this->never())->method('newFolder');
		$this->cache->expects($this->never())->method('set');
		$this->lockingProvider->expects($this->once())->method('releaseLock');

		if ($missingPrivateFile) {
			$folder->method('getFile')->with('private')->willThrowException(new NotFoundException());
			$this->expectException(NotFoundException::class);
		} else {
			$file = $this->createMock(ISimpleFile::class);
			$file->method('getContent')->willReturn('BadCiphertext');
			$folder->method('getFile')->willReturn($file);
			$this->crypto->method('decrypt')->willThrowException(new \RuntimeException('Cannot decrypt stored key'));
			$this->expectExceptionMessage('Cannot decrypt stored key');
		}

		$this->manager->getKey($user);
	}

	public static function storedFailureCases(): array {
		return [
			'incomplete pair' => [true],
			'undecryptable pair' => [false],
		];
	}

	public function testContendingReaderUsesThePersistedPair(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('MyUid');
		$lock = hash('sha256', 'identityproof/user-MyUid');
		$lockAttempts = 0;
		$this->lockingProvider->expects($this->exactly(2))->method('acquireLock')
			->with($lock, ILockingProvider::LOCK_EXCLUSIVE)
			->willReturnCallback(static function () use (&$lockAttempts, $lock): void {
				if (++$lockAttempts === 1) {
					throw new LockedException($lock);
				}
			});
		$this->lockingProvider->expects($this->once())->method('releaseLock')
			->with($lock, ILockingProvider::LOCK_EXCLUSIVE);

		$folder = $this->createMock(ISimpleFolder::class);
		$this->rootFolder->expects($this->once())->method('getFolder')
			->with('user-MyUid')->willReturnCallback(static function () use ($folder, &$lockAttempts): ISimpleFolder {
				self::assertSame(2, $lockAttempts);
				return $folder;
			});
		$public = $this->createMock(ISimpleFile::class);
		$public->method('getContent')->willReturn('WinnerPublic');
		$private = $this->createMock(ISimpleFile::class);
		$private->method('getContent')->willReturn('WinnerEncryptedPrivate');
		$folder->method('getFile')->willReturnMap([['public', $public], ['private', $private]]);
		$this->crypto->method('decrypt')->with('WinnerEncryptedPrivate')->willReturn('WinnerPrivate');
		$this->manager->expects($this->never())->method('generateKeyPair');

		$this->assertEquals(new Key('WinnerPublic', 'WinnerPrivate'), $this->manager->getKey($user));
	}

	public function testGenerateKeyPair(): void {
		$manager = $this->getManager();
		$data = 'MyTestData';

		[$resultPublicKey, $resultPrivateKey] = self::invokePrivate($manager, 'generateKeyPair');
		openssl_sign($data, $signature, $resultPrivateKey);
		$details = openssl_pkey_get_details(openssl_pkey_get_public($resultPublicKey));

		$this->assertSame(1, openssl_verify($data, $signature, $resultPublicKey));
		$this->assertSame(2048, $details['bits']);
	}

	public function testGetSystemKey(): void {
		$manager = $this->getManager(['retrieveKey']);

		/** @var Key|\PHPUnit\Framework\MockObject\MockObject $key */
		$key = $this->createMock(Key::class);

		$this->config->expects($this->once())->method('getSystemValue')
			->with('instanceid', null)->willReturn('instanceId');

		$manager->expects($this->once())->method('retrieveKey')->with('system-instanceId')
			->willReturn($key);

		$this->assertSame($key, $manager->getSystemKey());
	}

	public function testGetSystemKeyFailure(): void {
		$this->expectException(\RuntimeException::class);

		$manager = $this->getManager(['retrieveKey']);

		/** @var Key|\PHPUnit\Framework\MockObject\MockObject $key */
		$key = $this->createMock(Key::class);

		$this->config->expects($this->once())->method('getSystemValue')
			->with('instanceid', null)->willReturn(null);

		$manager->getSystemKey();
	}
}
