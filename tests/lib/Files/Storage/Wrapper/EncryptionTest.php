<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Test\Files\Storage\Wrapper;

use Exception;
use OC\Encryption\Exceptions\ModuleDoesNotExistsException;
use OC\Encryption\File;
use OC\Encryption\Util;
use OC\Files\Cache\Cache;
use OC\Files\Cache\CacheEntry;
use OC\Files\Mount\MountPoint;
use OC\Files\Storage\Temporary;
use OC\Files\Storage\Wrapper\Encryption;
use OC\Files\Storage\Wrapper\Jail;
use OC\Files\Storage\Wrapper\PermissionsMask;
use OC\Files\View;
use OC\Memcache\ArrayCache;
use OC\User\Manager;
use OCP\Constants;
use OCP\Encryption\Exceptions\GenericEncryptionException;
use OCP\Encryption\IEncryptionModule;
use OCP\Encryption\IFile;
use OCP\Encryption\Keys\IStorage;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICache;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\ISharedStorage;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\Server;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\Files\Storage\Storage;

class EncryptionTest extends Storage {
	/**
	 * block size will always be 8192 for a PHP stream
	 * @see https://bugs.php.net/bug.php?id=21641
	 */
	protected int $headerSize = 8192;
	private Temporary $sourceStorage;
	/** @var Encryption&MockObject */
	protected $instance;
	private \OC\Encryption\Keys\Storage&MockObject $keyStore;
	private Util&MockObject $util;
	private \OC\Encryption\Manager&MockObject $encryptionManager;
	private IEncryptionModule&MockObject $encryptionModule;
	private Cache&MockObject $cache;
	private LoggerInterface&MockObject $logger;
	private File&MockObject $file;
	private MountPoint&MockObject $mount;
	private \OC\Files\Mount\Manager&MockObject $mountManager;
	private \OC\Group\Manager&MockObject $groupManager;
	private IConfig&MockObject $config;
	private ArrayCache&MockObject $arrayCache;
	/** dummy unencrypted size */
	private int $dummySize = -1;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$mockModule = $this->buildMockModule();
		$this->encryptionManager = $this->getMockBuilder(\OC\Encryption\Manager::class)
			->disableOriginalConstructor()
			->onlyMethods(['getEncryptionModule', 'isEnabled'])
			->getMock();
		$this->encryptionManager->expects($this->any())
			->method('getEncryptionModule')
			->willReturn($mockModule);

		$this->arrayCache = $this->createMock(ArrayCache::class);
		$this->config = $this->getMockBuilder(IConfig::class)
			->disableOriginalConstructor()
			->getMock();
		$this->groupManager = $this->getMockBuilder('\OC\Group\Manager')
			->disableOriginalConstructor()
			->getMock();

		$this->util = $this->getMockBuilder(Util::class)
			->onlyMethods(['getUidAndFilename', 'isFile', 'isExcluded', 'stripPartialFileExtension'])
			->setConstructorArgs([new View(), new Manager(
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			), $this->groupManager, $this->config, $this->arrayCache])
			->getMock();
		$this->util->expects($this->any())
			->method('getUidAndFilename')
			->willReturnCallback(function ($path) {
				return ['user1', $path];
			});
		$this->util->expects($this->any())
			->method('stripPartialFileExtension')
			->willReturnCallback(function ($path) {
				return $path;
			});

		$this->file = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->onlyMethods(['getAccessList'])
			->getMock();
		$this->file->expects($this->any())->method('getAccessList')->willReturn([]);

		$this->logger = $this->createMock(LoggerInterface::class);

		$this->sourceStorage = new Temporary([]);

		$this->keyStore = $this->createMock(\OC\Encryption\Keys\Storage::class);

		$this->mount = $this->getMockBuilder(MountPoint::class)
			->disableOriginalConstructor()
			->onlyMethods(['getOption'])
			->getMock();
		$this->mount->expects($this->any())->method('getOption')->willReturnCallback(function ($option, $default) {
			if ($option === 'encrypt' && $default === true) {
				global $mockedMountPointEncryptionEnabled;
				if ($mockedMountPointEncryptionEnabled !== null) {
					return $mockedMountPointEncryptionEnabled;
				}
			}
			return true;
		});

		$this->cache = $this->getMockBuilder('\OC\Files\Cache\Cache')
			->disableOriginalConstructor()->getMock();
		$this->cache->expects($this->any())
			->method('get')
			->willReturnCallback(function ($path) {
				return ['encrypted' => false, 'path' => $path];
			});

		$this->mountManager = $this->createMock(\OC\Files\Mount\Manager::class);
		$this->mountManager->method('findByStorageId')
			->willReturn([]);

