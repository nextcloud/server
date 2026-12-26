<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\BackgroundJob;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Wrapper\Jail;
use OCA\DAV\BackgroundJob\UploadCleanup;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Cache\ICache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class UploadCleanupTest extends TestCase {
	private const DIRECT_PATH = '/owner/files/dir/f.bin.ocTransferIdupload-id.part';

	private IRootFolder&MockObject $rootFolder;
	private IJobList&MockObject $jobList;
	private ObjectStoreStorage&MockObject $objectStore;
	private UploadCleanup $job;

	protected function setUp(): void {
		parent::setUp();

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_000_000);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->job = new UploadCleanup($time, $this->rootFolder, $this->jobList, $this->createMock(LoggerInterface::class));

		$cache = $this->createMock(ICache::class);
		$cache->method('getPathById')->with(99)->willReturn('files/dir/f.bin.ocTransferIdupload-id.part');
		$this->objectStore = $this->createMock(ObjectStoreStorage::class);
		$this->objectStore->method('getCache')->willReturn($cache);
	}

	public function testExpiredDirectUploadAbortsTheMultipartUploadAndRemovesThePartFile(): void {
		$uploadFolder = $this->mockUploadFolder(1_000_000 - 2 * 86400);
		$uploadFolder->expects($this->once())->method('delete');
		$this->mockDirectTarget(99);

		$this->objectStore->expects($this->once())
			->method('cancelChunkedWrite')
			->with('files/dir/f.bin.ocTransferIdupload-id.part', 'upload-token');
		$this->objectStore->expects($this->once())
			->method('unlink')
			->with('files/dir/f.bin.ocTransferIdupload-id.part');
		$this->jobList->expects($this->once())->method('remove')->with(UploadCleanup::class, $this->argument());

		self::invokePrivate($this->job, 'run', [$this->argument()]);
	}

	public function testExpiredDirectUploadLeavesAFileThatReplacedThePartFileAlone(): void {
		$this->mockUploadFolder(1_000_000 - 2 * 86400)->expects($this->once())->method('delete');
		$this->mockDirectTarget(100);

		$this->objectStore->expects($this->never())->method('cancelChunkedWrite');
		$this->objectStore->expects($this->never())->method('unlink');

		self::invokePrivate($this->job, 'run', [$this->argument()]);
	}

	public function testExpiredDirectUploadIntoAnExistingFileNamedPartKeepsTheFile(): void {
		$this->mockUploadFolder(1_000_000 - 2 * 86400)->expects($this->once())->method('delete');
		$this->mockDirectTarget(99);

		$this->objectStore->expects($this->once())->method('cancelChunkedWrite');
		$this->objectStore->expects($this->never())->method('unlink');

		self::invokePrivate($this->job, 'run', [$this->argument(false)]);
	}

	public function testActiveDirectUploadIsKept(): void {
		$this->mockUploadFolder(1_000_000 - 60)->expects($this->never())->method('delete');

		$this->rootFolder->expects($this->never())->method('get');
		$this->jobList->expects($this->never())->method('remove');

		self::invokePrivate($this->job, 'run', [$this->argument()]);
	}

	public function testFinishedDirectUploadOnlyRemovesTheJob(): void {
		$userRoot = $this->createMock(Folder::class);
		$userRoot->method('get')->with('uploads')->willThrowException(new NotFoundException());
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getParent')->willReturn($userRoot);
		$this->rootFolder->method('getUserFolder')->with('user0')->willReturn($userFolder);

		$this->rootFolder->expects($this->never())->method('get');
		$this->jobList->expects($this->once())->method('remove')->with(UploadCleanup::class, $this->argument());

		self::invokePrivate($this->job, 'run', [$this->argument()]);
	}

	private function argument(bool $createdPartFile = true): array {
		return [
			'uid' => 'user0',
			'folder' => 'upload-id',
			'directPath' => self::DIRECT_PATH,
			'fileId' => 99,
			'uploadId' => 'upload-token',
			'createdPartFile' => $createdPartFile,
		];
	}

	private function mockUploadFolder(int $mtime): Folder&MockObject {
		$uploadFolder = $this->createMock(Folder::class);
		$uploadFolder->method('getMTime')->willReturn($mtime);
		$uploadFolder->method('getDirectoryListing')->willReturn([]);
		$uploads = $this->createMock(Folder::class);
		$uploads->method('get')->with('upload-id')->willReturn($uploadFolder);
		$userRoot = $this->createMock(Folder::class);
		$userRoot->method('get')->with('uploads')->willReturn($uploads);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getParent')->willReturn($userRoot);
		$this->rootFolder->method('getUserFolder')->with('user0')->willReturn($userFolder);
		return $uploadFolder;
	}

	/** The part file as the share owner sees it, below a jail */
	private function mockDirectTarget(int $fileId): void {
		$jail = $this->createMock(Jail::class);
		$jail->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ObjectStoreStorage::class);
		$jail->method('getInstanceOfStorage')->willReturn($this->objectStore);
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn($fileId);
		$node->method('getStorage')->willReturn($jail);
		$this->rootFolder->method('get')->with(self::DIRECT_PATH)->willReturn($node);
	}
}
