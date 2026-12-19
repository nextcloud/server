<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\Exception\PartialOwnershipTransferException;
use OCA\Files\Service\OwnershipTransferService;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class OwnershipTransferServiceTest extends TestCase {
	private IUser $sourceUser;
	private IUser $targetUser;
	private IEventDispatcher&MockObject $eventDispatcher;
	private OwnershipTransferService $service;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		// The SQLite runner can use a tmpfs smaller than the default free-space reserve.
		$this->overwriteSystemConfig('localstorage.min_free_space', 0);
		$userManager = Server::get(IUserManager::class);
		$this->sourceUser = $userManager->createUser(static::getUniqueID('transfer-source'), 'test');
		$this->targetUser = $userManager->createUser(static::getUniqueID('transfer-target'), 'test');
		// Object storage reports unlimited space as SPACE_UNLIMITED, which the quota check does not accept
		$this->targetUser->setQuota('1 GB');

		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->service = new OwnershipTransferService(
			Server::get(IEncryptionManager::class),
			Server::get(IShareManager::class),
			Server::get(IMountManager::class),
			Server::get(IUserMountCache::class),
			$userManager,
			Server::get(IFactory::class),
			Server::get(IRootFolder::class),
			$this->eventDispatcher,
			Server::get(IDBConnection::class),
			Server::get(ISetupManager::class),
		);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->sourceUser->delete();
		$this->targetUser->delete();
		parent::tearDown();
	}

	public function testTransferLogsCriticalAction(): void {
		$this->loginAsUser($this->sourceUser->getUID());
		Server::get(IRootFolder::class)
			->getUserFolder($this->sourceUser->getUID())
			->newFolder('transfer')
			->newFile('a.txt', 'content');

		/** @var list<Event> $events */
		$events = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event;
			});

		$this->service->transfer($this->sourceUser, $this->targetUser, 'transfer', null, true);

		$auditEvents = array_values(array_filter($events, static fn (Event $event): bool => $event instanceof CriticalActionPerformedEvent));
		$this->assertCount(1, $auditEvents);
		$this->assertSame('files.ownership.transferred', $auditEvents[0]->getOperation());
		$this->assertSame('Ownership of "%s" was transferred from user "%s" to user "%s" into "%s"', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'path' => 'transfer',
			'sourceUser' => $this->sourceUser->getUID(),
			'targetUser' => $this->targetUser->getUID(),
			'targetPath' => $this->targetUser->getUID() . '/files/',
			'move' => true,
		], $auditEvents[0]->getParameters());
	}

	/** @return array<string, array{bool, bool}> */
	public static function nestedTransferProvider(): array {
		return [
			'folder to files root' => [true, true],
			'file to files root' => [false, true],
			'folder to transfer folder' => [true, false],
			'file to transfer folder' => [false, false],
		];
	}

	#[DataProvider('nestedTransferProvider')]
	public function testShareRestorationFailurePreservesFileMoveAndAudit(bool $transferFolder, bool $move): void {
		$source = $this->sourceUser->getUID();
		$target = $this->targetUser->getUID();
		$this->loginAsUser($source);
		$rootFolder = Server::get(IRootFolder::class);
		$sourceFolder = $rootFolder->getUserFolder($source);
		$parent = $sourceFolder->newFolder('parent');
		$file = ($transferFolder ? $parent->newFolder('transfer') : $parent)->newFile('a.txt', 'content');
		$selection = $transferFolder ? 'parent/transfer' : 'parent/a.txt';

		$share = $this->createMock(IShare::class);
		$share->method('getId')->willReturn('42');
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getSharedBy')->willReturn($source);
		$share->method('getShareOwner')->willReturn($source);
		// If the old node ID cannot be resolved, restoration must use the destination path.
		$share->method('getNode')->willReturnOnConsecutiveCalls($file, $file, $this->throwException(new NotFoundException()));

		$shareManager = $this->createMock(IShareManager::class);
		$shareManager->method('getSharesBy')->willReturnCallback(
			static fn ($uid, $type, $node, $reshares, $limit, $offset): array
				=> $type === IShare::TYPE_LINK && $offset === 0 ? [$share] : [],
		);
		$shareManager->expects($this->once())->method('updateShare')
			->willThrowException(new \RuntimeException('share update failed'));
		$auditOperations = [];
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(
			static function (Event $event) use (&$auditOperations): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditOperations[] = $event->getOperation();
				}
			},
		);
		$service = new OwnershipTransferService(
			Server::get(IEncryptionManager::class),
			$shareManager,
			Server::get(IMountManager::class),
			Server::get(IUserMountCache::class),
			Server::get(IUserManager::class),
			Server::get(IFactory::class),
			$rootFolder,
			$this->eventDispatcher,
			Server::get(IDBConnection::class),
		);

		try {
			$service->transfer($this->sourceUser, $this->targetUser, $selection, null, $move);
			$this->fail('Expected a partial transfer');
		} catch (PartialOwnershipTransferException $e) {
			$targetFolder = $rootFolder->getUserFolder($target);
			if (!$move) {
				$listing = $targetFolder->getDirectoryListing();
				$this->assertCount(1, $listing);
				$this->assertInstanceOf(Folder::class, $listing[0]);
				$targetFolder = $listing[0];
			}
			$expectedPath = $targetFolder->getPath() . '/' . basename($selection);
			$this->assertSame($expectedPath, $e->destinationPath);
			$this->assertStringContainsString('Files were transferred to "' . $expectedPath . '"', $e->getMessage());
			$this->assertSame(['Share 42: share update failed'], $e->shareErrors);

			$movedFile = $targetFolder->get($transferFolder ? 'transfer/a.txt' : 'a.txt');
			$this->assertInstanceOf(File::class, $movedFile);
			$this->assertSame('content', $movedFile->getContent());
		}
		$this->assertFalse($sourceFolder->nodeExists($selection));
		$this->assertSame(['files.ownership.transferred'], $auditOperations);
	}
}
