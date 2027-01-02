<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use OC\Core\AppInfo\ConfigLexicon;
use OC\Files\ObjectStore\StorageObjectStore;
use OC\Files\Storage\Temporary;
use OC\Files\Storage\Wrapper\Jail;
use OC\Files\Storage\Wrapper\PermissionsMask;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\IAppConfig;
use OCP\Server;
use Test\Files\Storage\Storage;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class ObjectStoreStorageTest extends Storage {
	/** @var ObjectStoreStorageOverwrite */
	protected $instance;

	/**
	 * @var IObjectStore
	 */
	private $objectStorage;

	/** @var ObjectStoreStorageOverwrite[] */
	private array $limitedStorages = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$baseStorage = new Temporary();
		$this->objectStorage = new StorageObjectStore($baseStorage);
		$config['objectstore'] = $this->objectStorage;
		$this->instance = new ObjectStoreStorageOverwrite($config);
	}

	#[\Override]
	protected function tearDown(): void {
		if (is_null($this->instance)) {
			return;
		}
		$this->instance->getCache()->clear();
		foreach ($this->limitedStorages as $storage) {
			$storage->getCache()->clear();
		}
		Server::get(IAppConfig::class)->deleteKey('core', ConfigLexicon::OBJECTSTORE_HASHED_STORAGES);

		parent::tearDown();
	}

	#[\Override]
	public function testStat(): void {
		$textFile = \OC::$SERVERROOT . '/tests/data/lorem.txt';
		$ctimeStart = time();
		$this->instance->file_put_contents('/lorem.txt', file_get_contents($textFile));
		$this->assertTrue($this->instance->isReadable('/lorem.txt'));
		$ctimeEnd = time();
		$mTime = $this->instance->filemtime('/lorem.txt');

		// check that ($ctimeStart - 5) <= $mTime <= ($ctimeEnd + 1)
		$this->assertGreaterThanOrEqual(($ctimeStart - 5), $mTime);
		$this->assertLessThanOrEqual(($ctimeEnd + 1), $mTime);
		$this->assertEquals(filesize($textFile), $this->instance->filesize('/lorem.txt'));

		$stat = $this->instance->stat('/lorem.txt');
		//only size and mtime are required in the result
		$this->assertEquals($stat['size'], $this->instance->filesize('/lorem.txt'));
		$this->assertEquals($stat['mtime'], $mTime);

		if ($this->instance->touch('/lorem.txt', 100) !== false) {
			$mTime = $this->instance->filemtime('/lorem.txt');
			$this->assertEquals($mTime, 100);
		}
	}

	#[\Override]
	public function testCheckUpdate(): void {
		$this->markTestSkipped('Detecting external changes is not supported on object storages');
	}

	#[\Override]
	#[\PHPUnit\Framework\Attributes\DataProvider('copyAndMoveProvider')]
	public function testMove($source, $target): void {
		$this->initSourceAndTarget($source);
		$sourceId = $this->instance->getCache()->getId(ltrim($source, '/'));
		$this->assertNotEquals(-1, $sourceId);

		$this->instance->rename($source, $target);

		$this->assertTrue($this->instance->file_exists($target), $target . ' was not created');
		$this->assertFalse($this->instance->file_exists($source), $source . ' still exists');
		$this->assertSameAsLorem($target);

		$targetId = $this->instance->getCache()->getId(ltrim($target, '/'));
		$this->assertSame($sourceId, $targetId, 'fileid must be stable on move or shares will break');
	}

	#[\Override]
	public function testRenameDirectory(): void {
		$this->instance->mkdir('source');
		$this->instance->file_put_contents('source/test1.txt', 'foo');
		$this->instance->file_put_contents('source/test2.txt', 'qwerty');
		$this->instance->mkdir('source/subfolder');
		$this->instance->file_put_contents('source/subfolder/test.txt', 'bar');
		$sourceId = $this->instance->getCache()->getId('source');
		$this->assertNotEquals(-1, $sourceId);
		$this->instance->rename('source', 'target');

		$this->assertFalse($this->instance->file_exists('source'));
		$this->assertFalse($this->instance->file_exists('source/test1.txt'));
		$this->assertFalse($this->instance->file_exists('source/test2.txt'));
		$this->assertFalse($this->instance->file_exists('source/subfolder'));
		$this->assertFalse($this->instance->file_exists('source/subfolder/test.txt'));

		$this->assertTrue($this->instance->file_exists('target'));
		$this->assertTrue($this->instance->file_exists('target/test1.txt'));
		$this->assertTrue($this->instance->file_exists('target/test2.txt'));
		$this->assertTrue($this->instance->file_exists('target/subfolder'));
		$this->assertTrue($this->instance->file_exists('target/subfolder/test.txt'));

		$this->assertEquals('foo', $this->instance->file_get_contents('target/test1.txt'));
		$this->assertEquals('qwerty', $this->instance->file_get_contents('target/test2.txt'));
		$this->assertEquals('bar', $this->instance->file_get_contents('target/subfolder/test.txt'));
		$targetId = $this->instance->getCache()->getId('target');
		$this->assertSame($sourceId, $targetId, 'fileid must be stable on move or shares will break');
	}

	#[\Override]
	public function testRenameOverWriteDirectory(): void {
		$this->instance->mkdir('source');
		$this->instance->file_put_contents('source/test1.txt', 'foo');
		$sourceId = $this->instance->getCache()->getId('source');
		$this->assertNotEquals(-1, $sourceId);

		$this->instance->mkdir('target');
		$this->instance->file_put_contents('target/test1.txt', 'bar');
		$this->instance->file_put_contents('target/test2.txt', 'bar');

		$this->instance->rename('source', 'target');

		$this->assertFalse($this->instance->file_exists('source'));
		$this->assertFalse($this->instance->file_exists('source/test1.txt'));
		$this->assertFalse($this->instance->file_exists('target/test2.txt'));
		$this->assertEquals('foo', $this->instance->file_get_contents('target/test1.txt'));
		$targetId = $this->instance->getCache()->getId('target');
		$this->assertSame($sourceId, $targetId, 'fileid must be stable on move or shares will break');
	}

	#[\Override]
	public function testRenameOverWriteDirectoryOverFile(): void {
		$this->instance->mkdir('source');
		$this->instance->file_put_contents('source/test1.txt', 'foo');
		$sourceId = $this->instance->getCache()->getId('source');
		$this->assertNotEquals(-1, $sourceId);

		$this->instance->file_put_contents('target', 'bar');

		$this->instance->rename('source', 'target');

		$this->assertFalse($this->instance->file_exists('source'));
		$this->assertFalse($this->instance->file_exists('source/test1.txt'));
		$this->assertEquals('foo', $this->instance->file_get_contents('target/test1.txt'));
		$targetId = $this->instance->getCache()->getId('target');
		$this->assertSame($sourceId, $targetId, 'fileid must be stable on move or shares will break');
	}

	public function testWriteObjectSilentFailure(): void {
		$objectStore = $this->instance->getObjectStore();
		$this->instance->setObjectStore(new FailWriteObjectStore($objectStore));

		try {
			$this->instance->file_put_contents('test.txt', 'foo');
			$this->fail('expected exception');
		} catch (\Exception $e) {
			$this->assertStringStartsWith('Object not found after writing', $e->getMessage());
		}
		$this->assertFalse($this->instance->file_exists('test.txt'));
	}

	public function testWriteObjectSilentFailureNoCheck(): void {
		$objectStore = $this->instance->getObjectStore();
		$this->instance->setObjectStore(new FailWriteObjectStore($objectStore));
		$this->instance->setValidateWrites(false);

		$this->instance->file_put_contents('test.txt', 'foo');
		$this->assertTrue($this->instance->file_exists('test.txt'));
	}

	public function testDeleteObjectFailureKeepCache(): void {
		$objectStore = $this->instance->getObjectStore();
		$this->instance->setObjectStore(new FailDeleteObjectStore($objectStore));
		$cache = $this->instance->getCache();

		$this->instance->file_put_contents('test.txt', 'foo');

		$this->assertTrue($cache->inCache('test.txt'));

		$this->assertFalse($this->instance->unlink('test.txt'));

		$this->assertTrue($cache->inCache('test.txt'));

		$this->instance->mkdir('foo');
		$this->instance->file_put_contents('foo/test.txt', 'foo');

		$this->assertTrue($cache->inCache('foo'));
		$this->assertTrue($cache->inCache('foo/test.txt'));

		$this->instance->rmdir('foo');

		$this->assertTrue($cache->inCache('foo'));
		$this->assertTrue($cache->inCache('foo/test.txt'));
	}

	public function testCopyBetweenJails(): void {
		$this->instance->mkdir('a');
		$this->instance->mkdir('b');
		$jailA = new Jail([
			'storage' => $this->instance,
			'root' => 'a'
		]);
		$jailB = new Jail([
			'storage' => $this->instance,
			'root' => 'b'
		]);
		$jailA->mkdir('sub');
		$jailA->file_put_contents('1.txt', '1');
		$jailA->file_put_contents('sub/2.txt', '2');
		$jailA->file_put_contents('sub/3.txt', '3');

		$jailB->copyFromStorage($jailA, '', 'target');

		$this->assertEquals('1', $this->instance->file_get_contents('b/target/1.txt'));
		$this->assertEquals('2', $this->instance->file_get_contents('b/target/sub/2.txt'));
		$this->assertEquals('3', $this->instance->file_get_contents('b/target/sub/3.txt'));
	}

	public function testMoveFromNonDeletableJail(): void {
		$this->instance->mkdir('a');
		$this->instance->mkdir('b');
		$this->instance->file_put_contents('a/1.txt', '1');
		$jailA = new Jail([
			'storage' => new PermissionsMask([
				'storage' => $this->instance,
				'mask' => Constants::PERMISSION_ALL & ~Constants::PERMISSION_DELETE,
			]),
			'root' => 'a'
		]);
		$jailB = new Jail([
			'storage' => $this->instance,
			'root' => 'b'
		]);

		$this->assertFalse($jailB->moveFromStorage($jailA, '1.txt', '1.txt'));
		$this->assertEquals('1', $this->instance->file_get_contents('a/1.txt'));
		$this->assertFalse($this->instance->file_exists('b/1.txt'));
	}

	public function testCopyGrantsPermissions(): void {
		$config['objectstore'] = $this->objectStorage;
		$instance = new ObjectStoreStorageOverwrite($config);

		$cache = $instance->getCache();

		$instance->file_put_contents('test.txt', 'foo');
		$this->assertTrue($cache->inCache('test.txt'));

		$cache->update($cache->getId('test.txt'), ['permissions' => Constants::PERMISSION_READ]);
		$this->assertEquals(Constants::PERMISSION_READ, $instance->getPermissions('test.txt'));

		$this->assertTrue($instance->copy('test.txt', 'new.txt'));

		$this->assertTrue($cache->inCache('new.txt'));
		$this->assertEquals(Constants::PERMISSION_ALL - Constants::PERMISSION_CREATE, $instance->getPermissions('new.txt'));
	}

	public function testCopyFolderSize(): void {
		$cache = $this->instance->getCache();

		$this->instance->mkdir('source');
		$this->instance->file_put_contents('source/test.txt', 'foo');
		$this->instance->getUpdater()->update('source/test.txt');
		$this->assertEquals(3, $cache->get('source')->getSize());

		$this->assertTrue($this->instance->copy('source', 'target'));

		$this->assertEquals(3, $cache->get('target')->getSize());
	}

	public function testFopenWriteInDottedDirectoryWithoutExtension(): void {
		$dir = '0. Folder.With.Dots/Subfolder';
		$this->instance->mkdir($dir);

		$filePath = $dir . '/extensionlessfile';
		$handle = $this->instance->fopen($filePath, 'w');
		$this->assertIsResource($handle);

		fwrite($handle, 'sample content');
		fclose($handle);

		$this->assertTrue($this->instance->file_exists($filePath));
		$this->assertEquals('sample content', $this->instance->file_get_contents($filePath));
	}

	private function createLimitedStorage(string $storageId, int $totalSizeLimit): ObjectStoreStorageOverwrite {
		$storage = new ObjectStoreStorageOverwrite([
			'objectstore' => $this->objectStorage,
			'storageid' => $storageId,
			'totalSizeLimit' => $totalSizeLimit,
		]);
		$this->limitedStorages[] = $storage;
		return $storage;
	}

	private function setRootSize(ObjectStoreStorageOverwrite $storage, int $size): void {
		$storage->getCache()->put('', ['size' => $size, 'mtime' => time(), 'mimetype' => 'httpd/unix-directory']);
	}

	private function getHashedStorages(): array {
		return Server::get(IAppConfig::class)->getValueArray('core', ConfigLexicon::OBJECTSTORE_HASHED_STORAGES, lazy: true);
	}

	public function testFreeSpaceWithoutLimit(): void {
		$storage = new ObjectStoreStorageOverwrite([
			'objectstore' => $this->objectStorage,
			'storageid' => str_repeat('a', 60),
		]);

		$this->assertEquals(FileInfo::SPACE_UNLIMITED, $storage->free_space(''));
		$this->assertSame([], $this->getHashedStorages());
	}

	public function testFreeSpaceCountsStorageWithHashedId(): void {
		$storage = $this->createLimitedStorage(str_repeat('a', 60), 10 ** 12);
		$freeSpace = $storage->free_space('');

		$this->setRootSize($storage, 1000);

		$this->assertEquals($freeSpace - 1000, $storage->free_space(''));
	}

	public function testHashedStorageIdIsRegisteredOnce(): void {
		$storage = $this->createLimitedStorage(str_repeat('a', 60), 10 ** 12);
		$this->createLimitedStorage(str_repeat('a', 60), 10 ** 12);

		$this->assertSame([md5($storage->getId())], $this->getHashedStorages());
	}

	public function testFreeSpaceIgnoresHashedIdOfDeletedStorage(): void {
		$deletedStorageId = md5('object::store:deleted');
		Server::get(IAppConfig::class)->setValueArray('core', ConfigLexicon::OBJECTSTORE_HASHED_STORAGES, [$deletedStorageId], lazy: true);
		$storage = $this->createLimitedStorage(str_repeat('a', 60), 10 ** 12);
		$freeSpace = $storage->free_space('');

		$this->setRootSize($storage, 1000);

		$this->assertEquals($freeSpace - 1000, $storage->free_space(''));
		$this->assertSame([$deletedStorageId, md5($storage->getId())], $this->getHashedStorages());
	}

	public function testFreeSpaceCountsStorageWithShortId(): void {
		$storage = $this->createLimitedStorage('short', 10 ** 12);
		$freeSpace = $storage->free_space('');

		$this->setRootSize($storage, 1000);

		$this->assertEquals($freeSpace - 1000, $storage->free_space(''));
		$this->assertSame([], $this->getHashedStorages());
	}

	public function testFreeSpaceIsZeroWhenLimitExceeded(): void {
		$storage = $this->createLimitedStorage('short', 1);

		$this->setRootSize($storage, 1000);

		$this->assertEquals(0, $storage->free_space(''));
	}
}
