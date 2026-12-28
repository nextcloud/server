<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage\Wrapper;

//ensure the constants are loaded
use OC\Files\Cache\CacheEntry;
use OC\Files\Storage\Local;
use OC\Files\Storage\Wrapper\Quota;
use OCP\Files;
use OCP\Files\FileInfo;
use OCP\Files\NotEnoughSpaceException;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * Class QuotaTest
 *
 *
 * @package Test\Files\Storage\Wrapper
 */
class QuotaTest extends \Test\Files\Storage\Storage {
	/**
	 * @var string tmpDir
	 */
	private $tmpDir;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->tmpDir = Server::get(ITempManager::class)->getTemporaryFolder();
		$storage = new Local(['datadir' => $this->tmpDir]);
		$this->instance = new Quota(['storage' => $storage, 'quota' => 10000000]);
	}

	#[\Override]
	protected function tearDown(): void {
		Files::rmdirr($this->tmpDir);
		parent::tearDown();
	}

	/**
	 * @param integer $limit
	 */
	protected function getLimitedStorage($limit) {
		$storage = new Local(['datadir' => $this->tmpDir]);
		$storage->mkdir('files');
		$storage->getScanner()->scan('');
		return new Quota(['storage' => $storage, 'quota' => $limit]);
	}

	#[Group('DB')]
	public function testFilePutContentsNotEnoughSpace(): void {
		$instance = $this->getLimitedStorage(3);
		$this->assertFalse($instance->file_put_contents('files/foo', 'foobar'));
	}

	#[Group('DB')]
	public function testCopyNotEnoughSpace(): void {
		$instance = $this->getLimitedStorage(9);
		$this->assertEquals(6, $instance->file_put_contents('files/foo', 'foobar'));
		$instance->getScanner()->scan('');
		$this->assertFalse($instance->copy('files/foo', 'files/bar'));
	}

	#[Group('DB')]
	public function testFreeSpace(): void {
		$instance = $this->getLimitedStorage(9);
		$this->assertEquals(9, $instance->free_space(''));
	}

	#[Group('DB')]
	public function testFreeSpaceWithUsedSpace(): void {
		$instance = $this->getLimitedStorage(9);
		$instance->getCache()->put(
			'', ['size' => 3]
		);
		$this->assertEquals(6, $instance->free_space(''));
	}

	#[Group('DB')]
	public function testFreeSpaceWithUnknownDiskSpace(): void {
		$storage = $this->getMockBuilder(Local::class)
			->onlyMethods(['free_space'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$storage->expects($this->any())
			->method('free_space')
			->willReturn(-2);
		$storage->getScanner()->scan('');

		$instance = new Quota(['storage' => $storage, 'quota' => 9]);
		$instance->getCache()->put(
			'', ['size' => 3]
		);
		$this->assertEquals(6, $instance->free_space(''));
	}

	#[Group('DB')]
	public function testFreeSpaceWithUsedSpaceAndEncryption(): void {
		$instance = $this->getLimitedStorage(9);
		$instance->getCache()->put(
			'', ['size' => 7]
		);
		$this->assertEquals(2, $instance->free_space(''));
	}

	#[Group('DB')]
	public function testFWriteNotEnoughSpace(): void {
		$instance = $this->getLimitedStorage(9);
		$stream = $instance->fopen('files/foo', 'w+');
		$this->assertEquals(6, fwrite($stream, 'foobar'));
		$this->assertEquals(3, fwrite($stream, 'qwerty'));
		fclose($stream);
		$this->assertEquals('foobarqwe', $instance->file_get_contents('files/foo'));
	}

	#[Group('DB')]
	public function testStreamCopyWithEnoughSpace(): void {
		$instance = $this->getLimitedStorage(16);
		$inputStream = fopen('data://text/plain,foobarqwerty', 'r');
		$outputStream = $instance->fopen('files/foo', 'w+');
		$count = stream_copy_to_stream($inputStream, $outputStream);
		$this->assertEquals(12, $count);
		fclose($inputStream);
		fclose($outputStream);
	}

	#[Group('DB')]
	public function testStreamCopyNotEnoughSpace(): void {
		$instance = $this->getLimitedStorage(9);
		$inputStream = fopen('data://text/plain,foobarqwerty', 'r');
		$outputStream = $instance->fopen('files/foo', 'w+');
		$count = stream_copy_to_stream($inputStream, $outputStream);
		$this->assertFalse($count);
		fclose($inputStream);
		fclose($outputStream);
	}

	#[Group('DB')]
	public function testReturnFalseWhenFopenFailed(): void {
		$failStorage = $this->getMockBuilder(Local::class)
			->onlyMethods(['fopen'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$failStorage->expects($this->any())
			->method('fopen')
			->willReturn(false);

		$instance = new Quota(['storage' => $failStorage, 'quota' => 1000]);

		$this->assertFalse($instance->fopen('failedfopen', 'r'));
	}

	#[Group('DB')]
	public function testReturnRegularStreamOnRead(): void {
		$instance = $this->getLimitedStorage(9);

		// create test file first
		$stream = $instance->fopen('files/foo', 'w+');
		fwrite($stream, 'blablacontent');
		fclose($stream);

		$stream = $instance->fopen('files/foo', 'r');
		$meta = stream_get_meta_data($stream);
		$this->assertEquals('plainfile', $meta['wrapper_type']);
		fclose($stream);

		$stream = $instance->fopen('files/foo', 'rb');
		$meta = stream_get_meta_data($stream);
		$this->assertEquals('plainfile', $meta['wrapper_type']);
		fclose($stream);
	}

	#[Group('DB')]
	public function testFopenReadWhenQuotaExceeded(): void {
		$instance = $this->getLimitedStorage(3);

		// write foobar (6 bytes) past the quota wrapper and scan it,
		// so the cached usage exceeds the 3 bytes quota
		$instance->getWrapperStorage()->file_put_contents('files/foo', 'foobar');
		$instance->getWrapperStorage()->getScanner()->scan('');
		$this->assertEquals(0, $instance->free_space('files'));

		foreach (['r', 'rb'] as $mode) {
			$stream = $instance->fopen('files/foo', $mode);
			$this->assertIsResource($stream);
			$this->assertEquals('foobar', stream_get_contents($stream));
			fclose($stream);
		}

		$this->assertFalse($instance->fopen('files/foo', 'w'));
		$this->assertFalse($instance->fopen('files/foo', 'r+'));
	}

	#[Group('DB')]
	public function testReturnRegularStreamWhenOutsideFiles(): void {
		$instance = $this->getLimitedStorage(9);
		$instance->mkdir('files_other');

		// create test file first
		$stream = $instance->fopen('files_other/foo', 'w+');
		$meta = stream_get_meta_data($stream);
		$this->assertEquals('plainfile', $meta['wrapper_type']);
		fclose($stream);
	}

	#[Group('DB')]
	public function testReturnQuotaStreamOnWrite(): void {
		$instance = $this->getLimitedStorage(9);
		$stream = $instance->fopen('files/foo', 'w+');
		$meta = stream_get_meta_data($stream);
		$expected_type = 'user-space';
		$this->assertEquals($expected_type, $meta['wrapper_type']);
		fclose($stream);
	}

	public function testSpaceRoot(): void {
		$storage = $this->getMockBuilder(Local::class)->disableOriginalConstructor()->getMock();
		$cache = $this->getMockBuilder('\OC\Files\Cache\Cache')->disableOriginalConstructor()->getMock();
		$storage->expects($this->once())
			->method('getCache')
			->willReturn($cache);
		$storage->expects($this->once())
			->method('free_space')
			->willReturn(2048);
		$cache->expects($this->once())
			->method('get')
			->with('files')
			->willReturn(new CacheEntry(['size' => 50]));

		$instance = new Quota(['storage' => $storage, 'quota' => 1024, 'root' => 'files']);

		$this->assertEquals(1024 - 50, $instance->free_space(''));
	}

	public function testInstanceOfStorageWrapper(): void {
		$this->assertTrue($this->instance->instanceOfStorage('\OC\Files\Storage\Local'));
		$this->assertTrue($this->instance->instanceOfStorage('\OC\Files\Storage\Wrapper\Wrapper'));
		$this->assertTrue($this->instance->instanceOfStorage('\OC\Files\Storage\Wrapper\Quota'));
	}

	#[Group('DB')]
	public function testNoMkdirQuotaZero(): void {
		$instance = $this->getLimitedStorage(0.0);
		$this->assertFalse($instance->mkdir('files'));
		$this->assertFalse($instance->mkdir('files/foobar'));
	}

	#[Group('DB')]
	public function testMkdirQuotaZeroTrashbin(): void {
		$instance = $this->getLimitedStorage(0.0);
		$this->assertTrue($instance->mkdir('files_trashbin'));
		$this->assertTrue($instance->mkdir('files_trashbin/files'));
		$this->assertTrue($instance->mkdir('files_versions'));
		$this->assertTrue($instance->mkdir('cache'));
	}

	#[Group('DB')]
	public function testNoTouchQuotaZero(): void {
		$instance = $this->getLimitedStorage(0.0);
		$this->assertFalse($instance->touch('foobar'));
	}

	#[Group('DB')]
	public function testNoFopenQuotaZero(): void {
		$instance = $this->getLimitedStorage(0.0);
		$fh = $instance->fopen('files/test.txt', 'w');
		$this->assertFalse($fh);
	}

	#[Group('DB')]
	public function testNoWriteStreamQuota(): void {
		$instance = $this->getLimitedStorage(5.0);
		$stream = fopen('php://temp', 'w+');
		fwrite($stream, 'foo');
		rewind($stream);
		$instance->writeStream('files/test.txt', $stream);

		$stream = fopen('php://temp', 'w+');
		fwrite($stream, 'foobar');
		rewind($stream);
		$this->expectException(NotEnoughSpaceException::class);
		$instance->writeStream('files/test.txt', $stream);
	}

	public function testWriteStreamAllowsUploadPathWithUnlimitedFreeSpace(): void {
		$storage = $this->getMockBuilder(Local::class)
			->onlyMethods(['free_space'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$storage->expects($this->any())
			->method('free_space')
			->willReturn(FileInfo::SPACE_UNLIMITED);
		$storage->mkdir('uploads');

		$instance = new Quota(['storage' => $storage, 'quota' => 5.0]);

		$stream = fopen('php://temp', 'w+');
		fwrite($stream, 'foobar');
		rewind($stream);

		$this->assertEquals(6, $instance->writeStream('uploads/chunk', $stream, 6));
		$this->assertEquals('foobar', $instance->file_get_contents('uploads/chunk'));
	}

	#[Group('DB')]
	public function testNoWriteStreamQuotaZero(): void {
		$instance = $this->getLimitedStorage(0.0);
		$stream = fopen('php://temp', 'w+');
		$this->expectException(NotEnoughSpaceException::class);
		$instance->writeStream('files/test.txt', $stream);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('directoryProvider')]
	public function testDirectories($directory): void {
		parent::testDirectories($directory);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('loremFileProvider')]
	public function testGetPutContents($sourceFile): void {
		parent::testGetPutContents($sourceFile);
	}

	#[Group('DB')]
	public function testMimeType(): void {
		parent::testMimeType();
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('copyAndMoveProvider')]
	public function testCopy($source, $target): void {
		parent::testCopy($source, $target);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('copyAndMoveProvider')]
	public function testMove($source, $target): void {
		parent::testMove($source, $target);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('copyAndMoveProvider')]
	public function testCopyOverwrite($source, $target): void {
		parent::testCopyOverwrite($source, $target);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('copyAndMoveProvider')]
	public function testMoveOverwrite($source, $target): void {
		parent::testMoveOverwrite($source, $target);
	}

	#[Group('DB')]
	public function testLocal(): void {
		parent::testLocal();
	}

	#[Group('DB')]
	public function testStat(): void {
		parent::testStat();
	}

	#[Group('DB')]
	public function testUnlink(): void {
		parent::testUnlink();
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('fileNameProvider')]
	public function testFOpen($fileName): void {
		parent::testFOpen($fileName);
	}

	#[Group('DB')]
	public function testTouchCreateFile(): void {
		parent::testTouchCreateFile();
	}

	#[Group('DB')]
	public function testRecursiveRmdir(): void {
		parent::testRecursiveRmdir();
	}

	#[Group('DB')]
	public function testRmdirEmptyFolder(): void {
		parent::testRmdirEmptyFolder();
	}

	#[Group('DB')]
	public function testRecursiveUnlink(): void {
		parent::testRecursiveUnlink();
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('hashProvider')]
	public function testHash($data, $type): void {
		parent::testHash($data, $type);
	}

	#[Group('DB')]
	public function testHashInFileName(): void {
		parent::testHashInFileName();
	}

	#[Group('DB')]
	public function testCopyOverWriteFile(): void {
		parent::testCopyOverWriteFile();
	}

	#[Group('DB')]
	public function testRenameOverWriteFile(): void {
		parent::testRenameOverWriteFile();
	}

	#[Group('DB')]
	public function testRenameDirectory(): void {
		parent::testRenameDirectory();
	}

	#[Group('DB')]
	public function testRenameOverWriteDirectory(): void {
		parent::testRenameOverWriteDirectory();
	}

	#[Group('DB')]
	public function testRenameOverWriteDirectoryOverFile(): void {
		parent::testRenameOverWriteDirectoryOverFile();
	}

	#[Group('DB')]
	public function testCopyDirectory(): void {
		parent::testCopyDirectory();
	}

	#[Group('DB')]
	public function testCopyOverWriteDirectory(): void {
		parent::testCopyOverWriteDirectory();
	}

	#[Group('DB')]
	public function testCopyOverWriteDirectoryOverFile(): void {
		parent::testCopyOverWriteDirectoryOverFile();
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('copyAndMoveProvider')]
	public function testCopyFromSameStorage($source, $target): void {
		parent::testCopyFromSameStorage($source, $target);
	}

	#[Group('DB')]
	public function testIsCreatable(): void {
		parent::testIsCreatable();
	}

	#[Group('DB')]
	public function testIsReadable(): void {
		parent::testIsReadable();
	}

	#[Group('DB')]
	public function testIsUpdatable(): void {
		parent::testIsUpdatable();
	}

	#[Group('DB')]
	public function testIsDeletable(): void {
		parent::testIsDeletable();
	}

	#[Group('DB')]
	public function testIsShareable(): void {
		parent::testIsShareable();
	}

	#[Group('DB')]
	public function testStatAfterWrite(): void {
		parent::testStatAfterWrite();
	}

	#[Group('DB')]
	public function testPartFile(): void {
		parent::testPartFile();
	}

	#[Group('DB')]
	public function testWriteStream(): void {
		parent::testWriteStream();
	}

	#[Group('DB')]
	public function testFseekSize(): void {
		parent::testFseekSize();
	}
}
