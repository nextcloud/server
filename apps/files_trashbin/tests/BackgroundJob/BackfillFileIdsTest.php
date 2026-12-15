<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Tests\BackgroundJob;

use OCA\Files_Trashbin\BackgroundJob\BackfillFileIds;
use OCA\Files_Trashbin\Tests\RefreshTrashbinTrait;
use OCA\Files_Trashbin\Trash\TrashBackend;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class BackfillFileIdsTest extends \Test\TestCase {
	use RefreshTrashbinTrait;

	private IUser $user;
	private IUserManager $userManager;
	private IRootFolder $rootFolder;
	private TrashBackend $backend;
	private IJobList&MockObject $jobList;
	private BackfillFileIds $job;

	protected function setUp(): void {
		parent::setUp();
		$this->refreshTrashbin();

		$this->userManager = Server::get(IUserManager::class);
		$this->rootFolder = Server::get(IRootFolder::class);
		$this->backend = Server::get(TrashBackend::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->job = new class(Server::get(ITimeFactory::class), $this->metadataMapper, $this->userManager, Server::get(IUserMountCache::class), Server::get(IDBConnection::class), $this->jobList) extends BackfillFileIds {
			public int $batchSize = 1000;

			#[\Override]
			protected function getBatchSize(): int {
				return $this->batchSize;
			}
		};

		$uid = $this->getUniqueId('trash_user_');
		$this->user = $this->userManager->createUser($uid, $uid);
		$this->loginAsUser($uid);
	}

	protected function tearDown(): void {
		$this->logout();
		$this->user->delete();
		$this->restoreTrashbin();
		parent::tearDown();
	}

	private function userFolder(): Folder {
		return $this->rootFolder->getUserFolder($this->user->getUID());
	}

	/**
	 * @return array<string, int> trash bin file id by original name
	 */
	private function trashFilesWithoutFileId(string ...$names): array {
		foreach ($names as $name) {
			$this->userFolder()->newFile($name, 'foo')->delete();
		}

		$fileIds = [];
		foreach ($this->backend->listTrashRoot($this->user) as $item) {
			$fileIds[basename($item->getOriginalLocation())] = $item->getId();
		}

		foreach ($this->metadataMapper->findAllForUser($this->user->getUID()) as $metadata) {
			$metadata->fileId = null;
			$this->metadataMapper->update($metadata);
		}
		return $fileIds;
	}

	/**
	 * @return array<string, ?int>
	 */
	private function storedFileIds(): array {
		$fileIds = [];
		foreach ($this->metadataMapper->findAllForUser($this->user->getUID()) as $metadata) {
			$fileIds[$metadata->name] = $metadata->fileId;
		}
		return $fileIds;
	}

	private function runJob(?int $lastId = null, int $batchSize = 1000): void {
		$this->job->batchSize = $batchSize;
		self::invokePrivate($this->job, 'run', [['lastId' => $lastId]]);
	}

	public function testBackfillsFileIds(): void {
		$longName = str_repeat('a', 240) . '.txt';
		$fileIds = $this->trashFilesWithoutFileId('test.txt', $longName);

		$this->jobList->expects($this->never())->method('add');
		$this->runJob();

		$this->assertEquals($fileIds, $this->storedFileIds());
	}

	public function testKeepsRowsWithoutTrashFile(): void {
		$fileIds = $this->trashFilesWithoutFileId('test.txt', 'gone.txt');
		$this->userFolder()->getParent()->get('files_trashbin/files')->getFirstNodeById($fileIds['gone.txt'])->delete();

		$this->runJob();

		$this->assertEquals(['test.txt' => $fileIds['test.txt'], 'gone.txt' => null], $this->storedFileIds());
	}

	public function testSchedulesNextBatch(): void {
		$fileIds = $this->trashFilesWithoutFileId('first.txt', 'second.txt');
		$firstId = min(array_map(fn ($metadata) => $metadata->id, $this->metadataMapper->findAllForUser($this->user->getUID())));

		$this->jobList->expects($this->once())
			->method('add')
			->with(BackfillFileIds::class, ['lastId' => $firstId]);
		$this->runJob(batchSize: 1);
		$this->assertCount(1, array_filter($this->storedFileIds()));

		$this->runJob($firstId, 2);
		$this->assertEquals($fileIds, $this->storedFileIds());
	}
}
