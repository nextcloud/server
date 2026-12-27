<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Trashbin\Tests\Command;

use OC\Files\SetupManager;
use OCA\Files_Trashbin\Command\CleanUp;
use OCA\Files_Trashbin\Db\TrashMetadataMapper;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Test\TestCase;

class CleanUpTest extends TestCase {
	protected IUserManager&MockObject $userManager;
	protected IRootFolder&MockObject $rootFolder;
	protected TrashMetadataMapper&MockObject $metadataMapper;
	protected CleanUp $cleanup;
	protected IUser&MockObject $user0;
	protected SetupManager&MockObject $setupManager;

	protected function setUp(): void {
		parent::setUp();

		$this->user0 = $this->createMock(IUser::class);
		$this->user0->method('getUID')->willReturn('user0');

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->metadataMapper = $this->createMock(TrashMetadataMapper::class);
		$this->setupManager = $this->createMock(SetupManager::class);

		$this->cleanup = new CleanUp($this->rootFolder, $this->userManager, $this->metadataMapper, $this->setupManager);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestRemoveDeletedFiles')]
	public function testRemoveDeletedFiles(bool $nodeExists): void {
		$this->rootFolder
			->method('nodeExists')
			->with('/' . $this->user0->getUID() . '/files_trashbin')
			->willReturn(false);
		if ($nodeExists) {
			$trash = $this->createMock(Folder::class);
			$trash->expects($this->once())->method('delete');
			$this->rootFolder
				->method('get')
				->with('/' . $this->user0->getUID() . '/files_trashbin')
				->willReturn($trash);
			$this->metadataMapper->expects($this->once())
				->method('deleteForUser')
				->with('user0');
		} else {
			$this->rootFolder
				->method('get')
				->with('/' . $this->user0->getUID() . '/files_trashbin')
				->willThrowException(new NotFoundException());
			$this->metadataMapper->expects($this->never())->method('deleteForUser');
		}
		self::invokePrivate($this->cleanup, 'removeDeletedFiles', [$this->user0, new NullOutput(), false]);
	}

	public static function dataTestRemoveDeletedFiles(): array {
		return [
			[true],
			[false]
		];
	}

	/**
	 * test remove deleted files from users given as parameter
	 */
	public function testExecuteDeleteListOfUsers(): void {
		$userIds = ['user1', 'user2', 'user3'];
		$instance = $this->getMockBuilder(CleanUp::class)
			->onlyMethods(['removeDeletedFiles'])
			->setConstructorArgs([$this->rootFolder, $this->userManager, $this->metadataMapper, $this->setupManager])
			->getMock();
		$instance->expects($this->exactly(count($userIds)))
			->method('removeDeletedFiles')
			->willReturnCallback(function (IUser $user) use ($userIds): void {
				$this->assertTrue(in_array($user->getUID(), $userIds));
			});
		$this->userManager->expects($this->exactly(count($userIds)))
			->method('get')->willReturnCallback(function (string $userId): IUser {
				$user = $this->createMock(IUser::class);
				$user->method('getUID')->willReturn($userId);
				return $user;
			});
		$inputInterface = $this->createMock(\Symfony\Component\Console\Input\InputInterface::class);
		$inputInterface->method('getArgument')
			->with('user_id')
			->willReturn($userIds);
		$inputInterface->method('getOption')
			->willReturnMap([
				['all-users', false],
				['verbose', false],
			]);
		$outputInterface = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		self::invokePrivate($instance, 'execute', [$inputInterface, $outputInterface]);
	}

	/**
	 * test remove deleted files of all users
	 */
	public function testExecuteAllUsers(): void {
		$userIds = [];
		$backendUsers = ['user1', 'user2'];
		$instance = $this->getMockBuilder(CleanUp::class)
			->onlyMethods(['removeDeletedFiles'])
			->setConstructorArgs([$this->rootFolder, $this->userManager, $this->metadataMapper, $this->setupManager])
			->getMock();
		$backend = $this->createMock(UserInterface::class);
		$backend->method('getUsers')
			->with('', 500, 0)
			->willReturn($backendUsers);
		$instance->expects($this->exactly(count($backendUsers)))
			->method('removeDeletedFiles')
			->willReturnCallback(function (IUser $user) use ($backendUsers): void {
				$this->assertTrue(in_array($user->getUID(), $backendUsers));
			});
		$inputInterface = $this->createMock(InputInterface::class);
		$inputInterface->method('getArgument')
			->with('user_id')
			->willReturn($userIds);
		$inputInterface->method('getOption')
			->willReturnMap([
				['all-users', true],
				['verbose', false],
			]);
		$outputInterface = $this->createMock(OutputInterface::class);
		$this->userManager
			->method('getBackends')
			->willReturn([$backend]);
		self::invokePrivate($instance, 'execute', [$inputInterface, $outputInterface]);
	}

	public function testExecuteNoUsersAndNoAllUsers(): void {
		$inputInterface = $this->createMock(InputInterface::class);
		$inputInterface->method('getArgument')
			->with('user_id')
			->willReturn([]);
		$inputInterface->method('getOption')
			->willReturnMap([
				['all-users', false],
				['verbose', false],
			]);
		$outputInterface = $this->createMock(OutputInterface::class);

		$this->expectException(InvalidOptionException::class);
		$this->expectExceptionMessage('Either specify a user_id or --all-users');

		self::invokePrivate($this->cleanup, 'execute', [$inputInterface, $outputInterface]);
	}

	public function testExecuteUsersAndAllUsers(): void {
		$inputInterface = $this->createMock(InputInterface::class);
		$inputInterface->method('getArgument')
			->with('user_id')
			->willReturn(['user1', 'user2']);
		$inputInterface->method('getOption')
			->willReturnMap([
				['all-users', true],
				['verbose', false],
			]);
		$outputInterface = $this->createMock(OutputInterface::class);

		$this->expectException(InvalidOptionException::class);
		$this->expectExceptionMessage('Either specify a user_id or --all-users');

		self::invokePrivate($this->cleanup, 'execute', [$inputInterface, $outputInterface]);
	}
}
