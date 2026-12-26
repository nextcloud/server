<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OC\Files\Mount\MountPoint;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\StorageObjectStore;
use OC\Files\Storage\Temporary;
use OCA\Files\Exception\TransferOwnershipException;
use OCA\Files\Service\OwnershipTransferService;
use OCP\Constants;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IShareOwnerlessMount;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class OwnershipTransferServiceTest extends TestCase {
	private IUser $sourceUser;
	private IUser $targetUser;
	private ?IUser $sharer = null;
	private IEventDispatcher&MockObject $eventDispatcher;
	private OwnershipTransferService $service;
	/** @var list<string> */
	private array $addedMounts = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$userManager = Server::get(IUserManager::class);
		$this->sourceUser = $userManager->createUser(static::getUniqueID('transfer-source'), 'test');
		$this->targetUser = $userManager->createUser(static::getUniqueID('transfer-target'), 'test');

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
		$mountManager = Server::get(IMountManager::class);
		foreach ($this->addedMounts as $mountPoint) {
			$mountManager->removeMount($mountPoint);
		}
		$this->sourceUser->delete();
		$this->targetUser->delete();
		$this->sharer?->delete();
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

	public function testTransferHomeToDestinationPath(): void {
		$this->createSourceFiles();
		$targetFolder = $this->getUserFolder($this->targetUser);
		$targetFolder->newFolder('archive');

		$this->service->transfer($this->sourceUser, $this->targetUser, '', null, destinationPath: '/archive/');

		$this->assertSame('content', $targetFolder->get('archive/transfer/a.txt')->getContent());
		$this->assertSame('top', $targetFolder->get('archive/top.txt')->getContent());
		$this->assertFalse($this->getUserFolder($this->sourceUser)->nodeExists('transfer'));
		$this->assertSame([], array_values(array_filter(
			$targetFolder->getDirectoryListing(),
			static fn ($node): bool => str_starts_with($node->getName(), 'Transferred from'),
		)));
	}

	public function testTransferPathToDestinationPath(): void {
		$this->createSourceFiles();
		$targetFolder = $this->getUserFolder($this->targetUser);
		$targetFolder->newFolder('archive');

		$this->service->transfer($this->sourceUser, $this->targetUser, 'transfer', null, destinationPath: 'archive');

		$this->assertSame('content', $targetFolder->get('archive/transfer/a.txt')->getContent());
		$this->assertFalse($targetFolder->nodeExists('archive/top.txt'));
		$this->assertTrue($this->getUserFolder($this->sourceUser)->nodeExists('top.txt'));
	}

	public function testTransferToDestinationPathRefusesExistingName(): void {
		$this->createSourceFiles();
		$this->getUserFolder($this->targetUser)->newFolder('archive/transfer');

		try {
			$this->service->transfer($this->sourceUser, $this->targetUser, '', null, destinationPath: 'archive');
			$this->fail('Expected the transfer to be refused');
		} catch (TransferOwnershipException $e) {
			$this->assertSame('Destination path already contains "transfer"', $e->getMessage());
		}
		$this->assertTrue($this->getUserFolder($this->sourceUser)->nodeExists('transfer/a.txt'));
	}

	public static function invalidDestinationPathProvider(): array {
		return [
			'missing folder' => ['missing', 'Destination path does not exist: missing'],
			'file' => ['file.txt', 'Destination path is not a folder: file.txt'],
			'in a file' => ['file.txt/sub', 'Destination path is not a folder: file.txt/sub'],
			'parent folder' => ['archive/../../other', 'Invalid destination path: archive/../../other'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidDestinationPathProvider')]
	public function testTransferToInvalidDestinationPath(string $destinationPath, string $expectedMessage): void {
		$this->createSourceFiles();
		$targetFolder = $this->getUserFolder($this->targetUser);
		$targetFolder->newFolder('archive');
		$targetFolder->newFile('file.txt', 'file');

		$this->expectException(TransferOwnershipException::class);
		$this->expectExceptionMessage($expectedMessage);
		$this->service->transfer($this->sourceUser, $this->targetUser, '', null, destinationPath: $destinationPath);
	}

	public function testTransferToDestinationPathCannotBeCombinedWithMove(): void {
		$this->createSourceFiles();
		$this->getUserFolder($this->targetUser)->newFolder('archive');

		$this->expectException(TransferOwnershipException::class);
		$this->expectExceptionMessage('A destination path cannot be used when moving to the root of the destination user');
		$this->service->transfer($this->sourceUser, $this->targetUser, '', null, true, destinationPath: 'archive');
	}

	public function testTransferToDestinationPathRefusesMountsWithFileOwner(): void {
		$this->createSourceFiles();
		$this->addMount(new MountPoint(new Temporary(), '/' . $this->targetUser->getUID() . '/files/external', mountProvider: self::class));

		$this->expectException(TransferOwnershipException::class);
		$this->expectExceptionMessage('Destination path must be in the home folder of the destination user, or in a storage where files have no owner');
		$this->service->isLocalDestination($this->targetUser, 'external');
	}

	public function testTransferOutsideHomeRestoresSharesOfMovedFiles(): void {
		$this->createSourceFiles();
		$sourceFile = $this->getUserFolder($this->sourceUser)->newFolder('transfer/sub')->newFile('b.txt', 'b');
		$shareManager = Server::get(IShareManager::class);
		$share = $shareManager->newShare()
			->setNode($sourceFile)
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy($this->sourceUser->getUID())
			->setPermissions(Constants::PERMISSION_READ);
		$share = $shareManager->createShare($share);
		// moving files into an object store gives them new ids
		$objectStore = new ObjectStoreStorage(['objectstore' => new StorageObjectStore(new Temporary())]);
		$this->addMount(new class($objectStore, '/' . $this->targetUser->getUID() . '/files/team', mountProvider: self::class) extends MountPoint implements IShareOwnerlessMount {
		});

		$this->assertFalse($this->service->isLocalDestination($this->targetUser, 'team'));
		$this->service->transfer($this->sourceUser, $this->targetUser, 'transfer/sub', null, destinationPath: 'team');

		$targetFile = $this->getUserFolder($this->targetUser)->get('team/sub/b.txt');
		$this->assertNotSame($sourceFile->getId(), $targetFile->getId());
		$restoredShare = $shareManager->getShareById($share->getFullId());
		$this->assertSame($this->targetUser->getUID(), $restoredShare->getShareOwner());
		$this->assertSame($this->targetUser->getUID(), $restoredShare->getSharedBy());
		$this->assertSame($targetFile->getId(), $restoredShare->getNodeId());
	}

	public function testTransferMovesIncomingSharesIntoTransferredFolder(): void {
		$this->createSourceFiles();
		$incomingShare = $this->createIncomingShare();

		$this->service->transfer($this->sourceUser, $this->targetUser, '', null);

		$share = Server::get(IShareManager::class)->getShareById($incomingShare->getFullId(), $this->targetUser->getUID());
		$this->assertSame($this->targetUser->getUID(), $share->getSharedWith());
		$this->assertMatchesRegularExpression('#^/Transferred from [^/]+/shared$#', $share->getTarget());
	}

	public function testTransferOutsideHomeDoesNotTransferIncomingShares(): void {
		$this->createSourceFiles();
		$incomingShare = $this->createIncomingShare();
		$this->addOwnerlessMount('team');

		$this->service->transfer($this->sourceUser, $this->targetUser, '', null, destinationPath: 'team');

		$share = Server::get(IShareManager::class)->getShareById($incomingShare->getFullId());
		$this->assertSame($this->sourceUser->getUID(), $share->getSharedWith());
		$this->assertSame('/shared', $share->getTarget());
		$this->assertSame('content', $this->getUserFolder($this->targetUser)->get('team/transfer/a.txt')->getContent());
	}

	public function testTransferOutsideHomePutsIncomingSharesInIncomingSharesPath(): void {
		$this->createSourceFiles();
		$incomingShare = $this->createIncomingShare();
		$this->addOwnerlessMount('team');
		$this->getUserFolder($this->targetUser)->newFolder('received');

		$this->service->transfer($this->sourceUser, $this->targetUser, '', null, destinationPath: 'team', incomingSharesPath: '/received/');

		$share = Server::get(IShareManager::class)->getShareById($incomingShare->getFullId(), $this->targetUser->getUID());
		$this->assertSame($this->targetUser->getUID(), $share->getSharedWith());
		$this->assertSame('/received/shared', $share->getTarget());
	}

	public static function invalidIncomingSharesPathProvider(): array {
		return [
			'missing folder' => ['team', 'missing', 'Incoming shares path does not exist: missing'],
			'outside home' => ['team', 'team', 'Incoming shares path must be in the home folder of the destination user: team'],
			'destination in home' => ['received', 'received', 'An incoming shares path can only be used when the destination path is outside the home folder of the destination user'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidIncomingSharesPathProvider')]
	public function testTransferWithInvalidIncomingSharesPath(string $destinationPath, string $incomingSharesPath, string $expectedMessage): void {
		$this->createSourceFiles();
		$this->addOwnerlessMount('team');
		$this->getUserFolder($this->targetUser)->newFolder('received');

		try {
			$this->service->transfer($this->sourceUser, $this->targetUser, '', null, destinationPath: $destinationPath, incomingSharesPath: $incomingSharesPath);
			$this->fail('Expected the transfer to be refused');
		} catch (TransferOwnershipException $e) {
			$this->assertSame($expectedMessage, $e->getMessage());
		}
		$this->assertTrue($this->getUserFolder($this->sourceUser)->nodeExists('transfer/a.txt'));
	}

	public function testIncomingSharesPathRequiresDestinationPath(): void {
		$this->createSourceFiles();
		$this->getUserFolder($this->targetUser)->newFolder('received');

		$this->expectException(TransferOwnershipException::class);
		$this->expectExceptionMessage('An incoming shares path can only be used with a destination path');
		$this->service->transfer($this->sourceUser, $this->targetUser, '', null, incomingSharesPath: 'received');
	}

	public function testTransferCreatesMissingDestinationFolder(): void {
		$this->createSourceFiles();

		$this->service->transfer($this->sourceUser, $this->targetUser, 'transfer', null, destinationPath: 'archive/2026', createMissingFolders: true);

		$this->assertSame('content', $this->getUserFolder($this->targetUser)->get('archive/2026/transfer/a.txt')->getContent());
	}

	public function testTransferOutsideHomeCreatesMissingFolders(): void {
		$this->createSourceFiles();
		$incomingShare = $this->createIncomingShare();
		$this->addOwnerlessMount('team');

		$this->service->transfer($this->sourceUser, $this->targetUser, '', null, destinationPath: 'team/archive', incomingSharesPath: 'received/old', createMissingFolders: true);

		$this->assertSame('content', $this->getUserFolder($this->targetUser)->get('team/archive/transfer/a.txt')->getContent());
		$share = Server::get(IShareManager::class)->getShareById($incomingShare->getFullId(), $this->targetUser->getUID());
		$this->assertSame($this->targetUser->getUID(), $share->getSharedWith());
		$this->assertSame('/received/old/shared', $share->getTarget());
	}

	public function testRefusedTransferDoesNotCreateMissingFolders(): void {
		$this->createSourceFiles();
		$this->addOwnerlessMount('team');
		$this->getUserFolder($this->targetUser)->newFolder('team/transfer');

		try {
			$this->service->transfer($this->sourceUser, $this->targetUser, 'transfer', null, destinationPath: 'team', incomingSharesPath: 'received', createMissingFolders: true);
			$this->fail('Expected the transfer to be refused');
		} catch (TransferOwnershipException $e) {
			$this->assertSame('Destination path already contains "transfer"', $e->getMessage());
		}
		$this->assertFalse($this->getUserFolder($this->targetUser)->nodeExists('received'));
	}

	public function testGetMissingFolders(): void {
		$this->addOwnerlessMount('team');
		$this->getUserFolder($this->targetUser)->newFolder('received');

		$this->assertSame([], $this->service->getMissingFolders($this->targetUser, 'team', 'received'));
		$this->assertSame(['team/archive'], $this->service->getMissingFolders($this->targetUser, 'team/archive', 'received'));
		$this->assertSame(['team/archive', 'received/old'], $this->service->getMissingFolders($this->targetUser, 'team/archive', 'received/old'));
		$this->assertSame(['archive'], $this->service->getMissingFolders($this->targetUser, 'archive'));
	}

	public function testGetMissingFoldersRefusesIncomingSharesPathOutsideHome(): void {
		$this->addOwnerlessMount('team');

		$this->expectException(TransferOwnershipException::class);
		$this->expectExceptionMessage('Incoming shares path must be in the home folder of the destination user: team/received');
		$this->service->getMissingFolders($this->targetUser, 'team/archive', 'team/received');
	}

	public function testHomeDestinationIsInHome(): void {
		$this->getUserFolder($this->targetUser)->newFolder('archive');

		$this->assertTrue($this->service->isLocalDestination($this->targetUser, 'archive'));
	}

	private function createSourceFiles(): void {
		$this->loginAsUser($this->sourceUser->getUID());
		$sourceFolder = $this->getUserFolder($this->sourceUser);
		$sourceFolder->newFolder('transfer')->newFile('a.txt', 'content');
		$sourceFolder->newFile('top.txt', 'top');
	}

	/**
	 * Shares a folder of another user with the source user, at "/shared" in their home
	 */
	private function createIncomingShare(): IShare {
		$this->sharer = Server::get(IUserManager::class)->createUser(static::getUniqueID('transfer-sharer'), 'test');
		$shareManager = Server::get(IShareManager::class);
		$share = $shareManager->newShare()
			->setNode($this->getUserFolder($this->sharer)->newFolder('shared'))
			->setShareType(IShare::TYPE_USER)
			->setSharedWith($this->sourceUser->getUID())
			->setSharedBy($this->sharer->getUID())
			->setPermissions(Constants::PERMISSION_ALL);
		$share = $shareManager->createShare($share);
		$this->assertSame('/shared', $share->getTarget());
		return $share;
	}

	private function addOwnerlessMount(string $path): void {
		$this->addMount(new class(new Temporary(), '/' . $this->targetUser->getUID() . '/files/' . $path, mountProvider: self::class) extends MountPoint implements IShareOwnerlessMount {
		});
	}

	private function getUserFolder(IUser $user): Folder {
		return Server::get(IRootFolder::class)->getUserFolder($user->getUID());
	}

	/**
	 * Mounts a storage for the target user, as a mount provider would
	 */
	private function addMount(MountPoint $mount): void {
		Server::get(ISetupManager::class)->setupForUser($this->targetUser);
		Server::get(IMountManager::class)->addMount($mount);
		// reading the root puts it in the file cache, which registering the mount requires
		Server::get(IRootFolder::class)->get($mount->getMountPoint());
		Server::get(IUserMountCache::class)->registerMounts($this->targetUser, [$mount], [self::class]);
		$this->addedMounts[] = $mount->getMountPoint();
	}
}
