<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\BackgroundJob;

use OCA\Files\BackgroundJob\TransferOwnership;
use OCA\Files\Db\TransferOwnership as Transfer;
use OCA\Files\Db\TransferOwnershipMapper;
use OCA\Files\Service\OwnershipTransferService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as NotificationManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class TransferOwnershipTest extends TestCase {
	private const SOURCE_USER = 'transfer-source-job';
	private const TARGET_USER = 'transfer-target-job';

	private IUserManager&MockObject $userManager;
	private OwnershipTransferService&MockObject $transferService;
	private NotificationManager&MockObject $notificationManager;
	private TransferOwnershipMapper $mapper;
	private TransferOwnership $job;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->transferService = $this->createMock(OwnershipTransferService::class);
		$this->notificationManager = $this->createMock(NotificationManager::class);
		$this->notificationManager->method('createNotification')
			->willReturnCallback(fn () => $this->createMock(INotification::class));
		$this->mapper = Server::get(TransferOwnershipMapper::class);
		$this->resetDB();

		$node = $this->createMock(Folder::class);
		$node->method('getPath')->willReturn('/' . self::SOURCE_USER . '/files/folder');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($node);
		$userFolder->method('getRelativePath')->willReturn('/folder');
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with(self::SOURCE_USER)->willReturn($userFolder);

		$this->job = new TransferOwnership(
			$this->createMock(ITimeFactory::class),
			$this->userManager,
			$this->transferService,
			$this->createMock(LoggerInterface::class),
			$this->notificationManager,
			$this->mapper,
			$rootFolder,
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

	private function setUpUsers(bool $sourceEnabled = true, bool $targetEnabled = true): array {
		$users = [];
		foreach ([self::SOURCE_USER => $sourceEnabled, self::TARGET_USER => $targetEnabled] as $uid => $enabled) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn($enabled);
			$users[] = [$uid, $user];
		}

		$this->userManager->method('get')->willReturnMap($users);
		return array_column($users, 1);
	}

	private function insertTransfer(): Transfer {
		$transfer = new Transfer();
		$transfer->sourceUser = self::SOURCE_USER;
		$transfer->targetUser = self::TARGET_USER;
		$transfer->fileId = 42;
		$transfer->nodeName = 'folder';
		return $this->mapper->insert($transfer);
	}

	public function testRunTransfers(): void {
		$transfer = $this->insertTransfer();
		[$source, $target] = $this->setUpUsers();

		$this->transferService->expects($this->once())
			->method('getTransferRestriction')
			->with($source, $target)
			->willReturn(false);
		$this->transferService->expects($this->once())
			->method('transfer')
			->with($source, $target, 'folder');

		self::invokePrivate($this->job, 'run', [['id' => $transfer->id]]);

		$this->expectException(DoesNotExistException::class);
		$this->mapper->getById($transfer->id);
	}

	public static function dataDisabledUsers(): array {
		return [
			'source disabled' => [false, true],
			'recipient disabled' => [true, false],
		];
	}

	#[DataProvider(methodName: 'dataDisabledUsers')]
	public function testRunDoesNotTransferWithDisabledUser(bool $sourceEnabled, bool $targetEnabled): void {
		$transfer = $this->insertTransfer();
		$this->setUpUsers($sourceEnabled, $targetEnabled);

		$this->transferService->method('getTransferRestriction')->willReturn(false);
		$this->transferService->expects($this->never())->method('transfer');
		// The source and the target user are told that the transfer failed
		$this->notificationManager->expects($this->exactly(2))->method('notify');

		self::invokePrivate($this->job, 'run', [['id' => $transfer->id]]);

		$this->assertSame(self::SOURCE_USER, $this->mapper->getById($transfer->id)->sourceUser);
	}

	public function testRunDoesNotTransferWhenRestricted(): void {
		$transfer = $this->insertTransfer();
		$this->setUpUsers();

		$this->transferService->method('getTransferRestriction')->willReturn('Sharing is only allowed with group members');
		$this->transferService->expects($this->never())->method('transfer');
		$this->notificationManager->expects($this->exactly(2))->method('notify');

		self::invokePrivate($this->job, 'run', [['id' => $transfer->id]]);

		$this->assertSame(self::SOURCE_USER, $this->mapper->getById($transfer->id)->sourceUser);
	}
}
