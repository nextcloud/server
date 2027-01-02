<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Notification;

use OCA\Files\BackgroundJob\TransferOwnership as TransferOwnershipJob;
use OCA\Files\Db\TransferOwnership;
use OCA\Files\Db\TransferOwnershipMapper;
use OCA\Files\Notification\Notifier;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class NotifierTest extends TestCase {
	private const SOURCE_USER = 'transfer-source-notifier';

	private IFactory&MockObject $l10nFactory;
	private IURLGenerator&MockObject $urlGenerator;
	private IUserManager&MockObject $userManager;
	private IJobList&MockObject $jobList;
	private IEventDispatcher&MockObject $eventDispatcher;
	private TransferOwnershipMapper $mapper;
	private Notifier $notifier;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$notificationManager = $this->createMock(IManager::class);
		$notificationManager->method('createNotification')
			->willReturnCallback(fn () => $this->createMock(INotification::class));
		$this->jobList = $this->createMock(IJobList::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->mapper = Server::get(TransferOwnershipMapper::class);
		$this->mapper->deleteBy(['sourceUser' => self::SOURCE_USER]);

		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->userManager = $this->createMock(IUserManager::class);

		$this->notifier = new Notifier(
			$this->l10nFactory,
			$this->urlGenerator,
			$this->mapper,
			$notificationManager,
			$this->userManager,
			$this->jobList,
			$this->createMock(ITimeFactory::class),
			$this->eventDispatcher,
		);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->mapper->deleteBy(['sourceUser' => self::SOURCE_USER]);
		parent::tearDown();
	}

	private function createRequestNotification(int $transferId): INotification&MockObject {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('files');
		$notification->method('getSubject')->willReturn('transferownershipRequest');
		$notification->method('getObjectId')->willReturn((string)$transferId);
		return $notification;
	}

	private function insertTransfer(): TransferOwnership {
		$transfer = new TransferOwnership();
		$transfer->sourceUser = self::SOURCE_USER;
		$transfer->targetUser = 'transfer-target-notifier';
		$transfer->fileId = 42;
		$transfer->nodeName = 'folder';
		return $this->mapper->insert($transfer);
	}

	public function testDismissRequestLogsRejection(): void {
		$transfer = $this->insertTransfer();
		$this->jobList->method('has')->with(TransferOwnershipJob::class, ['id' => $transfer->id])->willReturn(false);

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool
				=> $event->getOperation() === 'files.ownership_transfer.rejected'
				&& $event->getLogMessage() === 'Ownership transfer "%s" from user "%s" to user "%s" was rejected'
				&& $event->getParameters() === [
					'transferId' => $transfer->id,
					'sourceUser' => self::SOURCE_USER,
					'targetUser' => 'transfer-target-notifier',
				]));

		$this->notifier->dismissNotification($this->createRequestNotification($transfer->id));

		$this->expectException(DoesNotExistException::class);
		$this->mapper->getById($transfer->id);
	}

	public function testPrepareWithDeletedUserThrowsAlreadyProcessed(): void {
		$this->l10nFactory->method('get')->willReturn($this->createMock(IL10N::class));
		$this->urlGenerator->method('imagePath')->willReturn('/apps/files/img/folder-move.svg');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://example.com/folder-move.svg');
		$this->userManager->method('get')->with('deleted-user')->willReturn(null);

		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('files');
		$notification->method('getSubject')->willReturn('transferOwnershipDoneSource');
		$notification->method('getSubjectParameters')->willReturn([
			'sourceUser' => self::SOURCE_USER,
			'targetUser' => 'deleted-user',
			'nodeName' => 'folder',
		]);

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier->prepare($notification, 'en');
	}

	public function testDismissAcceptedRequestDoesNotLog(): void {
		$transfer = $this->insertTransfer();
		$this->jobList->method('has')->willReturn(true);
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->notifier->dismissNotification($this->createRequestNotification($transfer->id));
	}
}
