<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Service;

use OC\Files\Node\NonExistingFile;
use OC\Files\View;
use OCA\Files_Versions\BackgroundJob\ExpireFileVersions;
use OCA\Files_Versions\Db\VersionEntity;
use OCA\Files_Versions\Db\VersionsMapper;
use OCA\Files_Versions\Events\AbstractVersionDeletionEvent;
use OCA\Files_Versions\Events\BeforeVersionDeletedEvent;
use OCA\Files_Versions\Events\VersionDeletedEvent;
use OCA\Files_Versions\Events\VersionDeletionTrigger;
use OCA\Files_Versions\Expiration;
use OCA\Files_Versions\Service\ExpireVersionsService;
use OCA\Files_Versions\Service\VersionsService;
use OCA\Files_Versions\Versions\IVersionManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Traits\UserTrait;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class VersionsServiceTest extends TestCase {
	use UserTrait;

	private $versionsRoot;
	private $userFolder;
	private int $expireTimestamp = 10;
	private bool $expirationEnabled = false;
	/** Versions older than this are expired */
	private int $expiredBefore = 0;
	private VersionsService $versionsService;
	private ExpireVersionsService $expireVersionsService;
	/** @var list<string> */
	private static array $deletedVersionPaths = [];
	/** @var list<string> */
	private static array $beforeDeletedVersionPaths = [];

	protected function setUp(): void {
		parent::setUp();

		$expiration = $this->createMock(Expiration::class);
		$expiration->method('getMaxAgeAsTimestamp')
			->willReturnCallback(function () {
				return $this->expireTimestamp;
			});
		$expiration->method('isEnabled')
			->willReturnCallback(fn () => $this->expirationEnabled);
		$expiration->method('isExpired')
			->willReturnCallback(fn (int $timestamp) => $timestamp < $this->expiredBefore);
		$this->createServices($expiration);

		\OC::$server->boot();

		$this->createUser('version_test', '');
		$this->loginAsUser('version_test');
		/** @var IRootFolder $root */
		$root = Server::get(IRootFolder::class);
		$this->userFolder = $root->getUserFolder('version_test');
	}

	private function createServices(Expiration $expiration): void {
		// Not registered as a service: the shared services keep the dependencies they were created with
		$this->versionsService = new VersionsService(
			Server::get(IRootFolder::class),
			Server::get(IUserManager::class),
			Server::get(IUserSession::class),
			Server::get(IEventDispatcher::class),
			Server::get(IVersionManager::class),
			$expiration,
			Server::get(IJobList::class),
			Server::get(IMimeTypeDetector::class),
			Server::get(IDBConnection::class),
			Server::get(LoggerInterface::class),
		);
		$this->expireVersionsService = new ExpireVersionsService(
			Server::get(IRootFolder::class),
			Server::get(IUserManager::class),
			Server::get(ISetupManager::class),
			$this->versionsService,
			Server::get(VersionsMapper::class),
			$expiration,
			Server::get(LoggerInterface::class),
		);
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
		$events = $this->captureVersionDeletedEvents(fn () => $this->expireVersionsService->expireOlderThanMaxForUser('version_test'));
		$this->assertEqualsCanonicalizing([
			['version_test', '/file1', 100, VersionDeletionTrigger::Retention],
			['version_test', '/folder1/file2', 100, VersionDeletionTrigger::Retention],
			['version_test', '/folder2/file4', 100, VersionDeletionTrigger::Retention],
		], $events);
		$this->assertEqualsCanonicalizing(['/file1.v100', '/folder1/file2.v100', '/folder2/file4.v100'], self::$deletedVersionPaths);

		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'file1'));
		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'folder1/file2'));
		$this->assertCount(2, $this->versionsService->getVersions('version_test', 'folder1/sub1/file3'));
		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'folder2/file4'));

		$this->expireTimestamp = 550;
		$this->expireVersionsService->expireOlderThanMaxForUser('version_test');

		$this->assertCount(0, $this->versionsService->getVersions('version_test', 'file1'));
		$this->assertCount(0, $this->versionsService->getVersions('version_test', 'folder1/file2'));
		$this->assertCount(0, $this->versionsService->getVersions('version_test', 'folder1/sub1/file3'));
		$this->assertCount(1, $this->versionsService->getVersions('version_test', 'folder2/file4'));
	}

	public function testExpireMaxAgeKeepsNamedVersions(): void {
		$file = $this->userFolder->newFile('named.txt', 'content');
		/** @var Folder $versionsFolder */
		$versionsFolder = $this->userFolder->getParent()->newFolder('files_versions');
		$versionsFolder->newFile('named.txt.v100', 'named');
		$versionsFolder->newFile('named.txt.v200', 'unnamed');
		// versions of the files of a folder named like a version
		$this->userFolder->newFolder('backup.v100')->newFile('notes.txt', 'notes');
		$versionsFolder->newFolder('backup.v100')->newFile('notes.txt.v5000', 'notes');
		$mapper = Server::get(VersionsMapper::class);
		foreach ([100 => 'named', 200 => ''] as $timestamp => $label) {
			$entity = new VersionEntity();
			$entity->setFileId($file->getId());
			$entity->setTimestamp($timestamp);
			$entity->setSize(5);
			$entity->setMimetype(0);
			$entity->setMetadata(['label' => $label]);
			$mapper->insert($entity);
		}

		$this->expireTimestamp = 300;
		$this->expireVersionsService->expireOlderThanMaxForUser('version_test');

		$this->assertSame(['100'], array_column($this->versionsService->getVersions('version_test', '/named.txt'), 'version'));
		$this->assertEqualsCanonicalizing(
			[100, $file->getMTime()],
			array_map(fn (VersionEntity $entity) => $entity->getTimestamp(), $mapper->findAllVersionsForFileId($file->getId())),
		);
		$this->assertTrue($versionsFolder->nodeExists('backup.v100/notes.txt.v5000'));
	}

	public function testExpireMaxAgeDeletesVersionsOfDeletedFiles(): void {
		$this->userFolder->newFile('existing.txt', 'content');
		/** @var Folder $versionsFolder */
		$versionsFolder = $this->userFolder->getParent()->newFolder('files_versions');
		$versionsFolder->newFile('existing.txt.v5000', 'recent');
		$versionsFolder->newFile('gone.txt.v5000', 'recent');

		$this->expireTimestamp = 300;
		$events = $this->captureVersionDeletedEvents(fn () => $this->expireVersionsService->expireOlderThanMaxForUser('version_test'));

		$this->assertSame([['version_test', '/gone.txt', 5000, VersionDeletionTrigger::Retention]], $events);
		$this->assertCount(1, $this->versionsService->getVersions('version_test', '/existing.txt'));
	}

	public function testVersionsCanBeDeletedWhileReadingBatches(): void {
		$this->createUser('version_batch_test', '');
		/** @var Folder $versionsFolder */
		$versionsFolder = Server::get(IRootFolder::class)->getUserFolder('version_batch_test')->getParent()->newFolder('files_versions');
		$versionsFolder->newFolder('folder');
		$paths = ['/a.txt.v100', '/a.txt.v200', '/folder/b.txt.v100', '/folder/b.txt.v200', '/c.txt.v100'];
		foreach ($paths as $path) {
			$versionsFolder->newFile(ltrim($path, '/'), 'version');
		}

		$batches = [];
		foreach ($this->versionsService->getAllVersionsInBatches('version_batch_test', 2) as $batch) {
			$batches[] = array_keys($batch);
			// Keep one version of each batch, so that the next one can neither skip nor repeat versions
			$versionsFolder->get(ltrim((string)array_key_first($batch), '/'))->delete();
		}

		$this->assertSame([2, 2, 1], array_map(count(...), $batches));
		$this->assertEqualsCanonicalizing($paths, array_merge(...$batches));
		$this->assertCount(2, $this->versionsService->getAllVersions('version_batch_test'));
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
		$events = $this->captureVersionDeletedEvents(fn () => $this->assertSame(600, $this->expireVersionsService->expire('/folder/file.txt', 'version_quota_test')));
		$this->assertEqualsCanonicalizing([
			['version_quota_test', '/folder/file.txt', 1000, VersionDeletionTrigger::Quota],
			['version_quota_test', '/folder/file.txt', 2000, VersionDeletionTrigger::Quota],
		], $events);
		$this->assertEqualsCanonicalizing(['/folder/file.txt.v1000', '/folder/file.txt.v2000'], self::$deletedVersionPaths);
		$this->assertSame(['4000', '3000'], array_column($this->versionsService->getVersions('version_quota_test', '/folder/file.txt'), 'version'));
	}

	public function testExpireOverQuotaOnlyFreesTheNeededSpace(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->with('versions_retention_obligation', 'auto')
			->willReturn('auto');
		$this->createServices(new Expiration($config, Server::get(ITimeFactory::class), Server::get(LoggerInterface::class)));

		$this->createUser('version_auto_quota_test', '');
		$this->loginAsUser('version_auto_quota_test');
		Server::get(IUserManager::class)->get('version_auto_quota_test')->setQuota('4 KB');

		$userFolder = Server::get(IRootFolder::class)->getUserFolder('version_auto_quota_test');
		$userFolder->newFile('file.txt', 'content');
		$userFolder->newFile('other.txt', 'other');
		$versionsFolder = $userFolder->getParent()->newFolder('files_versions');
		$now = time();
		// Far enough apart that no version is thinned out
		$timestamps = array_map(fn (int $days): int => $now - $days * 86400, [2, 4, 6, 8]);
		foreach ($timestamps as $timestamp) {
			$versionsFolder->newFile('file.txt.v' . $timestamp, str_repeat('a', 300));
			$versionsFolder->newFile('other.txt.v' . ($timestamp - 3600), str_repeat('a', 300));
		}

		// 2042 bytes are available for the 2400 bytes of versions, so the two oldest ones have to go
		$this->assertSame(1800, $this->expireVersionsService->expire('/file.txt', 'version_auto_quota_test'));
		$this->assertCount(3, $this->versionsService->getVersions('version_auto_quota_test', '/file.txt'));
		$this->assertCount(3, $this->versionsService->getVersions('version_auto_quota_test', '/other.txt'));
	}

	public function testExpireOverQuotaKeepsNamedVersionsOfOtherFiles(): void {
		$this->expirationEnabled = true;
		$this->expiredBefore = 1600;
		$this->createUser('version_named_quota_test', '');
		$this->loginAsUser('version_named_quota_test');
		Server::get(IUserManager::class)->get('version_named_quota_test')->setQuota('1 KB');

		$userFolder = Server::get(IRootFolder::class)->getUserFolder('version_named_quota_test');
		$userFolder->newFolder('folder')->newFile('file.txt', 'content');
		$other = $userFolder->newFile('other.txt', 'other');
		$versionsFolder = $userFolder->getParent()->newFolder('files_versions');
		$fileVersionsFolder = $versionsFolder->newFolder('folder');
		foreach ([1000, 2000, 3000, 4000] as $timestamp) {
			$fileVersionsFolder->newFile('file.txt.v' . $timestamp, str_repeat('a', 300));
		}
		// versions of the files of a folder named like a version
		$versionsFolder->newFolder('backup.v100')->newFile('notes.txt.v5000', 'notes');
		$versionsFolder->newFile('other.txt.v1500', str_repeat('a', 300));
		$versionsFolder->newFile('other.txt.v2500', str_repeat('a', 300));
		$mapper = Server::get(VersionsMapper::class);
		foreach ([1500 => 'named', 2500 => ''] as $timestamp => $label) {
			$entity = new VersionEntity();
			$entity->setFileId($other->getId());
			$entity->setTimestamp($timestamp);
			$entity->setSize(300);
			$entity->setMimetype(0);
			$entity->setMetadata(['label' => $label]);
			$mapper->insert($entity);
		}

		// 1000 is expired; then the oldest versions are deleted until the two
		// newest remain, skipping the named version 1500 of the other file.
		$this->assertSame(605, $this->expireVersionsService->expire('/folder/file.txt', 'version_named_quota_test'));
		$this->assertTrue($versionsFolder->nodeExists('backup.v100/notes.txt.v5000'));
		$this->assertSame(['4000'], array_column($this->versionsService->getVersions('version_named_quota_test', '/folder/file.txt'), 'version'));
		$this->assertSame(['1500'], array_column($this->versionsService->getVersions('version_named_quota_test', '/other.txt'), 'version'));
		$this->assertEqualsCanonicalizing(
			[1500, $other->getMTime()],
			array_map(fn (VersionEntity $entity) => $entity->getTimestamp(), $mapper->findAllVersionsForFileId($other->getId())),
		);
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

	public function testGetVersionsOnlyListsVersionsOfTheFile(): void {
		$this->createUser('version_names_test', '');
		/** @var Folder $versionsFolder */
		$versionsFolder = Server::get(IRootFolder::class)->getUserFolder('version_names_test')->getParent()->newFolder('files_versions');
		$versionsFolder->newFile('file.txt.v100', 'abc');
		$versionsFolder->newFile('file.txt.v1.v200', 'version of file.txt.v1');
		$versionsFolder->newFile('File.txt.v300', 'version of File.txt');
		$versionsFolder->newFile('file.txt.vinvalid', 'not a version');

		$versions = $this->versionsService->getVersions('version_names_test', '/file.txt');

		$this->assertSame(['100'], array_column($versions, 'version'));
		$this->assertSame(3, $versions['/file.txt.v100']['size']);
		$this->assertSame('/file.txt', $versions['/file.txt.v100']['path']);
		$this->assertSame(['200'], array_column($this->versionsService->getVersions('version_names_test', '/file.txt.v1'), 'version'));
	}

	public function testScheduleExpireQueuesAJobWhenExpirationIsEnabled(): void {
		$jobList = Server::get(IJobList::class);
		$argument = ['uid' => 'version_test', 'path' => '/file.txt'];
		try {
			$this->versionsService->scheduleExpire('version_test', '/file.txt');
			$this->assertFalse($jobList->has(ExpireFileVersions::class, $argument));

			$this->expirationEnabled = true;
			$this->versionsService->scheduleExpire('version_test', '/file.txt');
			$this->assertTrue($jobList->has(ExpireFileVersions::class, $argument));
		} finally {
			$jobList->remove(ExpireFileVersions::class, $argument);
		}
	}

	public function testDeleteRevisionWithoutVersionOwnerFails(): void {
		$file = $this->createMock(FileInfo::class);
		$file->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$file->method('getPath')->willReturn('/unknown/files/file.txt');
		self::logout();

		$this->expectException(NotFoundException::class);
		$this->versionsService->deleteRevision($file, 100);
	}

	public function testDeletingAMissingVersionIsNotReportedAsDone(): void {
		$file = $this->userFolder->newFile('missing.txt', 'content');
		self::$deletedVersionPaths = [];
		\OC_Hook::connect('\OCP\Versions', 'delete', self::class, 'recordDeletedVersion');
		$events = [];
		$listener = function (VersionDeletedEvent $event) use (&$events): void {
			$events[] = $event;
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(VersionDeletedEvent::class, $listener);
		try {
			$this->versionsService->deleteRevision($file, 100);
		} finally {
			$eventDispatcher->removeListener(VersionDeletedEvent::class, $listener);
			\OC_Hook::clear('\OCP\Versions', 'delete');
		}

		$this->assertSame([], $events);
		$this->assertSame([], self::$deletedVersionPaths);
	}

	public function testDeleteVersionRejectsPathsOfNoVersion(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->versionsService->deleteVersion('version_test', '/file.txt', VersionDeletionTrigger::Deleted);
	}

	public static function recordDeletedVersion(array $params): void {
		self::$deletedVersionPaths[] = $params['path'];
	}

	public static function recordBeforeDeletedVersion(array $params): void {
		self::$beforeDeletedVersionPaths[] = $params['path'];
	}

	public function testDeleteKeepsVersionsOfUnmarkedFile(): void {
		/** @var Folder $versionsFolder */
		$versionsFolder = $this->userFolder->getParent()->newFolder('files_versions');
		$versionsFolder->newFile('unmarked.txt.v200', 'version');
		$deleted = new NonExistingFile(Server::get(IRootFolder::class), new View(), '/version_test/files/unmarked.txt');

		$events = $this->captureVersionDeletedEvents(function () use ($deleted): void {
			$this->versionsService->markDeletedFile($deleted);
			$this->versionsService->unmarkDeletedFile($deleted);
			$this->versionsService->delete($deleted);
		});

		$this->assertSame([], $events);
		$this->assertTrue($versionsFolder->nodeExists('unmarked.txt.v200'));
	}

	public function testDeletionsReportVersionPaths(): void {
		/** @var Folder $versionsFolder */
		$versionsFolder = $this->userFolder->getParent()->newFolder('files_versions');
		$versionsFolder->newFile('file.txt.v100', 'version');
		$versionsFolder->newFile('deleted.txt.v200', 'version');
		$file = $this->userFolder->newFile('file.txt', 'content');
		$deleted = new NonExistingFile(Server::get(IRootFolder::class), new View(), '/version_test/files/deleted.txt');

		$events = $this->captureVersionDeletedEvents(function () use ($file, $deleted): void {
			$this->versionsService->deleteRevision($file, 100);
			$this->versionsService->markDeletedFile($deleted);
			$this->versionsService->delete($deleted);
		});

		$this->assertSame(['/file.txt.v100', '/deleted.txt.v200'], self::$deletedVersionPaths);
		$this->assertSame([
			['version_test', '/file.txt', 100, VersionDeletionTrigger::Deleted],
			['version_test', '/deleted.txt', 200, VersionDeletionTrigger::Deleted],
		], $events);
	}

	/**
	 * Record the deleted versions, the paths of the legacy delete hooks are recorded in self::$deletedVersionPaths
	 *
	 * Every deletion must be announced before it happens, with the same values.
	 *
	 * @return list<array{string, string, int, VersionDeletionTrigger}>
	 */
	private function captureVersionDeletedEvents(callable $action): array {
		self::$deletedVersionPaths = [];
		self::$beforeDeletedVersionPaths = [];
		\OC_Hook::connect('\OCP\Versions', 'preDelete', self::class, 'recordBeforeDeletedVersion');
		\OC_Hook::connect('\OCP\Versions', 'delete', self::class, 'recordDeletedVersion');
		$events = [];
		$beforeEvents = [];
		$listener = function (AbstractVersionDeletionEvent $event) use (&$events, &$beforeEvents): void {
			$values = [$event->getUserId(), $event->getPath(), $event->getRevision(), $event->getTrigger()];
			if ($event instanceof BeforeVersionDeletedEvent) {
				$beforeEvents[] = $values;
			} else {
				$events[] = $values;
			}
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(BeforeVersionDeletedEvent::class, $listener);
		$eventDispatcher->addListener(VersionDeletedEvent::class, $listener);
		try {
			$action();
		} finally {
			$eventDispatcher->removeListener(BeforeVersionDeletedEvent::class, $listener);
			$eventDispatcher->removeListener(VersionDeletedEvent::class, $listener);
			\OC_Hook::clear('\OCP\Versions', 'preDelete');
			\OC_Hook::clear('\OCP\Versions', 'delete');
		}

		$this->assertSame($events, $beforeEvents);
		$this->assertSame(self::$deletedVersionPaths, self::$beforeDeletedVersionPaths);
		return $events;
	}
}
