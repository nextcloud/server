<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Versions;

use OCA\Files_Sharing\External\Storage as ExternalShareStorage;
use OCA\Files_Versions\Db\VersionsMapper;
use OCA\Files_Versions\Events\VersionCreatedEvent;
use OCA\Files_Versions\Versions\IVersionManager;
use OCA\Files_Versions\Versions\VersionsBackend;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Test\TestCase;
use Test\Traits\UserTrait;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class VersionsBackendTest extends TestCase {
	use UserTrait;

	private const USER = 'versions_backend_test';

	private IRootFolder $rootFolder;
	private VersionsMapper $versionsMapper;
	private VersionsBackend $backend;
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
		$this->backend = Server::get(VersionsBackend::class);
	}

	private function isVersionFileInCache(string $path): bool {
		$versionsRoot = $this->rootFolder->get('/' . self::USER . '/files_versions');
		return $versionsRoot->getStorage()->getCache()->inCache($versionsRoot->getInternalPath() . '/' . $path);
	}

	private function getVersionFile(string $path): File {
		$this->assertTrue($this->isVersionFileInCache($path), 'Version file is in the file cache');
		$file = $this->rootFolder->get('/' . self::USER . '/files_versions/' . $path);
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

		$this->assertFalse($this->isVersionFileInCache('blocked/file.txt.v' . $file->getMTime()));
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

	public function testDeleteVersion(): void {
		$file = $this->userFolder->newFile('file.txt', 'version 1');
		$file->touch(100);
		$this->backend->createVersion($this->user, $file);
		$file->putContent('current');
		$this->getVersionFile('file.txt.v100');

		$versions = array_filter(
			$this->backend->getVersionsForFile($this->user, $file),
			fn ($version) => $version->getRevisionId() === 100,
		);
		$this->backend->deleteVersion(current($versions));

		$this->assertFalse($this->isVersionFileInCache('file.txt.v100'), 'Version file is gone from the file cache');
		$versionsRoot = $this->rootFolder->get('/' . self::USER . '/files_versions');
		$this->assertFalse($versionsRoot->getStorage()->file_exists($versionsRoot->getInternalPath() . '/file.txt.v100'), 'Version file is gone from the storage');
		$timestamps = array_map(
			fn ($entity) => $entity->getTimestamp(),
			$this->versionsMapper->findAllVersionsForFileId($file->getId()),
		);
		$this->assertNotContains(100, $timestamps);
	}

	public function testGetVersionsForFileOnFederatedShare(): void {
		// Federated shares are shared storages too, owned by a remote user
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnCallback(fn (string $class): bool => in_array($class, [ISharedStorage::class, ExternalShareStorage::class], true));
		$storage->method('getOwner')->willReturn('remote_user@remote.example');
		$file = $this->createMock(FileInfo::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getId')->willReturn(42);
		$file->method('getPath')->willReturn('/' . self::USER . '/files/federated/file.txt');

		$this->assertSame([], $this->backend->getVersionsForFile($this->user, $file));
	}

	public function testVersionsOfSharedFileAsRecipient(): void {
		$recipient = 'versions_backend_test_recipient';
		$this->createUser($recipient, '');
		$folder = $this->userFolder->newFolder('shared');
		$folder->newFile('file.txt', 'current');
		$this->rootFolder->getUserFolder(self::USER)->getParent()->newFolder('files_versions/shared')->newFile('file.txt.v100', 'old');

		$shareManager = Server::get(IShareManager::class);
		$share = $shareManager->newShare();
		$share->setNode($folder)
			->setShareType(IShare::TYPE_USER)
			->setSharedBy(self::USER)
			->setSharedWith($recipient)
			->setPermissions(Constants::PERMISSION_ALL);
		$shareManager->acceptShare($shareManager->createShare($share), $recipient);

		$this->loginAsUser($recipient);
		$recipientUser = Server::get(IUserManager::class)->get($recipient);
		$file = $this->rootFolder->getUserFolder($recipient)->get('shared/file.txt');

		$versions = $this->backend->getVersionsForFile($recipientUser, $file);
		$oldVersions = array_values(array_filter($versions, fn ($version) => $version->getRevisionId() === 100));
		$this->assertCount(1, $oldVersions);
		$this->assertSame(self::USER, $oldVersions[0]->getUser()->getUID());
		$this->assertSame('/shared/file.txt', $oldVersions[0]->getVersionPath());
		$this->assertSame('old', stream_get_contents($this->backend->read($oldVersions[0])));
		$this->assertSame('old', $this->backend->getVersionFile($recipientUser, $file, 100)->getContent());
	}

	public function testClearVersionsForFile(): void {
		$file = $this->userFolder->newFolder('folder')->newFile('file.txt', 'content');
		$versionsFolder = $this->rootFolder->getUserFolder(self::USER)->getParent()->newFolder('files_versions/folder');
		$versionsFolder->newFile('file.txt.v100', 'v100');
		$versionsFolder->newFile('file.txt.v200', 'v200');
		$versionsFolder->newFile('other.txt.v100', 'other');
		$this->backend->getVersionsForFile($this->user, $file);

		$this->backend->clearVersionsForFile($this->user, $file, $file);

		$this->assertFalse($this->isVersionFileInCache('folder/file.txt.v100'));
		$this->assertFalse($this->isVersionFileInCache('folder/file.txt.v200'));
		$this->assertTrue($this->isVersionFileInCache('folder/other.txt.v100'));
		$this->assertSame([], $this->versionsMapper->findAllVersionsForFileId($file->getId()));
	}

	private function getVersionEntityTimestamps(File $file): array {
		return array_map(fn ($entity) => $entity->getTimestamp(), $this->versionsMapper->findAllVersionsForFileId($file->getId()));
	}

	public function testGetVersionsForFileDoesNotWriteMetadata(): void {
		$file = $this->userFolder->newFile('listed.txt', 'current');
		$this->rootFolder->getUserFolder(self::USER)->getParent()->newFolder('files_versions')->newFile('listed.txt.v100', 'old version');
		$timestamps = $this->getVersionEntityTimestamps($file);

		$versions = $this->backend->getVersionsForFile($this->user, $file);

		$this->assertEqualsCanonicalizing([100, $file->getMTime()], array_map(fn ($version) => $version->getRevisionId(), $versions));
		$oldVersion = current(array_filter($versions, fn ($version) => $version->getRevisionId() === 100));
		$this->assertSame(11, $oldVersion->getSize());
		$this->assertSame('text/plain', $oldVersion->getMimetype());
		$this->assertSame($timestamps, $this->getVersionEntityTimestamps($file));
	}

	public function testSetMetadataValueOfVersionWithoutMetadata(): void {
		$file = $this->userFolder->newFile('named.txt', 'current');
		$this->rootFolder->getUserFolder(self::USER)->getParent()->newFolder('files_versions')->newFile('named.txt.v100', 'old version');

		$this->backend->setMetadataValue($file, 100, 'label', 'named');

		$versionEntity = $this->versionsMapper->findVersionForFileId($file->getId(), 100);
		$this->assertSame('named', $versionEntity->getMetadataValue('label'));
		$this->assertSame(11, $versionEntity->getSize());
		$oldVersion = current(array_filter(
			$this->backend->getVersionsForFile($this->user, $file),
			fn ($version) => $version->getRevisionId() === 100,
		));
		$this->assertSame(['label' => 'named'], $oldVersion->getMetadata());
	}

	public function testGetCurrentVersion(): void {
		$file = $this->userFolder->newFolder('folder')->newFile('current.txt', 'current');
		$versionEntity = $this->versionsMapper->findVersionForFileId($file->getId(), $file->getMTime());
		$versionEntity->setMetadataValue('label', 'named');

		$version = $this->backend->getCurrentVersion($file, $versionEntity);

		$this->assertNotNull($version);
		$this->assertSame($file->getMTime(), $version->getRevisionId());
		$this->assertSame(7, $version->getSize());
		$this->assertSame('text/plain', $version->getMimeType());
		$this->assertSame('/folder/current.txt', $version->getVersionPath());
		$this->assertSame($file->getId(), $version->getSourceFile()->getId());
		$this->assertSame('named', $version->getMetadataValue('label'));
	}

	public function testGetCurrentVersionOfOlderVersionEntity(): void {
		$file = $this->userFolder->newFile('older.txt', 'current');
		$versionEntity = $this->versionsMapper->findVersionForFileId($file->getId(), $file->getMTime());
		$versionEntity->setTimestamp($file->getMTime() - 10);

		$this->assertNull($this->backend->getCurrentVersion($file, $versionEntity));
	}

	public function testCreateVersionEntityDispatchesTheCurrentVersion(): void {
		$file = $this->userFolder->newFile('created.txt', 'current');
		$this->rootFolder->getUserFolder(self::USER)->getParent()->newFolder('files_versions')->newFile('created.txt.v100', 'old version');
		$this->backend->deleteVersionsEntity($file);
		$events = [];
		$listener = function (VersionCreatedEvent $event) use (&$events): void {
			$events[] = $event;
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(VersionCreatedEvent::class, $listener);
		try {
			Server::get(IVersionManager::class)->createVersionEntity($file);
		} finally {
			$eventDispatcher->removeListener(VersionCreatedEvent::class, $listener);
		}

		$this->assertCount(1, $events);
		$this->assertSame($file->getId(), $events[0]->getNode()->getId());
		$this->assertSame($file->getMTime(), $events[0]->getVersion()->getRevisionId());
	}
}
