<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use OC\Files\ObjectStore\S3;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\Server;

class MultiPartUploadS3 extends S3 {
	#[\Override]
	public function writeObject($urn, $stream, ?string $mimetype = null) {
		$this->getConnection()->upload($this->bucket, $urn, $stream, 'private', [
			'mup_threshold' => 1,
		]);
	}
}

#[\PHPUnit\Framework\Attributes\Group('PRIMARY-s3')]
class S3Test extends ObjectStoreTestCase {
	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$s3 = $this->getInstance();
		$s3->deleteObject('multiparttest');
	}

	#[\Override]
	protected function getInstance() {
		$config = Server::get(IConfig::class)->getSystemValue('objectstore');
		if (!is_array($config) || $config['class'] !== S3::class) {
			$this->markTestSkipped('objectstore not configured for s3');
		}

		return new S3($config['arguments']);
	}

	public function testReadNonExistingThrowsNotFound(): void {
		$s3 = $this->getInstance();

		set_error_handler(fn (int $errno, string $errstr): bool => str_starts_with($errstr, 'fopen('));
		try {
			$this->expectException(NotFoundException::class);
			$s3->readObject('non-existing');
		} finally {
			restore_error_handler();
		}
	}

	public function testUploadNonSeekable(): void {
		$this->cleanupAfter('multiparttest');

		$s3 = $this->getInstance();

		$s3->writeObject('multiparttest', NonSeekableStream::wrap(fopen(__FILE__, 'r')));

		$result = $s3->readObject('multiparttest');

		$this->assertEquals(file_get_contents(__FILE__), stream_get_contents($result));
	}

	public function testSeek(): void {
		$this->cleanupAfter('seek');

		$data = file_get_contents(__FILE__);

		$instance = $this->getInstance();
		$instance->writeObject('seek', $this->stringToStream($data));

		$read = $instance->readObject('seek');
		$this->assertEquals(substr($data, 0, 100), fread($read, 100));

		fseek($read, 10);
		$this->assertEquals(substr($data, 10, 100), fread($read, 100));

		fseek($read, 100, SEEK_CUR);
		$this->assertEquals(substr($data, 210, 100), fread($read, 100));
	}

	public function testReadAfterSeekFailsWhenObjectIsGone(): void {
		$this->cleanupAfter('seek');

		$data = file_get_contents(__FILE__);

		$instance = $this->getInstance();
		$instance->writeObject('seek', $this->stringToStream($data));

		$read = $instance->readObject('seek');
		$this->assertSame(substr($data, 0, 100), fread($read, 100));

		$instance->deleteObject('seek');
		fseek($read, 10);

		$warnings = [];
		set_error_handler(
			function (int $errno, string $errstr) use (&$warnings): void {
				if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
					return;
				}
				$warnings[] = $errstr;
			},
		);
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Failed to reopen the stream at offset 10');
		try {
			fread($read, 100);
		} finally {
			restore_error_handler();
			$this->assertOnlyExpectedWarnings($warnings);
		}
	}

	public function assertNoUpload($objectUrn) {
		/** @var S3 */
		$s3 = $this->getInstance();
		$s3client = $s3->getConnection();
		$uploads = $s3client->listMultipartUploads([
			'Bucket' => $s3->getBucket(),
			'Prefix' => $objectUrn,
		]);
		$this->assertArrayNotHasKey('Uploads', $uploads, 'Assert is not uploaded');
	}

	public function testEmptyUpload(): void {
		$s3 = $this->getInstance();

		$emptyStream = fopen('php://memory', 'r');
		fwrite($emptyStream, '');

		$warnings = [];
		set_error_handler(
			function (int $errno, string $errstr) use (&$warnings): void {
				if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
					return;
				}
				$warnings[] = $errstr;
			},
		);

		$s3->writeObject('emptystream', $emptyStream);

		$this->assertNoUpload('emptystream');
		$this->assertTrue($s3->objectExists('emptystream'), 'Object exists on S3');

		$thrown = false;
		try {
			self::assertFalse($s3->readObject('emptystream'), 'Reading empty stream object should return false');
		} catch (\Exception $e) {
			// An exception is expected here since 0 byte files are wrapped
			// to be read from an empty memory stream in the ObjectStoreStorage
			$thrown = true;
		}
		self::assertTrue($thrown, 'readObject with range requests are not expected to work on empty objects');

		$s3->deleteObject('emptystream');
		$this->assertOnlyExpectedWarnings($warnings);
		restore_error_handler();
	}

	/** File size to upload in bytes */
	public static function dataFileSizes(): array {
		return [
			[1000000], [2000000], [5242879], [5242880], [5242881], [10000000]
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataFileSizes')]
	public function testFileSizes($size): void {
		$this->cleanupAfter('testfilesizes');
		$s3 = $this->getInstance();

		$sourceStream = fopen('php://memory', 'wb+');
		$writeChunkSize = 1024;
		$chunk = str_repeat('A', $writeChunkSize);
		$remainingSize = $size;

		while ($remainingSize > 0) {
			$bytesToWrite = min($writeChunkSize, $remainingSize);
			fwrite($sourceStream, ($bytesToWrite === $writeChunkSize) ? $chunk : str_repeat('A', $bytesToWrite));
			$remainingSize -= $bytesToWrite;
		}

		rewind($sourceStream);
		$s3->writeObject('testfilesizes', $sourceStream);

		$this->assertNoUpload('testfilesizes');
		self::assertTrue($s3->objectExists('testfilesizes'), 'Object exists on S3');

		$result = $s3->readObject('testfilesizes');

		// compare first 100 bytes
		self::assertSame(str_repeat('A', 100), fread($result, 100), 'Compare first 100 bytes');

		// compare last 100 bytes
		self::assertSame(0, fseek($result, $size - 100), 'Seek to last 100 bytes succeeds');
		self::assertSame(str_repeat('A', 100), fread($result, 100), 'Compare last 100 bytes');

		// end of file reached
		self::assertSame(0, fseek($result, $size), 'Seek to EOF succeeds');
		self::assertSame($size, ftell($result), 'Pointer is at the end of file');
		self::assertSame('', fread($result, 1), 'Reading at end of file returns no bytes');
		self::assertTrue(feof($result), 'End of file reached after read attempt');

		$this->assertNoUpload('testfilesizes');
	}
}
