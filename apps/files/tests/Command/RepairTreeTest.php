<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Command;

use OCA\Files\Command\RepairTree;
use OCP\Console\IOutput;
use OCP\Files\Cache\ICache;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\Server;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class RepairTreeTest extends TestCase {
	private string $user;
	private ICache $cache;
	private int $folderId;

	protected function setUp(): void {
		parent::setUp();

		$this->user = $this->getUniqueID('repairtree_');
		Server::get(IUserManager::class)->createUser($this->user, 'pass');

		$userFolder = Server::get(IRootFolder::class)->getUserFolder($this->user);
		$folder = $userFolder->newFolder('folder');
		$folder->newFile('present.txt', 'foo');
		$folder->newFile('ghost.txt', 'bar');

		$this->cache = $folder->getStorage()->getCache();
		$this->folderId = $folder->getId();
	}

	protected function tearDown(): void {
		Server::get(IUserManager::class)->get($this->user)?->delete();
		parent::tearDown();
	}

	/**
	 * Move a cache entry to a new path and parent without touching the file on disk
	 */
	private function breakEntry(string $path, string $newPath, int $newParent): int {
		$fileId = $this->cache->getId($path);
		$this->cache->update($fileId, ['path' => $newPath, 'parent' => $newParent]);
		return $fileId;
	}

	private function repair(bool $dryRun): void {
		$command = Server::get(RepairTree::class);
		$command($this->createMock(IOutput::class), $dryRun, (string)$this->cache->getNumericStorageId());
	}

	public function testDeletesOrphanWithoutFile(): void {
		// a trash bin move whose target folder was removed at the same time
		$fileId = $this->breakEntry('files/folder/ghost.txt', 'files_trashbin/files/ghost.txt.d1', -1);

		$this->repair(false);

		$this->assertFalse($this->cache->get($fileId));
		$this->assertNotFalse($this->cache->get('files/folder/present.txt'));
	}

	public function testDeletesEntryWithRemovedParent(): void {
		$fileId = $this->breakEntry('files/folder/ghost.txt', 'files_trashbin/files/ghost.txt.d1', PHP_INT_MAX);

		$this->repair(false);

		$this->assertFalse($this->cache->get($fileId));
	}

	public function testReattachesOrphanWithFile(): void {
		$fileId = $this->breakEntry('files/folder/present.txt', 'files/folder/present.txt', -1);

		$this->repair(false);

		$this->assertSame($this->folderId, $this->cache->get($fileId)->getParentId());
	}

	public function testDryRunChangesNothing(): void {
		$ghostId = $this->breakEntry('files/folder/ghost.txt', 'files_trashbin/files/ghost.txt.d1', -1);
		$presentId = $this->breakEntry('files/folder/present.txt', 'files/folder/present.txt', -1);

		$this->repair(true);

		$this->assertSame(-1, $this->cache->get($ghostId)->getParentId());
		$this->assertSame(-1, $this->cache->get($presentId)->getParentId());
	}
}
