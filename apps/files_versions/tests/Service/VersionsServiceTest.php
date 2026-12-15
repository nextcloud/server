<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Service;

use OC\Files\Node\NonExistingFile;
use OC\Files\View;
use OCA\Files_Versions\Expiration;
use OCA\Files_Versions\Service\VersionsService;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\Server;
use Test\TestCase;
use Test\Traits\UserTrait;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class VersionsServiceTest extends TestCase {
	use UserTrait;

	private $versionsRoot;
	private $userFolder;
	private int $expireTimestamp = 10;
	private bool $expirationEnabled = false;
	private VersionsService $versionsService;

	protected function setUp(): void {
		parent::setUp();

		$expiration = $this->createMock(Expiration::class);
		$expiration->method('getMaxAgeAsTimestamp')
			->willReturnCallback(function () {
				return $this->expireTimestamp;
			});
		$expiration->method('isEnabled')
			->willReturnCallback(fn () => $this->expirationEnabled);
		$this->overwriteService(Expiration::class, $expiration);
		/** @psalm-suppress InternalMethod */
		$this->versionsService = \OC::$server->getAppContainerForService(VersionsService::class)->resolve(VersionsService::class);

		\OC::$server->boot();

		$this->createUser('version_test', '');
		$this->loginAsUser('version_test');
		/** @var IRootFolder $root */
		$root = Server::get(IRootFolder::class);
		$this->userFolder = $root->getUserFolder('version_test');
	}

	protected function createPastFile(string $path, int $mtime): void {
		try {
			$file = $this->userFolder->get($path);
			$file->putContent((string)$mtime);
		} catch (NotFoundException $e) {
			$file = $this->userFolder->newFile($path, (string)$mtime);
		}
		$file->touch($mtime);
	}

	public function testExpireMaxAge(): void {
		$this->userFolder->newFolder('folder1');
		$this->userFolder->newFolder('folder1/sub1');
		$this->userFolder->newFolder('folder2');

		$this->createPastFile('file1', 100);
		$this->createPastFile('file1', 500);
		$this->createPastFile('file1', 900);

		$this->createPastFile('folder1/file2', 100);
		$this->createPastFile('folder1/file2', 200);
		$this->createPastFile('folder1/file2', 300);

		$this->createPastFile('folder1/sub1/file3', 400);
		$this->createPastFile('folder1/sub1/file3', 500);
		$this->createPastFile('folder1/sub1/file3', 600);

		$this->createPastFile('folder2/file4', 100);
		$this->createPastFile('folder2/file4', 600);
		$this->createPastFile('folder2/file4', 800);

		$this->assertCount(2, $this->versionsService->getVersions('version_test', 'file1'));
		$this->assertCount(2, $this->versionsService->getVersions('version_test', 'folder1/file2'));
		$this->assertCount(2, $this->versionsService->getVersions('version_test', 'folder1/sub1/file3'));
		$this->assertCount(2, $this->versionsService->getVersions('version_test', 'folder2/file4'));

		$this->expireTimestamp = 150;
		$this->versionsService->expireOlderThanMaxForUser('version_test');

		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'file1'));
		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'folder1/file2'));
		$this->assertCount(2, $this->versionsService->getVersions('version_test', 'folder1/sub1/file3'));
		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'folder2/file4'));

		$this->expireTimestamp = 550;
		$this->versionsService->expireOlderThanMaxForUser('version_test');

		$this->assertCount(0, $this->versionsService->getVersions('version_test', 'file1'));
		$this->assertCount(0, $this->versionsService->getVersions('version_test', 'folder1/file2'));
		$this->assertCount(0, $this->versionsService->getVersions('version_test', 'folder1/sub1/file3'));
		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'folder2/file4'));
	}

	public function testExpireDeletesOldestVersionsWhenOverQuota(): void {
		$this->expirationEnabled = true;
		$this->createUser('version_quota_test', '');
		$this->loginAsUser('version_quota_test');
		Server::get(IUserManager::class)->get('version_quota_test')->setQuota('1 KB');

		$userFolder = Server::get(IRootFolder::class)->getUserFolder('version_quota_test');
		$userFolder->newFolder('folder')->newFile('file.txt', 'content');
		/** @var Folder $versionsFolder */
		$versionsFolder = $userFolder->getParent()->newFolder('files_versions/folder');
		foreach ([1000, 2000, 3000, 4000] as $timestamp) {
			$versionsFolder->newFile('file.txt.v' . $timestamp, str_repeat('a', 300));
		}

		// Half of the free quota is available for versions, so the 1200 bytes
		// of versions exceed it. The oldest versions are deleted, but the two
		// newest are kept even though the versions are still over quota.
		$this->assertSame(600, $this->versionsService->expire('/folder/file.txt', 'version_quota_test'));
		$this->assertSame(['4000', '3000'], array_column($this->versionsService->getVersions('version_quota_test', '/folder/file.txt'), 'version'));
	}

	public function testDeleteRemovesVersionsOfDeletedFile(): void {
		/** @var Folder $versionsFolder */
		$versionsFolder = $this->userFolder->getParent()->newFolder('files_versions');
		$versionsFolder->newFile('deleted.txt.v100', 'version');
		$versionsFolder->newFile('kept.txt.v100', 'version');
		$kept = $this->userFolder->newFile('kept.txt', 'content');
		$deleted = new NonExistingFile(Server::get(IRootFolder::class), new View(), '/version_test/files/deleted.txt');

		$this->versionsService->markDeletedFile($deleted);
		$this->versionsService->delete($deleted);
		$this->versionsService->markDeletedFile($kept);
		$this->versionsService->delete($kept);

		$this->assertCount(0, $this->versionsService->getVersions('version_test', '/deleted.txt'));
		$this->assertCount(1, $this->versionsService->getVersions('version_test', '/kept.txt'));
	}
}
