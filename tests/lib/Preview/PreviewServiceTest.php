<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH
 * SPDX-FileContributor: Carl Schwan
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Preview;

use OC\Preview\Db\Preview;
use OC\Preview\Db\PreviewMapper;
use OC\Preview\PreviewService;
use OC\Preview\Storage\StorageFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

#[CoversClass(PreviewService::class)]
#[\PHPUnit\Framework\Attributes\Group('DB')]
class PreviewServiceTest extends TestCase {
	private PreviewService $previewService;
	private PreviewMapper $previewMapper;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->previewService = Server::get(PreviewService::class);
		$this->previewMapper = Server::get(PreviewMapper::class);
		$this->previewService->deleteAll();
	}

	#[\Override]
	public function tearDown(): void {
		$this->previewService->deleteAll();
		parent::tearDown();
	}

	public function testGetAvailableFileIds(): void {
		foreach (range(1, 20) as $i) {
			$preview = new Preview();
			$preview->generateId();
			$preview->setFileId($i % 10);
			$preview->setStorageId(1);
			$preview->setWidth($i);
			$preview->setHeight($i);
			$preview->setMax(true);
			$preview->setSourceMimeType('image/jpeg');
			$preview->setCropped(true);
			$preview->setEncrypted(false);
			$preview->setMimetype('image/jpeg');
			$preview->setEtag('abc');
			$preview->setMtime((new \DateTime())->getTimestamp());
			$preview->setSize(0);
			$this->previewMapper->insert($preview);
		}

		$files = iterator_to_array($this->previewService->getAvailableFileIds());
		$this->assertCount(1, $files);
		$this->assertCount(10, $files[0]['fileIds']);
	}

	public function testGetAvailableFileIdsAcrossPages(): void {
		$expected = [];
		for ($i = 0; $i < 1001; $i++) {
			$fileId = 100000 + $i;
			$storageId = 1 + ($i % 2);
			$expected[$fileId] = $storageId;
			$this->insertPreview($fileId, $storageId, 100);
		}

		// A second preview for the same file must not produce another file ID.
		$this->insertPreview(100000, 1, 200);

		$actual = [];
		foreach ($this->previewService->getAvailableFileIds() as $group) {
			foreach ($group['fileIds'] as $fileId) {
				$this->assertArrayNotHasKey($fileId, $actual, "Duplicate file ID: $fileId");
				$actual[$fileId] = $group['storageId'];
			}
		}

		ksort($actual);
		$this->assertSame($expected, $actual);
	}

	private function insertPreview(int $fileId, int $storageId, int $size): void {
		$preview = new Preview();
		$preview->generateId();
		$preview->setFileId($fileId);
		$preview->setStorageId($storageId);
		$preview->setWidth($size);
		$preview->setHeight($size);
		$preview->setMax(true);
		$preview->setSourceMimeType('image/jpeg');
		$preview->setCropped(true);
		$preview->setEncrypted(false);
		$preview->setMimetype('image/jpeg');
		$preview->setEtag('abc');
		$preview->setMtime(time());
		$preview->setSize(0);
		$this->previewMapper->insert($preview);
	}

	public function testDeleteExpiredPreviewsAcrossChunks(): void {
		$now = time();
		$expiredIds = [];
		$recentIds = [];

		for ($i = 0; $i < 1001; $i++) {
			$expiredIds[] = $this->insertExpiryPreview(100000 + $i, $now - 10 * 86400);
			if ($i === 0 || $i === 1000) {
				$recentIds[] = $this->insertExpiryPreview(200000 + $i, $now);
			}
		}

		$deletedIds = [];
		$storage = $this->createMock(StorageFactory::class);
		$storage->expects($this->exactly(1001))
			->method('deletePreview')
			->willReturnCallback(function (Preview $preview) use (&$deletedIds): void {
				$deletedIds[] = $preview->getId();
			});

		$service = new PreviewService(
			$storage,
			$this->previewMapper,
			Server::get(IDBConnection::class),
		);
		$service->deleteExpiredPreviews(7);

		$this->assertEqualsCanonicalizing($expiredIds, $deletedIds);
		$remainingIds = [];
		foreach ($this->previewMapper->getPreviews('0') as $preview) {
			$remainingIds[] = $preview->getId();
		}
		$this->assertEqualsCanonicalizing($recentIds, $remainingIds);
	}

	public function testDeletePreviewPreservesRecordWhenStorageDeletionFails(): void {
		$preview = new Preview();
		$exception = new \OCP\Files\NotPermittedException('Storage deletion failed');

		$storage = $this->createMock(\OC\Preview\Storage\StorageFactory::class);
		$storage->expects($this->once())
			->method('deletePreview')
			->with($this->identicalTo($preview))
			->willThrowException($exception);

		$mapper = $this->createMock(PreviewMapper::class);
		$mapper->expects($this->never())->method('delete');

		$service = new PreviewService(
			$storage,
			$mapper,
			$this->createMock(\OCP\IDBConnection::class),
		);

		$this->expectExceptionObject($exception);
		$service->deletePreview($preview);
	}

	public function testExpiredCleanupPropagatesDatabaseFailure(): void {
		$preview = new Preview();
		$exception = new \OCP\DB\Exception('Database deletion failed');

		$storage = $this->createMock(\OC\Preview\Storage\StorageFactory::class);
		$storage->expects($this->once())
			->method('deletePreview')
			->with($this->identicalTo($preview));

		$mapper = $this->createMock(PreviewMapper::class);
		$mapper->expects($this->once())
			->method('getPreviews')
			->with('0', PreviewMapper::MAX_CHUNK_SIZE, 7)
			->willReturn((static function () use ($preview): \Generator {
				yield $preview;
			})());
		$mapper->expects($this->once())
			->method('delete')
			->with($this->identicalTo($preview))
			->willThrowException($exception);

		$connection = $this->createMock(\OCP\IDBConnection::class);
		$connection->expects($this->once())->method('beginTransaction');
		$connection->expects($this->once())->method('commit');

		$service = new PreviewService($storage, $mapper, $connection);

		$this->expectExceptionObject($exception);
		$service->deleteExpiredPreviews(7);
	}

	private function insertExpiryPreview(int $fileId, int $mtime): string {
		$preview = new Preview();
		$preview->generateId();
		$preview->setFileId($fileId);
		$preview->setStorageId(1);
		$preview->setWidth(100);
		$preview->setHeight(100);
		$preview->setMax(true);
		$preview->setSourceMimeType('image/jpeg');
		$preview->setCropped(true);
		$preview->setEncrypted(false);
		$preview->setMimetype('image/jpeg');
		$preview->setEtag('abc');
		$preview->setMtime($mtime);
		$preview->setSize(0);
		$this->previewMapper->insert($preview);
		return $preview->getId();
	}
}
