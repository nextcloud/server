<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Controller;

use OCA\Files\BackgroundJob\TransferOwnership as TransferOwnershipJob;
use OCA\Files\Controller\TransferOwnershipController;
use OCA\Files\Db\TransferOwnership;
use OCA\Files\Db\TransferOwnershipMapper;
use OCA\Files\Service\OwnershipTransferService;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Folder;
use OCP\Files\IHomeStorage;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Storage\IStorage;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager as NotificationManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class TransferOwnershipControllerTest extends TestCase {
	private const SOURCE_USER = 'transfer-source-audit';
	private const TARGET_USER = 'transfer-target-audit';

	private NotificationManager&MockObject $notificationManager;
	private IJobList&MockObject $jobList;
	private IUserManager&MockObject $userManager;
	private IRootFolder&MockObject $rootFolder;
	private IEventDispatcher&MockObject $eventDispatcher;
	private OwnershipTransferService&MockObject $transferService;
	/** Returned by OwnershipTransferService::getTransferRestriction */
	private false|string $transferRestriction = false;
	/** @var list<array{string, string}> The source and the recipient of each restriction check */
	private array $restrictionChecks = [];
	private TransferOwnershipMapper $mapper;
	private TransferOwnershipController $controller;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->notificationManager = $this->createMock(NotificationManager::class);
		$this->notificationManager->method('createNotification')
			->willReturnCallback(fn () => $this->createMock(INotification::class));
		$this->jobList = $this->createMock(IJobList::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->transferService = $this->createMock(OwnershipTransferService::class);
		$this->transferService->method('getTransferRestriction')
			->willReturnCallback(function (IUser $source, IUser $recipient): false|string {
				$this->restrictionChecks[] = [$source->getUID(), $recipient->getUID()];
				return $this->transferRestriction;
			});
		$this->mapper = Server::get(TransferOwnershipMapper::class);
		$this->resetDB();

		$this->controller = new TransferOwnershipController(
			'files',
			$this->createMock(IRequest::class),
			$this->notificationManager,
			$this->createMock(ITimeFactory::class),
			$this->jobList,
			$this->mapper,
			$this->userManager,
			$this->rootFolder,
			$this->eventDispatcher,
			$this->transferService,
		);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->resetDB();
		parent::tearDown();
	}

	private function resetDB(): void {
		$this->mapper->deleteBy(['sourceUser' => self::SOURCE_USER]);
	}

	private function createUser(string $uid, bool $enabled = true): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturn($enabled);
		return $user;
	}

	private function insertTransfer(): TransferOwnership {
		$transfer = new TransferOwnership();
		$transfer->sourceUser = self::SOURCE_USER;
		$transfer->targetUser = self::TARGET_USER;
		$transfer->fileId = 42;
		$transfer->nodeName = 'folder';
		return $this->mapper->insert($transfer);
	}

	private function expectAuditEvent(string $operation, string $message, callable $parameters): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool
				=> $event->getOperation() === $operation
				&& $event->getLogMessage() === $message
				&& $event->getParameters() === $parameters()));
	}

	/**
	 * Let the source user own the folder "/folder" in their home storage, and let both users exist
	 */
	private function setUpUsersAndFolder(IUser $source): void {
		$this->userManager->method('get')->willReturnMap([
			[self::SOURCE_USER, $source],
			[self::TARGET_USER, $this->createUser(self::TARGET_USER)],
		]);

		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->with(IHomeStorage::class)->willReturn(true);
		$node = $this->createMock(Folder::class);
		$node->method('getOwner')->willReturn($source);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('folder');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('/folder')->willReturn($node);
		$this->rootFolder->method('getUserFolder')->with(self::SOURCE_USER)->willReturn($userFolder);
	}

	private function assertSharingRestrictionsChecked(): void {
		$this->assertSame([[self::SOURCE_USER, self::TARGET_USER]], $this->restrictionChecks);
	}

	public function testTransferLogsRequest(): void {
		$source = $this->createUser(self::SOURCE_USER);
		$this->setUpUsersAndFolder($source);

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(function (CriticalActionPerformedEvent $event): bool {
				$parameters = $event->getParameters();
				$this->assertSame('files.ownership_transfer.requested', $event->getOperation());
				$this->assertSame('Ownership transfer "%s" from user "%s" to user "%s" was requested for "%s" (file ID "%s")', $event->getLogMessage());
				$this->assertSame(['transferId', 'sourceUser', 'targetUser', 'path', 'fileId'], array_keys($parameters));
				$this->assertSame(self::SOURCE_USER, $parameters['sourceUser']);
				$this->assertSame(self::TARGET_USER, $parameters['targetUser']);
				$this->assertSame('/folder', $parameters['path']);
				$this->assertSame(42, $parameters['fileId']);
				$this->assertSame(self::SOURCE_USER, $this->mapper->getById($parameters['transferId'])->sourceUser);
				return true;
			}));

		$response = $this->controller->transfer($source, self::TARGET_USER, '/folder');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSharingRestrictionsChecked();
	}

	public function testTransferRestrictedBySharingSettings(): void {
		$source = $this->createUser(self::SOURCE_USER);
		$this->setUpUsersAndFolder($source);
		$this->transferRestriction = 'Sharing is only allowed with group members';

		$this->notificationManager->expects($this->never())->method('notify');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		try {
			$this->controller->transfer($source, self::TARGET_USER, '/folder');
			$this->fail('The transfer was not refused');
		} catch (OCSForbiddenException $e) {
			$this->assertSame('Sharing is only allowed with group members', $e->getMessage());
		}
		$this->assertSharingRestrictionsChecked();
		$this->assertSame([], iterator_to_array($this->mapper->findBy(['sourceUser' => self::SOURCE_USER])));
	}

	public function testTransferForbiddenDoesNotLog(): void {
		$this->userManager->method('get')->willReturn(null);
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$response = $this->controller->transfer($this->createUser(self::SOURCE_USER), 'unknown', '/folder');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testAcceptLogsAcceptance(): void {
		$transfer = $this->insertTransfer();
		$this->setUpUsersAndFolder($this->createUser(self::SOURCE_USER));
		$this->jobList->expects($this->once())
			->method('add')
			->with(TransferOwnershipJob::class, ['id' => $transfer->id]);

		$this->expectAuditEvent(
			'files.ownership_transfer.accepted',
			'Ownership transfer "%s" from user "%s" to user "%s" was accepted',
			fn () => ['transferId' => $transfer->id, 'sourceUser' => self::SOURCE_USER, 'targetUser' => self::TARGET_USER],
		);

		$response = $this->controller->accept($this->createUser(self::TARGET_USER), $transfer->id);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSharingRestrictionsChecked();
	}

	public function testAcceptRestrictedBySharingSettings(): void {
		$transfer = $this->insertTransfer();
		$this->setUpUsersAndFolder($this->createUser(self::SOURCE_USER));
		$this->transferRestriction = 'Sharing is only allowed with group members';

		$this->jobList->expects($this->never())->method('add');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		try {
			$this->controller->accept($this->createUser(self::TARGET_USER), $transfer->id);
			$this->fail('The transfer was not refused');
		} catch (OCSForbiddenException $e) {
			$this->assertSame('Sharing is only allowed with group members', $e->getMessage());
		}
		$this->assertSharingRestrictionsChecked();
		// The request stays, so it can still be rejected
		$this->assertSame(self::SOURCE_USER, $this->mapper->getById($transfer->id)->sourceUser);
	}

	public function testAcceptFromDisabledUser(): void {
		$transfer = $this->insertTransfer();
		$this->setUpUsersAndFolder($this->createUser(self::SOURCE_USER, false));

		$this->jobList->expects($this->never())->method('add');
		$this->notificationManager->expects($this->never())->method('markProcessed');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$response = $this->controller->accept($this->createUser(self::TARGET_USER), $transfer->id);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		// The request stays, so it can be accepted once the user is enabled again
		$this->assertSame(self::SOURCE_USER, $this->mapper->getById($transfer->id)->sourceUser);
	}

	public function testAcceptFromDeletedUser(): void {
		$transfer = $this->insertTransfer();
		$this->userManager->method('get')->with(self::SOURCE_USER)->willReturn(null);

		$this->jobList->expects($this->never())->method('add');

		$response = $this->controller->accept($this->createUser(self::TARGET_USER), $transfer->id);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testAcceptByOtherUserDoesNotLog(): void {
		$transfer = $this->insertTransfer();
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$response = $this->controller->accept($this->createUser('someone-else'), $transfer->id);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testRejectLogsRejection(): void {
		$transfer = $this->insertTransfer();

		$this->expectAuditEvent(
			'files.ownership_transfer.rejected',
			'Ownership transfer "%s" from user "%s" to user "%s" was rejected',
			fn () => ['transferId' => $transfer->id, 'sourceUser' => self::SOURCE_USER, 'targetUser' => self::TARGET_USER],
		);

		$response = $this->controller->reject($this->createUser(self::TARGET_USER), $transfer->id);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}
}
