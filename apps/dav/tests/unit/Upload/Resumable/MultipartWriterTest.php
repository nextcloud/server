<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload\Resumable;

use OC\Files\Cache\Cache;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Temporary;
use OCA\DAV\Upload\Resumable\MultipartWriter;
use OCA\DAV\Upload\Resumable\ResumableUpload;
use OCA\DAV\Upload\Resumable\ResumableUploadBackend;
use OCP\Files\IMimeTypeDetector;
use OCP\Server;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
final class MultipartWriterTest extends TestCase {
	private const int MIB = 1024 * 1024;

	private FakeMultipartObjectStore $objectStore;

	private ObjectStoreStorage $storage;

	private ResumableUpload $upload;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->objectStore = new FakeMultipartObjectStore(new Temporary([]));
		$this->storage = new ObjectStoreStorage(['objectstore' => $this->objectStore]);
		$this->storage->mkdir('files');

		$this->upload = new ResumableUpload();
		$this->upload->userId = 'user';
		$this->upload->token = 'token';
		$this->upload->targetPath = '/user/files/test.txt';
		$this->upload->partPath = '/user/uploads/resumable-token.part';
		$this->upload->backend = ResumableUploadBackend::Multipart;
	}

	#[Override]
	protected function tearDown(): void {
		$cache = $this->storage->getCache();
		if ($cache instanceof Cache) {
			$cache->clear();
		}

		parent::tearDown();
	}

	private function getWriter(string $internalPath = 'uploads/resumable-token.part'): MultipartWriter {
		return new MultipartWriter($this->upload, $this->storage, $internalPath, $this->storage, 'uploads/resumable-token.tail', Server::get(IMimeTypeDetector::class));
	}

	/**
	 * @return resource
	 */
	private function getStream(string $content) {
		$stream = fopen('php://temp', 'r+');
		$this->assertNotFalse($stream);
		fwrite($stream, $content);
		rewind($stream);
		return $stream;
	}

	/**
	 * @return list<int>
	 */
	private function getPartSizes(): array {
		$multipartId = $this->upload->multipartId;
		$this->assertNotNull($multipartId);
		return array_values(array_map(strlen(...), $this->objectStore->uploads[$multipartId]['parts']));
	}

	private function getTailSize(): int {
		return $this->storage->file_exists('uploads/resumable-token.tail') ? (int)$this->storage->filesize('uploads/resumable-token.tail') : 0;
	}

	public function testWrite(): void {
		$content = random_bytes(3 * self::MIB) . random_bytes(20 * self::MIB) . random_bytes(self::MIB);

		$writer = $this->getWriter();
		$writer->start();
		$this->assertNotNull($this->upload->multipartId);
		$this->assertTrue($this->storage->is_dir('uploads'));
		$this->assertEquals(0, $writer->getOffset());

		// Not enough data for a part, so everything is kept in the tail
		$this->assertEquals(3 * self::MIB, $writer->append($this->getStream(substr($content, 0, 3 * self::MIB)), null));
		$this->assertEquals([], $this->getPartSizes());
		$this->assertEquals(3 * self::MIB, $this->getTailSize());
		$this->assertEquals(3 * self::MIB, $writer->getOffset());

		// The tail and the new data fill one part, the rest is the new tail
		$this->assertEquals(20 * self::MIB, $writer->append($this->getStream(substr($content, 3 * self::MIB, 20 * self::MIB)), null));
		$this->assertEquals([MultipartWriter::DEFAULT_PART_SIZE], $this->getPartSizes());
		$this->assertEquals(23 * self::MIB - MultipartWriter::DEFAULT_PART_SIZE, $this->getTailSize());
		$this->assertEquals(23 * self::MIB, $writer->getOffset());

		$this->assertEquals(self::MIB, $writer->append($this->getStream(substr($content, 23 * self::MIB)), null));
		$this->assertEquals(24 * self::MIB, $writer->getOffset());

		$writer->complete();
		$this->assertEquals([], $this->objectStore->uploads);
		$this->assertFalse($this->storage->file_exists('uploads/resumable-token.tail'));
		$this->assertEquals([$this->storage, 'uploads/resumable-token.part'], $writer->getPartFile());
		$this->assertEquals($content, $this->storage->file_get_contents('uploads/resumable-token.part'));

		$cacheEntry = $this->storage->getCache()->get('uploads/resumable-token.part');
		$this->assertNotFalse($cacheEntry);
		$this->assertEquals(strlen($content), $cacheEntry->getSize());
		$this->assertEquals('text/plain', $cacheEntry->getMimeType());
	}

	public function testPartSizeForKnownLength(): void {
		// Large enough that the minimum part size would exceed the maximum number of parts
		$this->upload->size = 100 * 1024 * self::MIB;
		$partSize = (int)ceil($this->upload->size / (MultipartWriter::MAX_PARTS - 1));
		$this->assertGreaterThan(MultipartWriter::MIN_PART_SIZE, $partSize);

		$writer = $this->getWriter();
		$writer->start();
		$writer->append($this->getStream(str_repeat('a', 2 * $partSize + 1)), null);
		$this->assertEquals([$partSize, $partSize], $this->getPartSizes());
		$this->assertEquals(1, $this->getTailSize());
	}

	public function testPartSizeForSmallKnownLength(): void {
		$this->upload->size = 12 * self::MIB;

		$writer = $this->getWriter();
		$writer->start();
		$writer->append($this->getStream(str_repeat('a', 12 * self::MIB)), null);
		$this->assertEquals([MultipartWriter::MIN_PART_SIZE, MultipartWriter::MIN_PART_SIZE], $this->getPartSizes());
		$this->assertEquals(2 * self::MIB, $this->getTailSize());

		$writer->complete();
		$this->assertEquals(12 * self::MIB, $this->storage->filesize('uploads/resumable-token.part'));
	}

	public function testAppendMaxBytes(): void {
		$writer = $this->getWriter();
		$writer->start();

		$this->assertEquals(3, $writer->append($this->getStream('abcdef'), 3));
		$this->assertEquals(3, $writer->getOffset());
		$this->assertEquals(0, $writer->append($this->getStream('def'), 0));
		$this->assertEquals(3, $writer->getOffset());
	}

	public function testCompleteEmpty(): void {
		$writer = $this->getWriter();
		$writer->start();
		$writer->complete();

		$this->assertEquals([], $this->objectStore->uploads);
		$this->assertEquals('', $this->storage->file_get_contents('uploads/resumable-token.part'));
		$cacheEntry = $this->storage->getCache()->get('uploads/resumable-token.part');
		$this->assertNotFalse($cacheEntry);
		$this->assertEquals(0, $cacheEntry->getSize());
	}

	public function testCompleteSmall(): void {
		$writer = $this->getWriter();
		$writer->start();
		$writer->append($this->getStream('abc'), null);
		$writer->complete();

		$this->assertEquals('abc', $this->storage->file_get_contents('uploads/resumable-token.part'));
	}

	/**
	 * A failed part upload loses the data of the request and the tail, but the offset never counts data that is gone.
	 */
	public function testAppendFailureLosesData(): void {
		$writer = $this->getWriter();
		$writer->start();
		$writer->append($this->getStream(str_repeat('a', 3 * self::MIB)), null);

		$this->objectStore->failAfterParts = 1;
		try {
			$writer->append($this->getStream(str_repeat('b', 2 * MultipartWriter::DEFAULT_PART_SIZE)), null);
			$this->fail('The part upload should fail');
		} catch (\RuntimeException) {
		}

		$this->assertEquals([MultipartWriter::DEFAULT_PART_SIZE], $this->getPartSizes());
		$this->assertEquals(MultipartWriter::DEFAULT_PART_SIZE, $writer->getOffset());

		$this->objectStore->failAfterParts = null;
		$writer->append($this->getStream('c'), null);
		$this->assertEquals(MultipartWriter::DEFAULT_PART_SIZE + 1, $writer->getOffset());
	}

	public function testCancel(): void {
		$writer = $this->getWriter();
		$writer->start();
		$writer->append($this->getStream('abc'), null);

		$writer->cancel();
		$this->assertEquals([], $this->objectStore->uploads);
		$this->assertFalse($this->storage->file_exists('uploads/resumable-token.tail'));
		$this->assertFalse($this->storage->file_exists('uploads/resumable-token.part'));

		// Removing data that is gone already is not an error
		$writer->cancel();
	}

	public function testInPlace(): void {
		$this->storage->file_put_contents('files/test.txt', 'old content');
		$cacheEntry = $this->storage->getCache()->get('files/test.txt');
		$this->assertNotFalse($cacheEntry);
		$this->upload->partPath = $this->upload->targetPath;

		$writer = $this->getWriter('files/test.txt');
		$writer->start();
		$writer->append($this->getStream('new content'), null);
		$this->assertEquals('old content', $this->storage->file_get_contents('files/test.txt'));

		$writer->complete();
		$this->assertEquals('new content', $this->storage->file_get_contents('files/test.txt'));
		$updatedCacheEntry = $this->storage->getCache()->get('files/test.txt');
		$this->assertNotFalse($updatedCacheEntry);
		$this->assertEquals($cacheEntry->getId(), $updatedCacheEntry->getId());
		$this->assertEquals(11, $updatedCacheEntry->getSize());
	}

	public function testCancelInPlaceKeepsTarget(): void {
		$this->storage->file_put_contents('files/test.txt', 'old content');
		$this->upload->partPath = $this->upload->targetPath;

		$writer = $this->getWriter('files/test.txt');
		$writer->start();
		$writer->append($this->getStream('new content'), null);
		$writer->cancel();

		$this->assertEquals([], $this->objectStore->uploads);
		$this->assertEquals('old content', $this->storage->file_get_contents('files/test.txt'));
	}
}
