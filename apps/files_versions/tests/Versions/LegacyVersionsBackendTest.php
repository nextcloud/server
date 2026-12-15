<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Versions;

use OCA\Files_Versions\Db\VersionsMapper;
use OCA\Files_Versions\Versions\LegacyVersionsBackend;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use Test\TestCase;
use Test\Traits\UserTrait;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class LegacyVersionsBackendTest extends TestCase {
	use UserTrait;

	private const USER = 'versions_backend_test';

	private IRootFolder $rootFolder;
	private VersionsMapper $versionsMapper;
	private LegacyVersionsBackend $backend;
	private IUser $user;
	private Folder $userFolder;

	protected function setUp(): void {
		parent::setUp();
		\OC::$server->boot();

		$this->createUser(self::USER, '');
		$this->loginAsUser(self::USER);
		$this->user = Server::get(IUserManager::class)->get(self::USER);
		$this->rootFolder = Server::get(IRootFolder::class);
		$this->userFolder = $this->rootFolder->getUserFolder(self::USER);
		$this->versionsMapper = Server::get(VersionsMapper::class);
		$this->backend = Server::get(LegacyVersionsBackend::class);
	}

	private function getVersionFile(string $path): File {
		$versionsRoot = $this->rootFolder->get('/' . self::USER . '/files_versions');
		$this->assertTrue(
			$versionsRoot->getStorage()->getCache()->inCache($versionsRoot->getInternalPath() . '/' . $path),
			'Version file is in the file cache',
		);
		$file = $versionsRoot->get($path);
		$this->assertInstanceOf(File::class, $file);
		return $file;
	}

	public function testCreateVersion(): void {
		$file = $this->userFolder->newFolder('folder')->newFile('file.txt', 'content');

		$this->backend->createVersion($this->user, $file);

		$versionFile = $this->getVersionFile('folder/file.txt.v' . $file->getMTime());
		$this->assertSame('content', $versionFile->getContent());
	}

	public function testCreateVersionSkipsWhenAFileBlocksTheVersionsFolder(): void {
		$file = $this->userFolder->newFolder('blocked')->newFile('file.txt', 'content');
		$this->userFolder->getParent()->newFolder('files_versions')->newFile('blocked', 'not a folder');

		$this->backend->createVersion($this->user, $file);

		$this->assertFalse($this->rootFolder->nodeExists('/' . self::USER . '/files_versions/blocked/file.txt.v' . $file->getMTime()));
	}

	public function testImportVersionsForFile(): void {
		$source = $this->userFolder->newFile('source.txt', 'version 1');
		$source->touch(100);
		$this->backend->createVersion($this->user, $source);
		$source->putContent('current');
		$target = $this->userFolder->newFolder('folder')->newFile('target.txt', 'current');
		$target->touch(50);

		$versions = $this->backend->getVersionsForFile($this->user, $source);
		$this->backend->importVersionsForFile($this->user, $source, $target, $versions);

		$versionFile = $this->getVersionFile('folder/target.txt.v100');
		$this->assertSame('version 1', $versionFile->getContent());

		$timestamps = array_map(
			fn ($entity) => $entity->getTimestamp(),
			$this->versionsMapper->findAllVersionsForFileId($target->getId()),
		);
		$this->assertContains(100, $timestamps);
		$this->assertContains($source->getMTime(), $timestamps);
	}
}
