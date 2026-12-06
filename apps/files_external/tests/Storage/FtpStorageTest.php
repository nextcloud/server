<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Tests\Storage;

use OCA\Files_External\Lib\Storage\FTP;
use OCA\Files_External\Lib\Storage\FtpConnection;
use OCP\Files\GenericFileException;
use OCP\Files\StorageNotAvailableException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// A test double owns no native FTP connection to close at shutdown.
abstract class DisconnectedFtpConnection extends FtpConnection {
	public function __destruct() {
	}
}

class FtpStorageTest extends TestCase {
	private function connection(): FtpConnection&MockObject {
		return $this->getMockBuilder(DisconnectedFtpConnection::class)
			->disableOriginalConstructor()
			->onlyMethods(['nlist', 'mlsd', 'mlstModificationTime', 'mdtm', 'chdir', 'rename', 'delete', 'fput'])
			->getMock();
	}

	private function storage(FtpConnection $connection): FTP {
		$storage = new FTP(['host' => 'example.test', 'user' => 'test', 'password' => '', 'root' => 'fixture']);
		(new \ReflectionProperty(FTP::class, 'connection'))->setValue($storage, $connection);
		return $storage;
	}

	private function secureStorage(FtpConnection ...$connections): FTP {
		$storage = $this->getMockBuilder(FTP::class)
			->setConstructorArgs([['host' => 'example.test', 'user' => 'test', 'password' => '', 'root' => 'fixture', 'secure' => true]])
			->onlyMethods(['getConnection'])
			->getMock();
		$storage->expects($this->exactly(count($connections)))->method('getConnection')
			->willReturnOnConsecutiveCalls(...$connections);
		return $storage;
	}

	public function testSecureEmptyDirectoryUsesMetadataWithoutOpeningAnotherDataChannel(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('mlsd')->with('/fixture/empty')->willReturn([]);
		$connection->expects($this->never())->method('nlist');
		$handle = $this->secureStorage($connection)->opendir('empty');
		$this->assertFalse(readdir($handle));
		closedir($handle);
	}

	public function testSecureListingRecoversOnAFreshConnectionAndPreservesNames(): void {
		$broken = $this->connection();
		$broken->expects($this->once())->method('mlsd')->willReturn(false);
		$broken->expects($this->never())->method('nlist');
		$fresh = $this->connection();
		$fresh->expects($this->once())->method('mlsd')->willReturn([
			['type' => 'cdir', 'name' => '.'],
			['type' => 'file', 'name' => '.скрытый #%.txt'],
			['type' => 'dir', 'name' => 'some folder'],
			['type' => 'pdir', 'name' => '..'],
		]);
		$handle = $this->secureStorage($broken, $fresh)->opendir('folder');
		$this->assertSame('.скрытый #%.txt', readdir($handle));
		$this->assertSame('some folder', readdir($handle));
		$this->assertFalse(readdir($handle));
		closedir($handle);
	}

	public function testSecureNamesOnlyServerStillListsFiles(): void {
		$first = $this->connection();
		$first->expects($this->once())->method('mlsd')->willReturn(false);
		$second = $this->connection();
		$second->expects($this->once())->method('mlsd')->willReturn(false);
		$second->expects($this->never())->method('nlist');
		$namesOnly = $this->connection();
		$namesOnly->expects($this->once())->method('nlist')->willReturn(['kept.txt']);
		$handle = $this->secureStorage($first, $second, $namesOnly)->opendir('folder');
		$this->assertSame('kept.txt', readdir($handle));
		$this->assertFalse(readdir($handle));
		closedir($handle);
	}

	public function testSecureMetadataExhaustsOneReconnectAndReportsFailure(): void {
		$broken = $this->connection();
		$broken->expects($this->once())->method('mlsd')->willReturn(false);
		$fresh = $this->connection();
		$fresh->expects($this->once())->method('mlsd')->willReturn(false);
		$fresh->expects($this->never())->method('nlist');
		$this->expectException(StorageNotAvailableException::class);
		iterator_to_array($this->secureStorage($broken, $fresh)->getDirectoryContent('missing'));
	}

	public function testSecureNameListingExhaustsFallbackAndReportsFailure(): void {
		$first = $this->connection();
		$first->expects($this->once())->method('mlsd')->willReturn(false);
		$second = $this->connection();
		$second->expects($this->once())->method('mlsd')->willReturn(false);
		$second->expects($this->never())->method('nlist');
		$namesOnly = $this->connection();
		$namesOnly->expects($this->once())->method('nlist')->willReturn(false);
		$this->expectException(StorageNotAvailableException::class);
		$this->secureStorage($first, $second, $namesOnly)->opendir('missing');
	}

