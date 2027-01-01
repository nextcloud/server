<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Cache;

use OC;
use OC\DB\Exceptions\DbalException;
use OC\Files\Cache\Cache;
use OC\Files\Cache\CacheEntry;
use OC\Files\Cache\Scanner;
use OC\Files\Storage\Storage;
use OC\Files\Storage\Temporary;
use OCP\Files\Cache\IScanner;
use OCP\Files\ForbiddenException;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Class ScannerTest
 *
 *
 * @package Test\Files\Cache
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class ScannerTest extends TestCase {
	private Storage $storage;
	private Scanner $scanner;
	private Cache $cache;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->storage = new Temporary([]);
		$this->scanner = new Scanner($this->storage);
		$this->cache = new Cache($this->storage);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->cache->clear();

		parent::tearDown();
	}

	public function testFile(): void {
		$data = "dummy file data\n";
		$this->storage->file_put_contents('foo.txt', $data);
		$this->scanner->scanFile('foo.txt');

		$this->assertEquals($this->cache->inCache('foo.txt'), true);
		$cachedData = $this->cache->get('foo.txt');
		$this->assertEquals($cachedData['size'], strlen($data));
		$this->assertEquals($cachedData['mimetype'], 'text/plain');
		$this->assertNotEquals($cachedData['parent'], -1); //parent folders should be scanned automatically

		$data = file_get_contents(OC::$SERVERROOT . '/core/img/logo/logo.png');
		$this->storage->file_put_contents('foo.png', $data);
		$this->scanner->scanFile('foo.png');

		$this->assertEquals($this->cache->inCache('foo.png'), true);
		$cachedData = $this->cache->get('foo.png');
		$this->assertEquals($cachedData['size'], strlen($data));
		$this->assertEquals($cachedData['mimetype'], 'image/png');
	}

	public function testFile4Byte(): void {
		$data = "dummy file data\n";
		$this->storage->file_put_contents('foo🙈.txt', $data);

		if (Server::get(IDBConnection::class)->supports4ByteText()) {
			$this->assertNotNull($this->scanner->scanFile('foo🙈.txt'));
			$this->assertTrue($this->cache->inCache('foo🙈.txt'), true);

			$cachedData = $this->cache->get('foo🙈.txt');
			$this->assertEquals(strlen($data), $cachedData['size']);
			$this->assertEquals('text/plain', $cachedData['mimetype']);
			$this->assertNotEquals(-1, $cachedData['parent']); //parent folders should be scanned automatically
		} else {
			$this->assertNull($this->scanner->scanFile('foo🙈.txt'));
			$this->assertFalse($this->cache->inCache('foo🙈.txt'), true);
		}
	}

	public function testFileInvalidChars(): void {
		$data = "dummy file data\n";
		$this->storage->file_put_contents("foo\nbar.txt", $data);

		$this->assertNull($this->scanner->scanFile("foo\nbar.txt"));
		$this->assertFalse($this->cache->inCache("foo\nbar.txt"), true);
	}

	private function fillTestFolders() {
		$textData = "dummy file data\n";
		$imgData = file_get_contents(OC::$SERVERROOT . '/core/img/logo/logo.png');
		$this->storage->mkdir('folder');
		$this->storage->file_put_contents('foo.txt', $textData);
		$this->storage->file_put_contents('foo.png', $imgData);
		$this->storage->file_put_contents('folder/bar.txt', $textData);
	}

	public function testFolder(): void {
		$this->fillTestFolders();

		$this->scanner->scan('');
		$this->assertEquals($this->cache->inCache(''), true);
		$this->assertEquals($this->cache->inCache('foo.txt'), true);
		$this->assertEquals($this->cache->inCache('foo.png'), true);
		$this->assertEquals($this->cache->inCache('folder'), true);
		$this->assertEquals($this->cache->inCache('folder/bar.txt'), true);

		$cachedDataText = $this->cache->get('foo.txt');
		$cachedDataText2 = $this->cache->get('foo.txt');
		$cachedDataImage = $this->cache->get('foo.png');
		$cachedDataFolder = $this->cache->get('');
		$cachedDataFolder2 = $this->cache->get('folder');

		$this->assertEquals($cachedDataImage['parent'], $cachedDataText['parent']);
		$this->assertEquals($cachedDataFolder['fileid'], $cachedDataImage['parent']);
		$this->assertEquals($cachedDataFolder['size'], $cachedDataImage['size'] + $cachedDataText['size'] + $cachedDataText2['size']);
		$this->assertEquals($cachedDataFolder2['size'], $cachedDataText2['size']);
	}

	public function testShallow(): void {
		$this->fillTestFolders();

		$this->scanner->scan('', IScanner::SCAN_SHALLOW);
		$this->assertEquals($this->cache->inCache(''), true);
		$this->assertEquals($this->cache->inCache('foo.txt'), true);
		$this->assertEquals($this->cache->inCache('foo.png'), true);
		$this->assertEquals($this->cache->inCache('folder'), true);
		$this->assertEquals($this->cache->inCache('folder/bar.txt'), false);

		$cachedDataFolder = $this->cache->get('');
		$cachedDataFolder2 = $this->cache->get('folder');

		$this->assertEquals(-1, $cachedDataFolder['size']);
		$this->assertEquals(-1, $cachedDataFolder2['size']);

		$this->scanner->scan('folder', IScanner::SCAN_SHALLOW);

		$cachedDataFolder2 = $this->cache->get('folder');

		$this->assertNotEquals($cachedDataFolder2['size'], -1);

		$this->cache->correctFolderSize('folder');

		$cachedDataFolder = $this->cache->get('');
		$this->assertNotEquals($cachedDataFolder['size'], -1);
	}

	public function testBackgroundScan(): void {
		$this->fillTestFolders();
		$this->storage->mkdir('folder2');
		$this->storage->file_put_contents('folder2/bar.txt', 'foobar');

		$this->scanner->scan('', IScanner::SCAN_SHALLOW);
		$this->assertFalse($this->cache->inCache('folder/bar.txt'));
		$this->assertFalse($this->cache->inCache('folder2/bar.txt'));
		$cachedData = $this->cache->get('');
		$this->assertEquals(-1, $cachedData['size']);

		$this->scanner->backgroundScan();

		$this->assertTrue($this->cache->inCache('folder/bar.txt'));
		$this->assertTrue($this->cache->inCache('folder2/bar.txt'));

		$cachedData = $this->cache->get('');
		$this->assertnotEquals(-1, $cachedData['size']);

		$this->assertFalse($this->cache->getIncomplete());
	}

	public function testBackgroundScanOnlyRecurseIncomplete(): void {
		$this->fillTestFolders();
		$this->storage->mkdir('folder2');
		$this->storage->file_put_contents('folder2/bar.txt', 'foobar');

		$this->scanner->scan('', IScanner::SCAN_SHALLOW);
		$this->assertFalse($this->cache->inCache('folder/bar.txt'));
		$this->assertFalse($this->cache->inCache('folder2/bar.txt'));
		// Mark folder2 complete so the incomplete-only scan skips its contents.
		$this->cache->put('folder2', ['size' => 1]);

		$cachedData = $this->cache->get('');
		$this->assertEquals(-1, $cachedData['size']);

		$this->scanner->scan('', IScanner::SCAN_RECURSIVE_INCOMPLETE, IScanner::REUSE_ETAG | IScanner::REUSE_SIZE);

		$this->assertTrue($this->cache->inCache('folder/bar.txt'));
		$this->assertFalse($this->cache->inCache('folder2/bar.txt'));

		$cachedData = $this->cache->get('');
		$this->assertNotEquals(-1, $cachedData['size']);

		$this->assertFalse($this->cache->getIncomplete());
	}

	public function testBackgroundScanNestedIncompleteFolders(): void {
		$this->storage->mkdir('folder');
		$this->scanner->backgroundScan();

		$this->storage->mkdir('folder/subfolder1');
		$this->storage->mkdir('folder/subfolder2');

		$this->storage->mkdir('folder/subfolder1/subfolder3');
		$this->cache->put('folder', ['size' => -1]);
		$this->cache->put('folder/subfolder1', ['size' => -1]);

		// Cache the newly created directory tree before adding files to it.
		$this->scanner->backgroundScan();

		$this->assertTrue($this->cache->inCache('folder/subfolder1/subfolder3'));

		$this->storage->file_put_contents('folder/subfolder1/bar1.txt', 'foobar');
		$this->storage->file_put_contents('folder/subfolder1/subfolder3/bar3.txt', 'foobar');
		$this->storage->file_put_contents('folder/subfolder2/bar2.txt', 'foobar');

		// Mark the new files' parent folders incomplete to simulate notifications.
		$this->cache->put('folder/subfolder1', ['size' => -1]);
		$this->cache->put('folder/subfolder2', ['size' => -1]);
		$this->cache->put('folder/subfolder1/subfolder3', ['size' => -1]);

		$this->scanner->backgroundScan();

		$this->assertTrue($this->cache->inCache('folder/subfolder1/bar1.txt'));
		$this->assertTrue($this->cache->inCache('folder/subfolder2/bar2.txt'));
		$this->assertTrue($this->cache->inCache('folder/subfolder1/subfolder3/bar3.txt'));

		$this->assertEquals(18, $this->cache->get('folder')['size']);
		$this->assertEquals(12, $this->cache->get('folder/subfolder1')['size']);
		$this->assertEquals(6, $this->cache->get('folder/subfolder1/subfolder3')['size']);
		$this->assertEquals(6, $this->cache->get('folder/subfolder2')['size']);
	}

	public function testReuseExisting(): void {
		$this->fillTestFolders();

		$this->scanner->scan('');
		$oldData = $this->cache->get('');
		$this->storage->unlink('folder/bar.txt');
		$this->cache->put('folder', ['mtime' => $this->storage->filemtime('folder'), 'storage_mtime' => $this->storage->filemtime('folder')]);
		$this->scanner->scan('', IScanner::SCAN_SHALLOW, IScanner::REUSE_SIZE);
		$newData = $this->cache->get('');
		$this->assertIsString($oldData['etag']);
		$this->assertIsString($newData['etag']);
		$this->assertNotSame($oldData['etag'], $newData['etag']);
		$this->assertEquals($oldData['size'], $newData['size']);

		$oldData = $newData;
		$this->scanner->scan('', IScanner::SCAN_SHALLOW, IScanner::REUSE_ETAG);
		$newData = $this->cache->get('');
		$this->assertSame($oldData['etag'], $newData['etag']);
		$this->assertEquals(-1, $newData['size']);

		$this->scanner->scan('', IScanner::SCAN_RECURSIVE);
		$oldData = $this->cache->get('');
		$this->assertNotEquals(-1, $oldData['size']);
		$this->scanner->scanFile('', IScanner::REUSE_ETAG + IScanner::REUSE_SIZE);
		$newData = $this->cache->get('');
		$this->assertSame($oldData['etag'], $newData['etag']);
		$this->assertEquals($oldData['size'], $newData['size']);

		$this->scanner->scan('', IScanner::SCAN_RECURSIVE, IScanner::REUSE_ETAG + IScanner::REUSE_SIZE);
		$newData = $this->cache->get('');
		$this->assertSame($oldData['etag'], $newData['etag']);
		$this->assertEquals($oldData['size'], $newData['size']);

		$this->scanner->scan('', IScanner::SCAN_SHALLOW, IScanner::REUSE_ETAG + IScanner::REUSE_SIZE);
		$newData = $this->cache->get('');
		$this->assertSame($oldData['etag'], $newData['etag']);
		$this->assertEquals($oldData['size'], $newData['size']);
	}

	public function testRemovedFile(): void {
		$this->fillTestFolders();

		$this->scanner->scan('');
		$this->assertTrue($this->cache->inCache('foo.txt'));
		$this->storage->unlink('foo.txt');
		$this->scanner->scan('', IScanner::SCAN_SHALLOW);
		$this->assertFalse($this->cache->inCache('foo.txt'));
	}

	public function testRemovedFolder(): void {
		$this->fillTestFolders();

		$this->scanner->scan('');
		$this->assertTrue($this->cache->inCache('folder/bar.txt'));
		$this->storage->rmdir('/folder');
		$this->scanner->scan('', IScanner::SCAN_SHALLOW);
		$this->assertFalse($this->cache->inCache('folder'));
		$this->assertFalse($this->cache->inCache('folder/bar.txt'));
	}

	public function testScanRemovedFile(): void {
		$this->fillTestFolders();

		$this->scanner->scan('');
		$this->assertTrue($this->cache->inCache('folder/bar.txt'));
		$this->storage->unlink('folder/bar.txt');
		$this->scanner->scanFile('folder/bar.txt');
		$this->assertFalse($this->cache->inCache('folder/bar.txt'));
	}

	public function testETagRecreation(): void {
		$this->fillTestFolders();

		$this->scanner->scan('folder/bar.txt');

		// Simulate a cached file with an empty ETag.
		$this->scanner->scan('', IScanner::SCAN_SHALLOW, IScanner::REUSE_ETAG);
		/** @var CacheEntry $data0 */
		$data0 = $this->cache->get('folder/bar.txt');
		$this->assertIsString($data0['etag']);
		$data1 = $this->cache->get('folder');
		$this->assertIsString($data1['etag']);
		$data2 = $this->cache->get('');
		$this->assertIsString($data2['etag']);
		$data0['etag'] = '';
		$this->cache->put('folder/bar.txt', $data0->getData());

		// Rescanning must replace the empty cached ETag.
		$this->scanner->scan('folder/bar.txt', IScanner::SCAN_SHALLOW, IScanner::REUSE_ETAG);

		// The recreated ETag must be non-empty.
		$newData0 = $this->cache->get('folder/bar.txt');
		$this->assertIsString($newData0['etag']);
		$this->assertNotEmpty($newData0['etag']);
	}

	public function testRepairParent(): void {
		$this->fillTestFolders();
		$this->scanner->scan('');
		$this->assertTrue($this->cache->inCache('folder/bar.txt'));
		$oldFolderId = $this->cache->getId('folder');

		// delete the folder without removing the children
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('filecache')
			->where($query->expr()->eq('fileid', $query->createNamedParameter($oldFolderId)));
		$query->executeStatement();

		$cachedData = $this->cache->get('folder/bar.txt');
		$this->assertEquals($oldFolderId, $cachedData['parent']);
		$this->assertFalse($this->cache->inCache('folder'));

		$this->scanner->scan('');

		$this->assertTrue($this->cache->inCache('folder'));
		$newFolderId = $this->cache->getId('folder');
		$this->assertNotEquals($oldFolderId, $newFolderId);

		$cachedData = $this->cache->get('folder/bar.txt');
		$this->assertEquals($newFolderId, $cachedData['parent']);
	}

	public function testRepairParentShallow(): void {
		$this->fillTestFolders();
		$this->scanner->scan('');
		$this->assertTrue($this->cache->inCache('folder/bar.txt'));
		$oldFolderId = $this->cache->getId('folder');

		// delete the folder without removing the children
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('filecache')
			->where($query->expr()->eq('fileid', $query->createNamedParameter($oldFolderId)));
		$query->executeStatement();

		$cachedData = $this->cache->get('folder/bar.txt');
		$this->assertEquals($oldFolderId, $cachedData['parent']);
		$this->assertFalse($this->cache->inCache('folder'));

		$this->scanner->scan('folder', IScanner::SCAN_SHALLOW);

		$this->assertTrue($this->cache->inCache('folder'));
		$newFolderId = $this->cache->getId('folder');
		$this->assertNotEquals($oldFolderId, $newFolderId);

		$cachedData = $this->cache->get('folder/bar.txt');
		$this->assertEquals($newFolderId, $cachedData['parent']);
	}

	/**
	 *
	 * @param string $path
	 * @param bool $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestIsPartialFile')]
	public function testIsPartialFile($path, $expected): void {
		$this->assertSame($expected,
			$this->scanner->isPartialFile($path)
		);
	}

	public static function dataTestIsPartialFile(): array {
		return [
			['foo.txt.part', true],
			['/sub/folder/foo.txt.part', true],
			['/sub/folder.part/foo.txt', true],
			['foo.txt.part/', true],
			['/sub/folder.part/', true],
			['foo.txt', false],
			['/sub/folder/foo.txt', false],
			['foo.part.txt', false],
			['part', false],
			['', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataArrayDiffAssocMulti')]
	public function testArrayDiffAssocMulti(array $new, array $cached, array $expected): void {
		$method = new \ReflectionMethod(Scanner::class, 'array_diff_assoc_multi');
		$this->assertSame($expected, $method->invoke($this->scanner, $new, $cached));
	}

	public static function dataArrayDiffAssocMulti(): array {
		return [
			'identical' => [['a' => 1, 'b' => ['c' => 2]], ['a' => 1, 'b' => ['c' => 2]], []],
			'key missing in cache' => [['a' => 1, 'b' => 2], ['a' => 1], ['b' => 2]],
			'extra keys in cache are ignored' => [['a' => 1], ['a' => 1, 'b' => 2], []],
			'scalar changed' => [['a' => 2], ['a' => 1], ['a' => 2]],
			'strict comparison' => [['a' => '1'], ['a' => 1], ['a' => '1']],
			'nested partial change' => [
				['a' => ['x' => 1, 'y' => 2]],
				['a' => ['x' => 1, 'y' => 3]],
				['a' => ['y' => 2]],
			],
			'nested key missing in cache' => [['a' => ['x' => 1]], ['a' => []], ['a' => ['x' => 1]]],
			'array replaces cached scalar' => [['a' => ['x' => 1]], ['a' => 1], ['a' => ['x' => 1]]],
			'scalar replaces cached array' => [['a' => 1], ['a' => ['x' => 1]], ['a' => 1]],
			'null replaces cached array' => [['a' => null], ['a' => []], ['a' => null]],
			'empty array against filled cached array' => [['a' => []], ['a' => ['x' => 1]], []],
		];
	}

	/**
	 * @return array{0: Temporary, 1: \ArrayObject}
	 */
	private function createLockRecordingStorage(?callable $failOn = null): array {
		$events = new \ArrayObject();
		$storage = $this->getMockBuilder(Temporary::class)
			->setConstructorArgs([[]])
			->onlyMethods(['acquireLock', 'releaseLock', 'getMetaData'])
			->getMock();
		$storage->method('acquireLock')->willReturnCallback(
			function (string $path, int $type) use ($events, $failOn): void {
				$events[] = "acquire:$path:$type";
				if ($failOn !== null && $failOn('acquire', $path, $type)) {
					throw new LockedException($path);
				}
			}
		);
		$storage->method('releaseLock')->willReturnCallback(
			function (string $path, int $type) use ($events, $failOn): void {
				$events[] = "release:$path:$type";
				if ($failOn !== null && $failOn('release', $path, $type)) {
					throw new LockedException($path);
				}
			}
		);
		return [$storage, $events];
	}

	public function testScanReleasesLocksInReverseOrder(): void {
		[$storage, $events] = $this->createLockRecordingStorage();
		$storage->method('getMetaData')->willReturn(null);

		$this->assertNull((new Scanner($storage))->scan('missing'));

		$shared = ILockingProvider::LOCK_SHARED;
		$exclusive = ILockingProvider::LOCK_EXCLUSIVE;
		$this->assertSame([
			"acquire:scanner::missing:$exclusive",
			"acquire:missing:$shared",
			"acquire:missing:$shared",
			"release:missing:$shared",
			"release:missing:$shared",
			"release:scanner::missing:$exclusive",
		], $events->getArrayCopy());
	}

	public function testScanWithoutLockDoesNotTouchLocks(): void {
		[$storage, $events] = $this->createLockRecordingStorage();
		$storage->method('getMetaData')->willReturn(null);

		(new Scanner($storage))->scan('missing', IScanner::SCAN_RECURSIVE, -1, false);

		$this->assertSame([], $events->getArrayCopy());
	}

	public function testScanOnlyReleasesTheScannerLockWhenPathLockFails(): void {
		[$storage, $events] = $this->createLockRecordingStorage(
			fn (string $op, string $path, int $type): bool => $op === 'acquire' && $path === 'dir',
		);
		$storage->method('getMetaData')->willReturn(null);

		try {
			(new Scanner($storage))->scan('dir');
			$this->fail('LockedException expected');
		} catch (LockedException) {
		}

		$this->assertSame([
			'acquire:scanner::dir:' . ILockingProvider::LOCK_EXCLUSIVE,
			'acquire:dir:' . ILockingProvider::LOCK_SHARED,
			'release:scanner::dir:' . ILockingProvider::LOCK_EXCLUSIVE,
		], $events->getArrayCopy());
	}

	public function testScanReleasesScannerLockWhenPathLockReleaseFails(): void {
		[$storage, $events] = $this->createLockRecordingStorage(
			fn (string $op, string $path, int $type): bool => $op === 'release' && $path === 'dir',
		);
		$storage->method('getMetaData')->willReturn(null);

		try {
			(new Scanner($storage))->scan('dir');
			$this->fail('LockedException expected');
		} catch (LockedException) {
		}

		$this->assertSame(
			'release:scanner::dir:' . ILockingProvider::LOCK_EXCLUSIVE,
			$events->getArrayCopy()[count($events) - 1],
		);
	}

	public function testScanFileReleasesLockWhenForbidden(): void {
		[$storage, $events] = $this->createLockRecordingStorage();
		$storage->method('getMetaData')->willThrowException(new ForbiddenException('forbidden', false));

		$this->assertNull((new Scanner($storage))->scanFile('foo.txt'));

		$this->assertSame([
			'acquire:foo.txt:' . ILockingProvider::LOCK_SHARED,
			'release:foo.txt:' . ILockingProvider::LOCK_SHARED,
		], $events->getArrayCopy());
	}

	public function testScanFileDoesNotReleaseLockItFailedToAcquire(): void {
		[$storage, $events] = $this->createLockRecordingStorage(
			fn (string $op, string $path, int $type): bool => $op === 'acquire',
		);
		$storage->method('getMetaData')->willReturn(null);

		try {
			(new Scanner($storage))->scanFile('foo.txt');
			$this->fail('LockedException expected');
		} catch (LockedException) {
		}

		$this->assertSame(['acquire:foo.txt:' . ILockingProvider::LOCK_SHARED], $events->getArrayCopy());
	}

	public function testScanFileWithoutLockDoesNotTouchLocks(): void {
		[$storage, $events] = $this->createLockRecordingStorage();
		$storage->method('getMetaData')->willThrowException(new ForbiddenException('forbidden', false));

		$this->assertNull((new Scanner($storage))->scanFile('foo.txt', 0, -1, null, false));

		$this->assertSame([], $events->getArrayCopy());
	}

	/**
	 * Scans the root folder twice: once to fill the cache, then with a scanner
	 * whose scanFile() throws $failure for foo.txt and a connection that records
	 * transaction calls.
	 *
	 * @param list<string> $calls receives the recorded transaction calls
	 */
	private function scanWithFailingChild(?\Throwable $failure, &$calls, bool $useTransactions = true): void {
		$this->storage->file_put_contents('foo.txt', 'foo');
		$this->storage->file_put_contents('bar.txt', 'bar');
		$this->scanner->scan('');

		$calls = [];
		$connection = $this->createMock(IDBConnection::class);
		foreach (['beginTransaction', 'commit', 'rollback'] as $name) {
			$connection->method($name)->willReturnCallback(function () use (&$calls, $name): bool {
				$calls[] = $name;
				return true;
			});
		}

		$scanner = new class($this->storage, $failure) extends Scanner {
			public function __construct(
				Storage $storage,
				private ?\Throwable $failure,
			) {
				parent::__construct($storage);
			}

			#[\Override]
			public function scanFile($file, $reuseExisting = 0, $parentId = -1, $cacheData = null, $lock = true, $data = null) {
				if ($file === 'foo.txt' && $this->failure !== null) {
					throw $this->failure;
				}
				return parent::scanFile($file, $reuseExisting, $parentId, $cacheData, $lock, $data);
			}
		};
		$scanner->setUseTransactions($useTransactions);
		(new \ReflectionProperty(Scanner::class, 'connection'))->setValue($scanner, $connection);

		$scanner->scan('');
	}

	public function testScanChildrenCommitsTransaction(): void {
		$this->scanWithFailingChild(null, $calls);

		$this->assertSame(['beginTransaction', 'commit'], $calls);
	}

	public function testScanChildrenRestartsTransactionAfterChildException(): void {
		$this->scanWithFailingChild($this->createDbalException(), $calls);

		$this->assertSame(['beginTransaction', 'rollback', 'beginTransaction', 'commit'], $calls);
		$this->assertTrue($this->cache->inCache('bar.txt'));
	}

	public function testScanChildrenSkipsEntryAndLogsOnDbException(): void {
		$this->storage->file_put_contents('foo.txt', 'foo');
		$this->storage->file_put_contents('bar.txt', 'bar');

		$exception = DbalException::wrap(new \Doctrine\DBAL\Exception('invalid utf-8'));
		$calls = [];
		$connection = $this->createMock(IDBConnection::class);
		foreach (['beginTransaction', 'commit', 'rollback'] as $name) {
			$connection->method($name)->willReturnCallback(function () use (&$calls, $name): bool {
				$calls[] = $name;
				return true;
			});
		}

		$debugLogs = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('debug')->willReturnCallback(function (string|\Stringable $message, array $context = []) use (&$debugLogs): void {
			$debugLogs[] = [(string)$message, $context];
		});

		$originalLogger = Server::get(LoggerInterface::class);
		\OC::$server->registerService(LoggerInterface::class, static fn () => $logger);
		try {
			$scanner = new class($this->storage, $exception) extends Scanner {
				public function __construct(
					Storage $storage,
					private \Throwable $failure,
				) {
					parent::__construct($storage);
				}

				#[\Override]
				public function scanFile($file, $reuseExisting = 0, $parentId = -1, $cacheData = null, $lock = true, $data = null) {
					if ($file === 'foo.txt') {
						throw $this->failure;
					}
					return parent::scanFile($file, $reuseExisting, $parentId, $cacheData, $lock, $data);
				}
			};
			(new \ReflectionProperty(Scanner::class, 'connection'))->setValue($scanner, $connection);

			$scanner->scan('');
		} finally {
			\OC::$server->registerService(LoggerInterface::class, static fn () => $originalLogger);
		}

		$this->assertSame(['beginTransaction', 'rollback', 'beginTransaction', 'commit'], $calls);
		$this->assertFalse($this->cache->inCache('foo.txt'));
		$this->assertTrue($this->cache->inCache('bar.txt'));
		$this->assertContains(
			['Exception while scanning file "foo.txt"', ['app' => 'core', 'exception' => $exception]],
			$debugLogs,
		);
	}

	public function testScanChildrenRollsBackAndRethrowsLockedException(): void {
		$calls = [];
		try {
			$this->scanWithFailingChild(new LockedException('foo.txt'), $calls);
			$this->fail('LockedException expected');
		} catch (LockedException) {
		}

		$this->assertSame(['beginTransaction', 'rollback'], $calls);
	}

	private function createDbalException(): \Throwable {
		return DbalException::wrap(new \Doctrine\DBAL\Exception('duplicate'));
	}

	public function testScanChildrenRollsBackOnUnexpectedThrowable(): void {
		$calls = [];
		try {
			$this->scanWithFailingChild(new \Error('boom'), $calls);
			$this->fail('Error expected');
		} catch (\Error $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertSame(['beginTransaction', 'rollback'], $calls);
	}

	public function testScanChildrenWithoutTransactionsNeverTouchesThem(): void {
		$this->scanWithFailingChild($this->createDbalException(), $calls, false);

		$this->assertSame([], $calls);
	}

	public function testRemovedChildWithNumericName(): void {
		$this->storage->file_put_contents('1', 'one');
		$this->storage->file_put_contents('2', 'two');
		$this->scanner->scan('');
		$this->assertTrue($this->cache->inCache('1'));
		$this->assertTrue($this->cache->inCache('2'));

		$this->storage->unlink('2');
		$this->scanner->scan('');

		$this->assertTrue($this->cache->inCache('1'));
		$this->assertFalse($this->cache->inCache('2'));
	}

	public function testNoETagUnscannedFolder(): void {
		$this->fillTestFolders();

		$this->scanner->scan('');

		$oldFolderEntry = $this->cache->get('folder');
		// Add a file without changing the folder mtime, then mark the folder unscanned.
		$this->storage->file_put_contents('folder/new.txt', 'foo');
		$this->storage->touch('folder', $oldFolderEntry->getMTime());
		$this->cache->update($oldFolderEntry->getId(), ['size' => -1]);

		$this->scanner->scan('');

		$this->assertTrue($this->cache->inCache('folder/new.txt'));

		$newFolderEntry = $this->cache->get('folder');
		$this->assertNotEquals($newFolderEntry->getEtag(), $oldFolderEntry->getEtag());
	}

	public function testNoETagUnscannedSubFolder(): void {
		$this->fillTestFolders();
		$this->storage->mkdir('folder/sub');

		$this->scanner->scan('');

		$oldFolderEntry1 = $this->cache->get('folder');
		$oldFolderEntry2 = $this->cache->get('folder/sub');
		// Add a file without changing its parent folder's mtime, then mark that folder unscanned.
		$this->storage->file_put_contents('folder/sub/new.txt', 'foo');
		$this->storage->touch('folder/sub', $oldFolderEntry2->getMTime());

		// Notifications mark the new file's direct parent as unscanned, not its ancestors.
		$this->cache->update($oldFolderEntry2->getId(), ['size' => -1]);

		$this->scanner->scan('');

		$this->assertTrue($this->cache->inCache('folder/sub/new.txt'));

		// The changed subfolder ETag must also be reflected in its ancestor.
		$newFolderEntry1 = $this->cache->get('folder');
		$this->assertNotEquals($newFolderEntry1->getEtag(), $oldFolderEntry1->getEtag());
		$newFolderEntry2 = $this->cache->get('folder/sub');
		$this->assertNotEquals($newFolderEntry2->getEtag(), $oldFolderEntry2->getEtag());
	}
}
