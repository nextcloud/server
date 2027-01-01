<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\BackgroundJob;

use OCA\Files\BackgroundJob\TransferOwnership as TransferOwnershipJob;
use OCA\Files\Db\TransferOwnership;
use OCA\Files\Db\TransferOwnershipMapper;
use OCA\Files\Exception\PartialOwnershipTransferException;
use OCA\Files\Service\OwnershipTransferService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class TransferOwnershipTest extends TestCase {
	public function testPartialTransferNotifiesBothUsersAndRemovesRequest(): void {
		$transfer = new TransferOwnership();
		$transfer->sourceUser = $this->getUniqueID('transfer-source');
		$transfer->targetUser = $this->getUniqueID('transfer-target');
		$transfer->fileId = 42;
		$transfer->nodeName = 'folder';
		$mapper = Server::get(TransferOwnershipMapper::class);
		$transfer = $mapper->insert($transfer);

		try {
			$userManager = $this->createMock(IUserManager::class);
			$userManager->method('get')->willReturn($this->createStub(IUser::class));
			$node = $this->createStub(Node::class);
			$node->method('getPath')->willReturn('/' . $transfer->sourceUser . '/files/folder');
			$folder = $this->createStub(IUserFolder::class);
			$folder->method('getFirstNodeById')->willReturn($node);
			$folder->method('getRelativePath')->willReturn('/folder');
			$rootFolder = $this->createStub(IRootFolder::class);
			$rootFolder->method('getUserFolder')->willReturn($folder);

			$service = $this->createMock(OwnershipTransferService::class);
			$service->expects($this->once())->method('transfer')->willThrowException(
				new PartialOwnershipTransferException(
					'/' . $transfer->targetUser . '/files/Transferred folder/folder',
					['Share 42: update failed'],
				),
			);
			$seen = [];
			$notifications = $this->createMock(IManager::class);
			$notificationFactory = Server::get(IManager::class);
			$notifications->method('createNotification')->willReturnCallback($notificationFactory->createNotification(...));
			$notifications->expects($this->exactly(2))->method('notify')->willReturnCallback(
				function (INotification $notification) use (&$seen, $transfer): void {
					$this->assertSame('transferOwnershipPartial', $notification->getSubject());
					$this->assertSame([
						'targetUser' => $transfer->targetUser,
						'destinationPath' => 'Transferred folder/folder',
					], $notification->getSubjectParameters());
					$seen[] = $notification->getUser();
				},
			);
			$job = new TransferOwnershipJob(
				Server::get(ITimeFactory::class),
				$userManager,
				$service,
				$this->createMock(LoggerInterface::class),
				$notifications,
				$mapper,
				$rootFolder,
			);

			$this->invokePrivate($job, 'run', [['id' => $transfer->id]]);

			$this->assertSame([$transfer->sourceUser, $transfer->targetUser], $seen);
			$this->expectException(DoesNotExistException::class);
			$mapper->getById($transfer->id);
		} finally {
			$mapper->deleteBy(['id' => $transfer->id]);
		}
	}
}