		$this->instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $this->sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache
				]
			)
			->onlyMethods(['getMetaData', 'getCache', 'getEncryptionModule'])
			->getMock();

		$this->instance->expects($this->any())
			->method('getMetaData')
			->willReturnCallback(function ($path) {
				return ['encrypted' => true, 'size' => $this->dummySize, 'path' => $path];
			});

		$this->instance->expects($this->any())
			->method('getCache')
			->willReturn($this->cache);

		$this->instance->expects($this->any())
			->method('getEncryptionModule')
			->willReturn($mockModule);
	}

	protected function buildMockModule(): IEncryptionModule&MockObject {
		$this->encryptionModule = $this->getMockBuilder('\OCP\Encryption\IEncryptionModule')
			->disableOriginalConstructor()
			->onlyMethods(['getId', 'getDisplayName', 'begin', 'end', 'encrypt', 'decrypt', 'update', 'shouldEncrypt', 'getUnencryptedBlockSize', 'isReadable', 'encryptAll', 'prepareDecryptAll', 'isReadyForUser', 'needDetailedAccessList'])
			->getMock();

		$this->encryptionModule->expects($this->any())->method('getId')->willReturn('UNIT_TEST_MODULE');
		$this->encryptionModule->expects($this->any())->method('getDisplayName')->willReturn('Unit test module');
		$this->encryptionModule->expects($this->any())->method('begin')->willReturn([]);
		$this->encryptionModule->expects($this->any())->method('end')->willReturn('');
		$this->encryptionModule->expects($this->any())->method('encrypt')->willReturnArgument(0);
		$this->encryptionModule->expects($this->any())->method('decrypt')->willReturnArgument(0);
		$this->encryptionModule->expects($this->any())->method('update')->willReturn(true);
		$this->encryptionModule->expects($this->any())->method('shouldEncrypt')->willReturn(true);
		$this->encryptionModule->expects($this->any())->method('getUnencryptedBlockSize')->willReturn(8192);
		$this->encryptionModule->expects($this->any())->method('isReadable')->willReturn(true);
		$this->encryptionModule->expects($this->any())->method('needDetailedAccessList')->willReturn(false);
		return $this->encryptionModule;
	}

	/**
	 *
	 * @param string $path
	 * @param array $metaData
	 * @param bool $encrypted
	 * @param bool $unencryptedSizeSet
	 * @param int $storedUnencryptedSize
	 * @param array $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestGetMetaData')]
	public function testGetMetaData($path, $metaData, $encrypted, $unencryptedSizeSet, $storedUnencryptedSize, $expected): void {
		$sourceStorage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()->getMock();

		$cache = $this->getMockBuilder('\OC\Files\Cache\Cache')
			->disableOriginalConstructor()->getMock();
		$cache->expects($this->any())
			->method('get')
			->willReturnCallback(
				function ($path) use ($encrypted) {
					return new CacheEntry(['encrypted' => $encrypted, 'path' => $path, 'size' => 0, 'fileid' => 1]);
				}
			);

		$this->instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods(['getCache', 'verifyUnencryptedSize'])
			->getMock();

		if ($unencryptedSizeSet) {
			$this->instance->updateUnencryptedSize($path, $storedUnencryptedSize);
		}

		$fileEntry = $this->getMockBuilder('\OC\Files\Cache\Cache')
			->disableOriginalConstructor()->getMock();
		$sourceStorage->expects($this->once())->method('getMetaData')->with($path)
			->willReturn($metaData);
		$sourceStorage->expects($this->any())
			->method('getCache')
			->with($path)
			->willReturn($fileEntry);
		if ($metaData !== null) {
			$fileEntry->expects($this->any())
				->method('get')
				->with($metaData['fileid']);
		}

		$this->instance->expects($this->any())->method('getCache')->willReturn($cache);
		if ($expected !== null) {
			$this->instance->expects($this->any())->method('verifyUnencryptedSize')
				->with($path, 0)->willReturn($expected['size']);
		}

		$result = $this->instance->getMetaData($path);
		if (isset($expected['encrypted'])) {
			$this->assertSame($expected['encrypted'], (bool)$result['encrypted']);

			if (isset($expected['encryptedVersion'])) {
				$this->assertSame($expected['encryptedVersion'], $result['encryptedVersion']);
			}
		}

		if ($expected !== null) {
			$this->assertSame($expected['size'], $result['size']);
		} else {
			$this->assertSame(null, $result);
		}
	}

	public static function dataTestGetMetaData(): array {
		return [
			['/test.txt', ['size' => 42, 'encrypted' => 2, 'encryptedVersion' => 2, 'fileid' => 1], true, true, 12, ['size' => 12, 'encrypted' => true, 'encryptedVersion' => 2]],
			['/test.txt', null, true, true, 12, null],
			['/test.txt', ['size' => 42, 'encrypted' => 0, 'fileid' => 1], false, false, 12, ['size' => 42, 'encrypted' => false]],
			['/test.txt', ['size' => 42, 'encrypted' => false, 'fileid' => 1], true, false, 12, ['size' => 12, 'encrypted' => true]]
		];
	}

	public function testFilesize(): void {
		$cache = $this->getMockBuilder('\OC\Files\Cache\Cache')
			->disableOriginalConstructor()->getMock();
		$cache->expects($this->any())
			->method('get')
			->willReturn(new CacheEntry(['encrypted' => true, 'path' => '/test.txt', 'size' => 0, 'fileid' => 1]));

		$this->instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $this->sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods(['getCache', 'verifyUnencryptedSize'])
			->getMock();

		$this->instance->expects($this->any())->method('getCache')->willReturn($cache);
		$this->instance->expects($this->any())->method('verifyUnencryptedSize')
			->willReturn(42);

		$this->assertSame(42,
			$this->instance->filesize('/test.txt')
		);
	}

	/**
	 * @param string[] $mockedMethods
	 * @param \OC\Files\Storage\Storage|null $sourceStorage the wrapped storage, defaults to a temporary storage
	 * @return Encryption&MockObject
	 */
	private function getInstanceWithMockedMethods(array $mockedMethods, $sourceStorage = null) {
		return $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $sourceStorage ?? $this->sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods($mockedMethods)
			->getMock();
	}

	/**
	 * @param ICache&MockObject $cache
	 * @return Encryption&MockObject
	 */
	private function getInstanceWithCache(ICache $cache) {
		$instance = $this->getInstanceWithMockedMethods(['getCache', 'verifyUnencryptedSize']);
		$instance->expects($this->any())->method('getCache')->willReturn($cache);

		return $instance;
	}

	/**
	 * Instance with a mocked source storage, so that no real file system is touched
	 *
	 * @return array{Encryption&MockObject, \OC\Files\Storage\Storage&MockObject}
	 */
	private function getInstanceWithMockedStorage(): array {
		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);

		$instance = $this->getInstanceWithMockedMethods(['getCache', 'getEncryptionModule'], $sourceStorage);
		$instance->expects($this->any())->method('getCache')->willReturn($this->cache);
		$instance->expects($this->any())->method('getEncryptionModule')->willReturn($this->encryptionModule);

		return [$instance, $sourceStorage];
	}

	private function getRememberedUnencryptedSizes(Encryption $instance): array {
		return self::invokePrivate($instance, 'unencryptedSize');
	}

	public static function dataDirectDownload(): array {
		return [
			'encrypted file' => [new CacheEntry(['encrypted' => true, 'fileid' => 42]), false],
			'unencrypted file' => [new CacheEntry(['encrypted' => false, 'fileid' => 42]), ['url' => 'https://example.com/42']],
			'no cache entry' => [false, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataDirectDownload')]
	public function testGetDirectDownload(CacheEntry|false $cacheEntry, array|false $expected): void {
		$cache = $this->createMock(Cache::class);
		$cache->method('get')->with('/test.txt')->willReturn($cacheEntry);

		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);
		$sourceStorage->method('getDirectDownload')->with('/test.txt')->willReturn(['url' => 'https://example.com/42']);

		$instance = $this->getInstanceWithMockedMethods(['getCache'], $sourceStorage);
		$instance->method('getCache')->willReturn($cache);

		$this->assertSame($expected, $instance->getDirectDownload('/test.txt'));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataDirectDownload')]
	public function testGetDirectDownloadById(CacheEntry|false $cacheEntry, array|false $expected): void {
		$cache = $this->createMock(Cache::class);
		$cache->method('get')->with(42)->willReturn($cacheEntry);

		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);
		$sourceStorage->method('getDirectDownloadById')->with('42')->willReturn(['url' => 'https://example.com/42']);

		$instance = $this->getInstanceWithMockedMethods(['getCache'], $sourceStorage);
		$instance->method('getCache')->willReturn($cache);

		$this->assertSame($expected, $instance->getDirectDownloadById('42'));
	}

	public function testUnencryptedSizeIsForgottenOnceStoredInFileCache(): void {
		$cachedUnencryptedSize = 0;

		$cache = $this->createMock(Cache::class);
		$cache->expects($this->any())
			->method('get')
			->willReturnCallback(function () use (&$cachedUnencryptedSize) {
				return new CacheEntry([
					'encrypted' => true,
					'encryptedVersion' => 1,
					'path' => '/test.txt',
					'size' => 8192,
					'unencrypted_size' => $cachedUnencryptedSize,
					'fileid' => 1,
				]);
			});
		$cache->expects($this->once())
			->method('update')
			->with(1, ['unencrypted_size' => 42])
			->willReturnCallback(function () use (&$cachedUnencryptedSize): void {
				$cachedUnencryptedSize = 42;
			});

		$instance = $this->getInstanceWithCache($cache);
		$instance->expects($this->any())
			->method('verifyUnencryptedSize')
			->willReturnCallback(fn (string $path, int $unencryptedSize): int => $unencryptedSize);
		$instance->updateUnencryptedSize('/test.txt', 42);

		$this->assertSame(42, $instance->filesize('/test.txt'));
		$this->assertSame([], $this->getRememberedUnencryptedSizes($instance));
		// the size is read from the file cache from now on
		$this->assertSame(42, $instance->filesize('/test.txt'));
	}

	public function testUnencryptedSizeIsKeptForUncachedFiles(): void {
		$cache = $this->createMock(Cache::class);
		// part files have no file cache entry
		$cache->expects($this->any())
			->method('get')
			->willReturn(['encrypted' => true, 'path' => '/test.txt.part']);
		$cache->expects($this->never())->method('update');

		$instance = $this->getInstanceWithCache($cache);
		$instance->updateUnencryptedSize('/test.txt.part', 42);

		$this->assertSame(42, $instance->filesize('/test.txt.part'));
		$this->assertSame(['/test.txt.part' => 42], $this->getRememberedUnencryptedSizes($instance));
	}

	public function testUnencryptedSizeIsKeptIfFileCacheIsNotFlaggedEncrypted(): void {
		$cache = $this->createMock(Cache::class);
		$cache->expects($this->any())
			->method('get')
			->willReturn(new CacheEntry(['encrypted' => false, 'path' => '/test.txt', 'size' => 8192, 'fileid' => 1]));

		$instance = $this->getInstanceWithCache($cache);
		$instance->updateUnencryptedSize('/test.txt', 42);

		$this->assertSame(42, $instance->filesize('/test.txt'));
		$this->assertSame(['/test.txt' => 42], $this->getRememberedUnencryptedSizes($instance));
	}

	public function testUnencryptedSizeIsForgottenOnUnlink(): void {
		[$instance, $sourceStorage] = $this->getInstanceWithMockedStorage();
		$sourceStorage->expects($this->once())->method('unlink')->with('/test.txt')->willReturn(true);

		$instance->updateUnencryptedSize('/test.txt', 42);

		$this->assertTrue($instance->unlink('/test.txt'));
		$this->assertSame([], $this->getRememberedUnencryptedSizes($instance));
	}

	public function testUnencryptedSizeIsForgottenOnRmdir(): void {
		[$instance, $sourceStorage] = $this->getInstanceWithMockedStorage();
		$sourceStorage->expects($this->once())->method('rmdir')->with('/folder')->willReturn(true);

		$instance->updateUnencryptedSize('/folder', 42);
		$instance->updateUnencryptedSize('/folder/test.txt', 42);
		$instance->updateUnencryptedSize('/folder.txt', 12);

		$this->assertTrue($instance->rmdir('/folder'));
		$this->assertSame(['/folder.txt' => 12], $this->getRememberedUnencryptedSizes($instance));
	}

	public function testUnencryptedSizeIsMovedOnRename(): void {
		[$instance, $sourceStorage] = $this->getInstanceWithMockedStorage();
		$sourceStorage->expects($this->exactly(2))->method('rename')->willReturn(true);
		$this->encryptionManager->expects($this->any())->method('isEnabled')->willReturn(true);
		$this->keyStore->expects($this->any())->method('renameKeys')->willReturn(true);

		$instance->updateUnencryptedSize('/source.txt', 42);
		$instance->updateUnencryptedSize('/folder/source.txt', 12);

		$this->assertTrue($instance->rename('/source.txt', '/target.txt'));
		$this->assertTrue($instance->rename('/folder', '/renamed'));

		$this->assertEquals([
			'/target.txt' => 42,
			'/renamed/source.txt' => 12,
		], $this->getRememberedUnencryptedSizes($instance));
	}

	public function testUnencryptedSizesDoNotAccumulate(): void {
		$cache = $this->createMock(Cache::class);
		$cache->expects($this->any())
			->method('get')
			->willReturnCallback(fn (string $path) => new CacheEntry([
				'encrypted' => true,
				'encryptedVersion' => 1,
				'path' => $path,
				'size' => 8192,
				'unencrypted_size' => 0,
				'fileid' => 1,
			]));

		$instance = $this->getInstanceWithCache($cache);

		for ($i = 0; $i < 1024; $i++) {
			$path = '/test' . $i . '.txt';
			$instance->updateUnencryptedSize($path, 42);
			$this->assertSame(42, $instance->filesize($path));
		}

		$this->assertSame([], $this->getRememberedUnencryptedSizes($instance));
	}

	public function testUnencryptedSizeIsForgottenOnceTheFileCacheAgrees(): void {
		$cache = $this->createMock(Cache::class);
		$cache->expects($this->any())
			->method('get')
			->willReturn(new CacheEntry([
				'encrypted' => true,
				'encryptedVersion' => 1,
				'path' => '/test.txt',
				'size' => 8192,
				'unencrypted_size' => 42,
				'fileid' => 1,
			]));

		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);
		$sourceStorage->expects($this->once())
			->method('getMetaData')
			->with('/test.txt')
			->willReturn(['size' => 8192, 'encrypted' => false, 'fileid' => 1]);

		$instance = $this->getInstanceWithMockedMethods(['getCache'], $sourceStorage);
		$instance->expects($this->any())->method('getCache')->willReturn($cache);
		$instance->updateUnencryptedSize('/test.txt', 42);

		$metaData = $instance->getMetaData('/test.txt');
		$this->assertSame(42, $metaData['size']);
		$this->assertSame([], $this->getRememberedUnencryptedSizes($instance));
	}

	/**
	 *
	 * @param int $encryptedSize
	 * @param int $unencryptedSize
	 * @param bool $failure
	 * @param int $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestVerifyUnencryptedSize')]
	public function testVerifyUnencryptedSize($encryptedSize, $unencryptedSize, $failure, $expected): void {
		$sourceStorage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()->getMock();

		$this->instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods(['fixUnencryptedSize'])
			->getMock();

		$sourceStorage->expects($this->once())->method('filesize')->willReturn($encryptedSize);

		$this->instance->expects($this->any())->method('fixUnencryptedSize')
			->with('/test.txt', $encryptedSize, $unencryptedSize)
			->willReturnCallback(
				function () use ($failure, $expected) {
					if ($failure) {
						throw new Exception();
					} else {
						return $expected;
					}
				}
			);

		$this->assertSame(
			$expected,
			$this->invokePrivate($this->instance, 'verifyUnencryptedSize', ['/test.txt', $unencryptedSize])
		);
	}

	public static function dataTestVerifyUnencryptedSize(): array {
		return [
			[120, 80, false, 80],
			[120, 120, false, 80],
			[120, -1, false, 80],
			[120, -1, true, -1],
			// Zero-byte encrypted file: on-disk size equals header only (8192) — should NOT recalculate
			[8192, 0, false, 0],
			// Encrypted file with content beyond header but unencrypted_size=0 — SHOULD recalculate
			[16384, 0, false, 80],
		];
	}

	/**
	 * The unencrypted block size depends on the encoding stored in the file header,
	 * which the encryption module only knows once begin() has read the header.
	 */
	public function testFixUnencryptedSizeUsesBlockSizeOfFileEncoding(): void {
		$begun = false;
		$module = $this->createMock(IEncryptionModule::class);
		$module->method('begin')->willReturnCallback(function () use (&$begun) {
			$begun = true;
			return [];
		});
		$module->method('getUnencryptedBlockSize')->willReturnCallback(function (bool $signed) use (&$begun) {
			return $begun ? 6072 : 8096;
		});
		$module->method('decrypt')->willReturn(str_repeat('a', 42));
		$module->method('end')->willReturn('');

		$header = ['cipher' => 'AES-256-CTR', 'signed' => 'true', 'oc_encryption_module' => 'UNIT_TEST_MODULE'];
		$content = str_pad(Util::HEADER_START, $this->headerSize, '-') . str_repeat('x', 2 * 8192 + 100);
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $content);
		rewind($stream);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->with('legacy.txt')->willReturn(['fileid' => 42]);
		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);
		$sourceStorage->method('fopen')->with('legacy.txt', 'r')->willReturn($stream);
		$sourceStorage->method('getCache')->willReturn($cache);

		$expected = 2 * 6072 + 42;
		$cache->expects($this->once())->method('update')->with(42, ['unencrypted_size' => $expected]);

		$instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods(['getHeader', 'getHeaderSize', 'getEncryptionModule'])
			->getMock();
		$instance->method('getHeader')->willReturn($header);
		$instance->method('getHeaderSize')->willReturn($this->headerSize);
		$instance->method('getEncryptionModule')->willReturn($module);

		$this->assertEquals(
			$expected,
			$this->invokePrivate($instance, 'fixUnencryptedSize', ['legacy.txt', strlen($content), 0])
		);
	}

	/**
	 * filesize() remembers a recalculated size and updates the file cache whenever the
	 * remembered size is not identical to the cached one, which also dispatches an event.
	 */
	public function testFilesizeUpdatesRecalculatedSizeOnce(): void {
		$module = $this->createMock(IEncryptionModule::class);
		$module->method('begin')->willReturn([]);
		$module->method('getUnencryptedBlockSize')->willReturn(6072);
		$module->method('decrypt')->willReturn(str_repeat('a', 42));
		$module->method('end')->willReturn('');

		$header = ['cipher' => 'AES-256-CTR', 'signed' => 'true', 'oc_encryption_module' => 'UNIT_TEST_MODULE'];
		$content = str_pad(Util::HEADER_START, $this->headerSize, '-') . str_repeat('x', 2 * 8192 + 100);
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $content);
		rewind($stream);

		$entry = new CacheEntry(['fileid' => 42, 'encrypted' => true, 'encryptedVersion' => 1, 'size' => 0, 'unencrypted_size' => 0]);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->with('file.003')->willReturnCallback(function () use (&$entry) {
			return $entry;
		});
		$cache->expects($this->once())->method('update')
			->willReturnCallback(function (int $id, array $data) use (&$entry): void {
				$entry = new CacheEntry(array_merge($entry->getData(), $data));
			});
		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);
		$sourceStorage->method('filesize')->with('file.003')->willReturn(strlen($content));
		$sourceStorage->method('fopen')->with('file.003', 'r')->willReturn($stream);
		$sourceStorage->method('getCache')->willReturn($cache);

		$instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods(['getHeader', 'getHeaderSize', 'getEncryptionModule'])
			->getMock();
		$instance->method('getHeader')->willReturn($header);
		$instance->method('getHeaderSize')->willReturn($this->headerSize);
		$instance->method('getEncryptionModule')->willReturn($module);

		$expected = 2 * 6072 + 42;
		$this->assertSame($expected, $instance->filesize('file.003'));
		$this->assertSame($expected, $instance->filesize('file.003'));
	}

	/**
	 *
	 * @param string $source
	 * @param string $target
	 * @param $encryptionEnabled
	 * @param boolean $renameKeysReturn
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestCopyAndRename')]
	public function testRename($source,
		$target,
		$encryptionEnabled,
		$renameKeysReturn): void {
		if ($encryptionEnabled) {
			$this->keyStore
				->expects($this->once())
				->method('renameKeys')
				->willReturn($renameKeysReturn);
		} else {
			$this->keyStore
				->expects($this->never())->method('renameKeys');
		}
		$this->util->expects($this->any())
			->method('isFile')->willReturn(true);
		$this->encryptionManager->expects($this->once())
			->method('isEnabled')->willReturn($encryptionEnabled);

		$this->instance->mkdir($source);
		$this->instance->mkdir(dirname($target));
		$this->instance->rename($source, $target);
	}

	public function testCopyEncryption(): void {
		$this->instance->file_put_contents('source.txt', 'bar');
		$this->instance->copy('source.txt', 'target.txt');
		$this->assertSame('bar', $this->instance->file_get_contents('target.txt'));
		$targetMeta = $this->instance->getMetaData('target.txt');
		$sourceMeta = $this->instance->getMetaData('source.txt');
		$this->assertSame($sourceMeta['encrypted'], $targetMeta['encrypted']);
		$this->assertSame($sourceMeta['size'], $targetMeta['size']);
	}

	/**
	 * data provider for testCopyTesting() and dataTestCopyAndRename()
	 *
	 * @return array
	 */
	public static function dataTestCopyAndRename(): array {
		return [
			['source', 'target', true, false, false],
			['source', 'target', true, true, false],
			['source', '/subFolder/target', true, false, false],
			['source', '/subFolder/target', true, true, true],
			['source', '/subFolder/target', false, true, false],
		];
	}

	public function testIsLocal(): void {
		$this->encryptionManager->expects($this->once())
			->method('isEnabled')->willReturn(true);
		$this->assertFalse($this->instance->isLocal());
	}

	/**
	 *
	 * @param string $path
	 * @param boolean $rmdirResult
	 * @param boolean $isExcluded
	 * @param boolean $encryptionEnabled
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestRmdir')]
	public function testRmdir($path, $rmdirResult, $isExcluded, $encryptionEnabled): void {
		$sourceStorage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()->getMock();

		$util = $this->getMockBuilder('\OC\Encryption\Util')->disableOriginalConstructor()->getMock();

		$sourceStorage->expects($this->once())->method('rmdir')->willReturn($rmdirResult);
		$util->expects($this->any())->method('isExcluded')->willReturn($isExcluded);
		$this->encryptionManager->expects($this->any())->method('isEnabled')->willReturn($encryptionEnabled);

		$encryptionStorage = new Encryption(
			[
				'storage' => $sourceStorage,
				'root' => 'foo',
				'mountPoint' => '/mountPoint',
				'mount' => $this->mount
			],
			$this->encryptionManager,
			$util,
			$this->logger,
			$this->file,
			null,
			$this->keyStore,
			$this->mountManager,
			$this->arrayCache,
		);

		if ($rmdirResult === true && $isExcluded === false && $encryptionEnabled === true) {
			$this->keyStore->expects($this->once())->method('deleteAllFileKeys')->with('/mountPoint' . $path);
		} else {
			$this->keyStore->expects($this->never())->method('deleteAllFileKeys');
		}

		$encryptionStorage->rmdir($path);
	}

	public static function dataTestRmdir(): array {
		return [
			['/file.txt', true, true, true],
			['/file.txt', false, true, true],
			['/file.txt', true, false, true],
			['/file.txt', false, false, true],
			['/file.txt', true, true, false],
			['/file.txt', false, true, false],
			['/file.txt', true, false, false],
			['/file.txt', false, false, false],
		];
	}

	/**
	 *
	 * @param boolean $excluded
	 * @param boolean $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestCopyKeys')]
	public function testCopyKeys($excluded, $expected): void {
		$this->util->expects($this->once())
			->method('isExcluded')
			->willReturn($excluded);

		if ($excluded) {
			$this->keyStore->expects($this->never())->method('copyKeys');
		} else {
			$this->keyStore->expects($this->once())->method('copyKeys')->willReturn(true);
		}

		$this->assertSame($expected,
			self::invokePrivate($this->instance, 'copyKeys', ['/source', '/target'])
		);
	}

	public static function dataTestCopyKeys(): array {
		return [
			[true, false],
			[false, true],
		];
	}

	/**
	 *
	 * @param string $path
	 * @param bool $strippedPathExists
	 * @param string $strippedPath
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestGetHeader')]
	public function testGetHeader($path, $strippedPathExists, $strippedPath): void {
		$sourceStorage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()->getMock();

		$util = $this->getMockBuilder('\OC\Encryption\Util')
			->setConstructorArgs(
				[
					new View(),
					new Manager(
						$this->config,
						$this->createMock(ICacheFactory::class),
						$this->createMock(IEventDispatcher::class),
						$this->createMock(LoggerInterface::class),
					),
					$this->groupManager,
					$this->config,
					$this->arrayCache
				]
			)->getMock();

		$cache = $this->getMockBuilder('\OC\Files\Cache\Cache')
			->disableOriginalConstructor()->getMock();
		$cache->expects($this->any())
			->method('get')
			->willReturnCallback(function ($path) {
				return ['encrypted' => true, 'path' => $path];
			});

		$instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods(['getCache', 'readFirstBlock'])
			->getMock();

		$instance->method('getCache')->willReturn($cache);

		$util->method('parseRawHeader')
			->willReturn([Util::HEADER_ENCRYPTION_MODULE_KEY => 'OC_DEFAULT_MODULE']);

		if ($strippedPathExists) {
			$instance->method('readFirstBlock')
				->with($strippedPath)->willReturn('');
		} else {
			$instance->method('readFirstBlock')
				->with($path)->willReturn('');
		}

		$util->expects($this->once())->method('stripPartialFileExtension')
			->with($path)->willReturn($strippedPath);
		$sourceStorage->expects($this->once())
			->method('is_file')
			->with($strippedPath)
			->willReturn($strippedPathExists);

		$this->invokePrivate($instance, 'getHeader', [$path]);
	}

	public static function dataTestGetHeader(): array {
		return [
			['/foo/bar.txt', false, '/foo/bar.txt'],
			['/foo/bar.txt.part', false, '/foo/bar.txt'],
			['/foo/bar.txt.ocTransferId7437493.part', false, '/foo/bar.txt'],
			['/foo/bar.txt.part', true, '/foo/bar.txt'],
			['/foo/bar.txt.ocTransferId7437493.part', true, '/foo/bar.txt'],
		];
	}

	/**
	 * test if getHeader adds the default module correctly to the header for
	 * legacy files
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestGetHeaderAddLegacyModule')]
	public function testGetHeaderAddLegacyModule($header, $isEncrypted, $strippedPathExists, $expected): void {
		$sourceStorage = $this->getMockBuilder(\OC\Files\Storage\Storage::class)
			->disableOriginalConstructor()->getMock();

		$sourceStorage->expects($this->once())
			->method('is_file')
			->with('test.txt')
			->willReturn($strippedPathExists);

		$util = $this->getMockBuilder(Util::class)
			->onlyMethods(['stripPartialFileExtension', 'parseRawHeader'])
			->setConstructorArgs([new View(), new Manager(
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			), $this->groupManager, $this->config, $this->arrayCache])
			->getMock();
		$util->expects($this->any())
			->method('stripPartialFileExtension')
			->willReturnCallback(function ($path) {
				return $path;
			});

		$cache = $this->createMock(Cache::class);
		$cache->expects($this->any())
			->method('get')
			->willReturnCallback(function ($path) use ($isEncrypted) {
				return ['encrypted' => $isEncrypted, 'path' => $path];
			});

		$instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache,
				]
			)
			->onlyMethods(['readFirstBlock', 'getCache'])
			->getMock();

		$instance->method('readFirstBlock')->willReturn('');

		$util->method(('parseRawHeader'))->willReturn($header);
		$instance->method('getCache')->willReturn($cache);

		$result = $this->invokePrivate($instance, 'getHeader', ['test.txt']);
		$this->assertSameSize($expected, $result);
		foreach ($result as $key => $value) {
			$this->assertArrayHasKey($key, $expected);
			$this->assertSame($expected[$key], $value);
		}
	}

	public static function dataTestGetHeaderAddLegacyModule(): array {
		return [
			[['cipher' => 'AES-128'], true, true, ['cipher' => 'AES-128', Util::HEADER_ENCRYPTION_MODULE_KEY => 'OC_DEFAULT_MODULE']],
			[[], true, false, []],
			[[], true, true, [Util::HEADER_ENCRYPTION_MODULE_KEY => 'OC_DEFAULT_MODULE']],
			[[], false, true, []],
		];
	}

	public static function dataCopyBetweenStorage(): array {
		return [
			[true, true, true],
			[true, false, false],
			[false, true, false],
			[false, false, false],
		];
	}

	public static function dataUpdateEncryptedVersion(): array {
		return [
			// the target is written through the encryption stream, which signs its blocks
			// with the version that follows the version of the file they replace
			'copy onto an existing file' => [['encryptedVersion' => 4], ['encryptedVersion' => 3], false, 3],
			'copy onto a new file' => [['encryptedVersion' => 4], false, false, 1],
			'copy onto a file that is not encrypted yet' => [['encryptedVersion' => 4], ['encryptedVersion' => 0], false, 1],
			// a 1:1 copy reuses the keys and the ciphertext of the source
			'1:1 copy' => [['encryptedVersion' => 5], false, true, 5],
			'1:1 copy of a file that is not encrypted yet' => [['encryptedVersion' => 0], false, true, 1],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataUpdateEncryptedVersion')]
	public function testUpdateEncryptedVersion(
		array|false $sourceCacheEntry,
		array|false $targetCacheEntry,
		bool $keepEncryptionVersion,
		int $expectedVersion,
	): void {
		$sourceCache = $this->createMock(ICache::class);
		$sourceCache->method('get')
			->with('source.txt')
			->willReturn($sourceCacheEntry);
		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);
		$sourceStorage->method('getCache')
			->willReturn($sourceCache);

		$targetCache = $this->createMock(ICache::class);
		$targetCache->method('get')
			->with('target.txt')
			->willReturn($targetCacheEntry);
		$targetCache->expects($this->once())
			->method('put')
			->with('target.txt', ['encrypted' => true, 'encryptedVersion' => $expectedVersion]);

		$instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $this->sourceStorage,
						'root' => 'foo',
						'mountPoint' => '/',
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache
				]
			)
			->onlyMethods(['getCache', 'getEncryptionModule'])
			->getMock();
		$instance->method('getCache')->willReturn($targetCache);
		$instance->method('getEncryptionModule')->willReturn($this->encryptionModule);

		$this->encryptionManager->expects($this->any())
			->method('isEnabled')
			->willReturn(true);
		global $mockedMountPointEncryptionEnabled;
		$mockedMountPointEncryptionEnabled = true;

		$this->invokePrivate($instance, 'updateEncryptedVersion', [$sourceStorage, 'source.txt', 'target.txt', false, $keepEncryptionVersion]);
	}

	public function testCopyBetweenStorageMinimumEncryptedVersion(): void {
		$storage2 = $this->createMock(\OC\Files\Storage\Storage::class);

		$sourceInternalPath = $targetInternalPath = 'file.txt';
		$preserveMtime = $isRename = false;

		$storage2->expects($this->any())
			->method('fopen')
			->willReturnCallback(function ($path, $mode) {
				$temp = Server::get(ITempManager::class);
				return fopen($temp->getTemporaryFile(), $mode);
			});
		$storage2->method('getId')
			->willReturn('stroage2');
		$cache = $this->createMock(ICache::class);
		$cache->expects($this->once())
			->method('get')
			->with($sourceInternalPath)
			->willReturn(['encryptedVersion' => 0]);
		$storage2->expects($this->once())
			->method('getCache')
			->willReturn($cache);
		$this->encryptionManager->expects($this->any())
			->method('isEnabled')
			->willReturn(true);
		global $mockedMountPointEncryptionEnabled;
		$mockedMountPointEncryptionEnabled = true;

		$expectedCachePut = [
			'encrypted' => true,
		];
		$expectedCachePut['encryptedVersion'] = 1;

		$this->cache->expects($this->once())
			->method('put')
			->with($sourceInternalPath, $expectedCachePut);

		$this->invokePrivate($this->instance, 'copyBetweenStorage', [$storage2, $sourceInternalPath, $targetInternalPath, $preserveMtime, $isRename]);

		$this->assertFalse(false);
	}

	/**
	 *
	 * @param bool $encryptionEnabled
	 * @param bool $mountPointEncryptionEnabled
	 * @param bool $expectedEncrypted
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataCopyBetweenStorage')]
	public function testCopyBetweenStorage($encryptionEnabled, $mountPointEncryptionEnabled, $expectedEncrypted): void {
		$storage2 = $this->createMock(\OC\Files\Storage\Storage::class);

		$sourceInternalPath = $targetInternalPath = 'file.txt';
		$preserveMtime = $isRename = false;

		$storage2->expects($this->any())
			->method('fopen')
			->willReturnCallback(function ($path, $mode) {
				$temp = Server::get(ITempManager::class);
				return fopen($temp->getTemporaryFile(), $mode);
			});
		$storage2->method('getId')
			->willReturn('stroage2');
		if ($expectedEncrypted) {
			$cache = $this->createMock(ICache::class);
			$cache->expects($this->once())
				->method('get')
				->with($sourceInternalPath)
				->willReturn(['encryptedVersion' => 12345]);
			$storage2->expects($this->once())
				->method('getCache')
				->willReturn($cache);
		}
		$this->encryptionManager->expects($this->any())
			->method('isEnabled')
			->willReturn($encryptionEnabled);
		// FIXME can not overwrite the return after definition
		//		$this->mount->expects($this->at(0))
		//			->method('getOption')
		//			->with('encrypt', true)
		//			->willReturn($mountPointEncryptionEnabled);
		global $mockedMountPointEncryptionEnabled;
		$mockedMountPointEncryptionEnabled = $mountPointEncryptionEnabled;

		$expectedCachePut = [
			'encrypted' => $expectedEncrypted,
		];
		if ($expectedEncrypted === true) {
			$expectedCachePut['encryptedVersion'] = 1;
		}

		$this->arrayCache->expects($this->never())->method('set');

		$this->cache->expects($this->once())
			->method('put')
			->with($sourceInternalPath, $expectedCachePut);

		$this->invokePrivate($this->instance, 'copyBetweenStorage', [$storage2, $sourceInternalPath, $targetInternalPath, $preserveMtime, $isRename]);

		$this->assertFalse(false);
	}

	public static function dataCopyBetweenStorageKeysSource(): array {
		return [
			'own storage' => [[], 'files/shared/folder', 'files/shared/folder'],
			'folder in a received share' => [[['share', 'files/shared']], 'folder', 'files/shared/folder'],
			'root of a received share' => [[['share', 'files/shared/folder']], '', 'files/shared/folder'],
			'received share behind a mask' => [[['share', 'files/shared'], ['mask', '']], 'folder', 'files/shared/folder'],
			'received share of a received share' => [[['share', 'files'], ['share', 'shared']], 'folder', 'files/shared/folder'],
			// a jail that is not a share passes the mount options on to the storage it wraps
			'jail' => [[['jail', 'files/shared']], 'folder', 'folder'],
		];
	}

	/**
	 * The keys of the source are looked up below the mount point the source storage
	 * names, so the path has to be relative to the storage that mount point belongs to.
	 *
	 * @param list<array{string, string}> $wrappers
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataCopyBetweenStorageKeysSource')]
	public function testCopyBetweenStorageKeysSource(array $wrappers, string $sourceInternalPath, string $expectedKeysPath): void {
		$sourceStorage = $this->createMock(Temporary::class);
		$sourceStorage->method('instanceOfStorage')
			->willReturnCallback(fn (string $class): bool => is_a(Temporary::class, $class, true));
		$sourceStorage->method('getMountOption')
			->with('mount_point')
			->willReturn('/owner/');
		$sourceStorage->expects($this->once())
			->method('is_dir')
			->with('files/shared/folder')
			->willReturn(false);
		$sourceStorage->method('fopen')
			->willReturnCallback(fn (string $path, string $mode) => fopen(Server::get(ITempManager::class)->getTemporaryFile(), $mode));
		$sourceCache = $this->createMock(ICache::class);
		$sourceCache->method('get')
			->willReturn(['encrypted' => true, 'encryptedVersion' => 1]);
		$sourceStorage->method('getCache')
			->willReturn($sourceCache);

		foreach ($wrappers as [$type, $root]) {
			$sourceStorage = match ($type) {
				// like \OCA\Files_Sharing\SharedStorage, which answers with the mount
				// options of the share owner's storage
				'share' => new class(['storage' => $sourceStorage, 'root' => $root]) extends Jail implements ISharedStorage {
					public function getShare(): IShare {
						throw new \BadMethodCallException();
					}
				},
				'jail' => new Jail(['storage' => $sourceStorage, 'root' => $root]),
				'mask' => new PermissionsMask(['storage' => $sourceStorage, 'mask' => Constants::PERMISSION_READ]),
			};
		}

		$this->keyStore->expects($this->once())
			->method('copyKeys')
			->with('/owner/' . $expectedKeysPath, '/target')
			->willReturn(true);

		$this->assertTrue($this->instance->copyFromStorage($sourceStorage, $sourceInternalPath, 'target', false, true));
	}

	/**
	 *
	 * @param string $sourceInternalPath
	 * @param string $targetInternalPath
	 * @param bool $copyResult
	 * @param bool $encrypted
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestCopyBetweenStorageVersions')]
	public function testCopyBetweenStorageVersions($sourceInternalPath, $targetInternalPath, $copyResult, $encrypted): void {
		$sourceStorage = $this->createMock(\OC\Files\Storage\Storage::class);

		$targetStorage = $this->createMock(\OC\Files\Storage\Storage::class);

		$cache = $this->getMockBuilder('\OC\Files\Cache\Cache')
			->disableOriginalConstructor()->getMock();

		$mountPoint = '/mountPoint';

		/** @var Encryption |MockObject $instance */
		$instance = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					[
						'storage' => $targetStorage,
						'root' => 'foo',
						'mountPoint' => $mountPoint,
						'mount' => $this->mount
					],
					$this->encryptionManager,
					$this->util,
					$this->logger,
					$this->file,
					null,
					$this->keyStore,
					$this->mountManager,
					$this->arrayCache
				]
			)
			->onlyMethods(['updateUnencryptedSize', 'getCache'])
			->getMock();

		$targetStorage->expects($this->once())->method('copyFromStorage')
			->with($sourceStorage, $sourceInternalPath, $targetInternalPath)
			->willReturn($copyResult);

		$instance->expects($this->any())->method('getCache')
			->willReturn($cache);

		$this->arrayCache->expects($this->once())->method('set')
			->with('encryption_copy_version_' . $sourceInternalPath, true);

		if ($copyResult) {
			$cache->expects($this->once())->method('get')
				->with($sourceInternalPath)
				->willReturn(new CacheEntry(['encrypted' => $encrypted, 'size' => 42]));
			if ($encrypted) {
				$instance->expects($this->once())->method('updateUnencryptedSize')
					->with($mountPoint . $targetInternalPath, 42);
			} else {
				$instance->expects($this->never())->method('updateUnencryptedSize');
			}
		} else {
			$instance->expects($this->never())->method('updateUnencryptedSize');
		}

		$result = $this->invokePrivate(
			$instance,
			'copyBetweenStorage',
			[
				$sourceStorage,
				$sourceInternalPath,
				$targetInternalPath,
				false,
				false
			]
		);

		$this->assertSame($copyResult, $result);
	}

	public static function dataTestCopyBetweenStorageVersions(): array {
		return [
			['/files/foo.txt', '/files_versions/foo.txt.768743', true, true],
			['/files/foo.txt', '/files_versions/foo.txt.768743', true, false],
			['/files/foo.txt', '/files_versions/foo.txt.768743', false, true],
			['/files/foo.txt', '/files_versions/foo.txt.768743', false, false],
			['/files_versions/foo.txt.6487634', '/files/foo.txt', true, true],
			['/files_versions/foo.txt.6487634', '/files/foo.txt', true, false],
			['/files_versions/foo.txt.6487634', '/files/foo.txt', false, true],
			['/files_versions/foo.txt.6487634', '/files/foo.txt', false, false],
		];
	}

	public static function dataCopyBetweenStorageFileKey(): array {
		return [
			'a copy gets a file key of its own' => ['source.txt', 'target.txt', false, ['encrypted' => true, 'encryptedVersion' => 1], false],
			'a moved file keeps its file key' => ['source.txt', 'target.txt', true, ['encrypted' => true, 'encryptedVersion' => 1], true],
			'a moved file without a cache entry gets a file key of its own' => ['source.txt', 'target.txt', true, false, false],
			// the versions are encrypted, as the mocked encryption module encrypts every path
			'a moved file that is not encrypted keeps the key of its versions' => ['source.txt', 'target.txt', true, ['encrypted' => false, 'encryptedVersion' => 0], true],
			'a copy from one trash bin to another keeps the file key' => ['files_trashbin/file.txt.d1', 'files_trashbin/file.txt.d1', false, ['encrypted' => true, 'encryptedVersion' => 1], true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataCopyBetweenStorageFileKey')]
	public function testCopyBetweenStorageFileKey(string $sourceInternalPath, string $targetInternalPath, bool $isRename, array|false $sourceCacheEntry, bool $keepsFileKey): void {
		$storage2 = $this->createMock(Temporary::class);
		$storage2->method('fopen')
			->willReturnCallback(function ($path, $mode) {
				$temp = Server::get(ITempManager::class);
				return fopen($temp->getTemporaryFile(), $mode);
			});
		$storage2->method('instanceOfStorage')
			->willReturn(true);
		$storage2->method('getMountOption')
			->with('mount_point')
			->willReturn('/source');
		$storage2->method('getOwner')
			->willReturn('owner');
		$sourceCache = $this->createMock(ICache::class);
		$sourceCache->method('get')
			->willReturn($sourceCacheEntry);
		$storage2->method('getCache')
			->willReturn($sourceCache);
		$this->sourceStorage->mkdir('files_trashbin');

		$this->keyStore->expects($keepsFileKey ? $this->once() : $this->never())
			->method('copyKeys')
			->with('/source/' . $sourceInternalPath, '/' . $targetInternalPath)
			->willReturn(true);

		$this->assertTrue(
			$this->invokePrivate($this->instance, 'copyBetweenStorage', [$storage2, $sourceInternalPath, $targetInternalPath, false, $isRename])
		);
	}

	/**
	 * The versions of a copied file are read and written through the encryption
	 * streams like the file itself. A version that can not be decrypted is left out.
	 */
	#[\PHPUnit\Framework\Attributes\TestWith([false])]
	#[\PHPUnit\Framework\Attributes\TestWith([true])]
	public function testCopyBetweenStorageVersionOfCopy(bool $decryptionFails): void {
		$sourceInternalPath = 'files_versions/source.txt.v1';
		$targetInternalPath = 'files_versions/target.txt.v1';

		$decryptedOnce = false;
		$storage2 = $this->createMock(Temporary::class);
		$storage2->method('fopen')
			->willReturnCallback(function ($path, $mode) use ($decryptionFails, &$decryptedOnce) {
				if ($decryptionFails && !$decryptedOnce) {
					$decryptedOnce = true;
					throw new GenericEncryptionException('Bad Signature');
				}
				$temp = Server::get(ITempManager::class)->getTemporaryFile();
				file_put_contents($temp, 'version');
				return fopen($temp, $mode);
			});
		$this->sourceStorage->mkdir('files_versions');

		$this->keyStore->expects($this->never())->method('copyKeys');
		$this->arrayCache->expects($this->never())->method('set');

		$this->assertTrue(
			$this->invokePrivate($this->instance, 'copyBetweenStorage', [$storage2, $sourceInternalPath, $targetInternalPath, false, false])
		);
		if ($decryptionFails) {
			$this->assertFalse($this->sourceStorage->file_exists($targetInternalPath));
		} else {
			$this->assertEquals('version', $this->sourceStorage->file_get_contents($targetInternalPath));
		}
	}

	/**
	 * @param string $path
	 * @param bool $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestIsVersion')]
	public function testIsVersion($path, $expected): void {
		$this->assertSame($expected,
			$this->invokePrivate($this->instance, 'isVersion', [$path])
		);
	}

	public static function dataTestIsVersion(): array {
		return [
			['files_versions/foo', true],
			['/files_versions/foo', true],
			['//files_versions/foo', true],
			['files/versions/foo', false],
			['files/files_versions/foo', false],
			['files_versions_test/foo', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestShouldEncrypt')]
	public function testShouldEncrypt(
		bool $encryptionEnabled,
		bool|string $encryptMountPoint,
		?bool $encryptionModule,
		bool $encryptionModuleShouldEncrypt,
		bool $expected,
	): void {
		$encryptionManager = $this->createMock(\OC\Encryption\Manager::class);
		$util = $this->createMock(Util::class);
		$fileHelper = $this->createMock(IFile::class);
		$keyStorage = $this->createMock(IStorage::class);
		$mountManager = $this->createMock(\OC\Files\Mount\Manager::class);
		$mount = $this->createMock(IMountPoint::class);
		$arrayCache = $this->createMock(ArrayCache::class);
		$path = '/welcome.txt';
		$fullPath = 'admin/files/welcome.txt';
		$defaultEncryptionModule = $this->createMock(IEncryptionModule::class);

		$wrapper = $this->getMockBuilder(Encryption::class)
			->setConstructorArgs(
				[
					['mountPoint' => '', 'mount' => $mount, 'storage' => null],
					$encryptionManager,
					$util,
					$this->logger,
					$fileHelper,
					null,
					$keyStorage,
					$mountManager,
					$arrayCache
				]
			)
			->onlyMethods(['getFullPath', 'getEncryptionModule'])
			->getMock();

		$encryptionManager->method('isEnabled')->willReturn($encryptionEnabled);

		if ($encryptionModule === true) {
			/** @var IEncryptionModule|MockObject $encryptionModule */
			$encryptionModule = $this->createMock(IEncryptionModule::class);
		}

		$wrapper->method('getFullPath')->with($path)->willReturn($fullPath);
		$wrapper->expects(($encryptionEnabled && $encryptMountPoint) ? $this->once() : $this->never())
			->method('getEncryptionModule')
			->with($fullPath)
			->willReturnCallback(
				function () use ($encryptionModule) {
					if ($encryptionModule === false) {
						throw new ModuleDoesNotExistsException();
					}
					return $encryptionModule;
				}
			);
		$mount->expects($encryptionEnabled ? $this->once() : $this->never())
			->method('getOption')->with('encrypt', true)
			->willReturn($encryptMountPoint);

		if ($encryptionModule !== null && $encryptionModule !== false) {
			$encryptionModule
				->method('shouldEncrypt')
				->with($fullPath)
				->willReturn($encryptionModuleShouldEncrypt);
		}

		if ($encryptionModule === null) {
			$encryptionManager->expects($this->once())
				->method('getEncryptionModule')
				->willReturn($defaultEncryptionModule);
		}
		$defaultEncryptionModule->method('shouldEncrypt')->willReturn(true);

		$result = $this->invokePrivate($wrapper, 'shouldEncrypt', [$path]);

		$this->assertSame($expected, $result);
	}

	public static function dataTestShouldEncrypt(): array {
		return [
			[true, false, false, false, false],
			[true, '', false, false, false],
			[true, true, false, false, false],
			[true, true, true, false, false],
			[true, true, true, true, true],
			[true, true, null, false, true],
			[false, true, true, true, false],
		];
	}
}