	public function testSuccessfulEmptyListingDoesNotRetry(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('nlist')->willReturn([]);
		$connection->expects($this->never())->method('mlsd');
		$handle = $this->storage($connection)->opendir('empty');
		$this->assertFalse(readdir($handle));
		closedir($handle);
	}

	public function testMetadataFallbackPreservesRealChildren(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('nlist')->willReturn(false);
		$connection->expects($this->once())->method('mlsd')->willReturn([
			['type' => 'cdir', 'name' => '.'],
			['type' => 'dir', 'name' => 'sub'],
			['type' => 'file', 'name' => 'a #%.txt'],
			['type' => 'pdir', 'name' => '..'],
		]);
		$handle = $this->storage($connection)->opendir('parent');
		$this->assertSame('sub', readdir($handle));
		$this->assertSame('a #%.txt', readdir($handle));
		$this->assertFalse(readdir($handle));
		closedir($handle);
	}

	public function testUnlistableDirectoryIsNotEmpty(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('nlist')->willReturn(false);
		$connection->expects($this->once())->method('mlsd')->willReturn(false);
		$this->expectException(StorageNotAvailableException::class);
		$this->storage($connection)->opendir('unavailable');
	}

	public function testFailedMetadataScanDoesNotYieldAnEmptyDirectory(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('mlsd')->willReturn(false);
		$this->expectException(StorageNotAvailableException::class);
		iterator_to_array($this->storage($connection)->getDirectoryContent('unavailable'));
	}

	public function testFolderListingAcceptsMissingModificationTime(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('mlsd')->willReturn([['type' => 'dir', 'name' => 'sub']]);
		$before = time();
		[$child] = iterator_to_array($this->storage($connection)->getDirectoryContent('parent'));
		$this->assertSame('sub', $child['name']);
		$this->assertGreaterThanOrEqual($before, $child['mtime']);
		$this->assertLessThanOrEqual(time(), $child['mtime']);
	}

	public function testCurrentDirectoryAcceptsMissingModificationTime(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('mdtm')->willReturn(-1);
		$connection->method('chdir')->willReturn(true);
		$connection->expects($this->once())->method('mlstModificationTime')->willReturn(null);
		$connection->expects($this->once())->method('mlsd')->willReturn([['type' => 'cdir', 'name' => '.']]);
		$before = time();
		$mtime = $this->storage($connection)->filemtime('parent');
		$this->assertGreaterThanOrEqual($before, $mtime);
		$this->assertLessThanOrEqual(time(), $mtime);
	}

	public function testMlstTimestampAvoidsRescanningTheDirectory(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('mdtm')->willReturn(-1);
		$connection->method('chdir')->willReturn(true);
		$connection->expects($this->once())->method('mlstModificationTime')->with('/fixture/parent')
			->willReturn(1774874096);
		$connection->expects($this->never())->method('mlsd');
		$this->assertSame(1774874096, $this->storage($connection)->filemtime('parent'));
	}

	public function testFailedRenamePreservesBothNames(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('rename')->with('/fixture/source', '/fixture/target')->willReturn(false);
		$connection->expects($this->never())->method('delete');
		$this->assertFalse($this->storage($connection)->rename('source', 'target'));
	}

	public function testRejectedUploadClosesStreamAndReportsFailure(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('fput')->willReturn(false);
		$stream = fopen('php://temp', 'w+b');
		try {
			$this->storage($connection)->writeStream('target', $stream, 0);
			$this->fail('A rejected zero-byte upload must not report success.');
		} catch (GenericFileException) {
			$this->assertFalse(is_resource($stream));
		}
	}

	public function testUploadReturnsBytesActuallyRead(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('fput')->willReturnCallback(static function (string $path, $stream): bool {
			return stream_get_contents($stream) === 'test';
		});
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, 'test');
		rewind($stream);
		$this->assertSame(4, $this->storage($connection)->writeStream('target', $stream));
		$this->assertFalse(is_resource($stream));
	}

	public function testShortUploadIsNotSuccess(): void {
		$connection = $this->connection();
		$connection->expects($this->once())->method('fput')->willReturnCallback(static function (string $path, $stream): bool {
			return fread($stream, 1) === 'a';
		});
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, 'a');
		rewind($stream);
		$this->expectException(GenericFileException::class);
		$this->storage($connection)->writeStream('target', $stream, 2);
	}
}
