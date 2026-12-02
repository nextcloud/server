<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\User;

use OC\Core\Command\User\SyncAccountDataCommand;
use OC\User\Database;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\UserUpdatedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAvatar;
use OCP\IAvatarManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\UserInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Test\TestCase;

class SyncAccountDataCommandTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private IAccountManager&MockObject $accountManager;
	private IAvatarManager&MockObject $avatarManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	private InputInterface&MockObject $consoleInput;
	private OutputInterface&MockObject $consoleOutput;
	private SyncAccountDataCommand $command;
	/** @var list<callable> */
	private array $listeners = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->avatarManager = $this->createMock(IAvatarManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->consoleInput = $this->createMock(InputInterface::class);
		$this->consoleOutput = $this->createMock(OutputInterface::class);

		$this->consoleInput->method('getOption')
			->willReturnMap([
				['limit', '500'],
				['offset', '0'],
			]);
		$this->eventDispatcher->method('addListener')
			->willReturnCallback(function (string $eventName, callable $listener): void {
				$this->assertSame(UserUpdatedEvent::class, $eventName);
				$this->listeners[] = $listener;
			});
		$this->eventDispatcher->method('removeListener')
			->willReturnCallback(function (string $eventName, callable $listener): void {
				$this->listeners = array_values(array_filter($this->listeners, static fn (callable $l): bool => $l !== $listener));
			});

		$this->command = new SyncAccountDataCommand($this->userManager, $this->accountManager, $this->avatarManager, $this->eventDispatcher);
	}

	private function createUser(bool $backendProvidesDisplayName = true): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('alice');
		$user->method('getDisplayName')
			->willReturn('Alice Liddell');
		$user->method('getBackend')
			->willReturn($backendProvidesDisplayName ? $this->createMock(Database::class) : $this->createMock(UserInterface::class));
		$this->userManager->method('searchDisplayName')
			->with('', 500, 0)
			->willReturn([$user]);
		return $user;
	}

	/**
	 * updateAccount() only announces an update when the stored data changed.
	 */
	private function expectAccountUpdate(IUser $user, bool $storedDataChanged): void {
		$account = $this->createMock(IAccount::class);
		$this->accountManager->method('getAccount')
			->with($user)
			->willReturn($account);
		$this->accountManager->expects($this->once())
			->method('updateAccount')
			->with($account)
			->willReturnCallback(function () use ($user, $storedDataChanged): void {
				if ($storedDataChanged) {
					foreach ($this->listeners as $listener) {
						$listener(new UserUpdatedEvent($user, []));
					}
				}
			});
	}

	public function testResetsAvatarWhenAccountWasUpdated(): void {
		$user = $this->createUser();
		$this->expectAccountUpdate($user, true);

		$avatar = $this->createMock(IAvatar::class);
		$avatar->expects($this->once())
			->method('userChanged')
			->with('displayName', null, 'Alice Liddell');
		$this->avatarManager->expects($this->once())
			->method('getAvatar')
			->with('alice')
			->willReturn($avatar);
		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with('alice - account data updated');

		self::invokePrivate($this->command, 'execute', [$this->consoleInput, $this->consoleOutput]);
		$this->assertSame([], $this->listeners);
	}

	public function testKeepsAvatarWhenNothingChanged(): void {
		$user = $this->createUser();
		$this->expectAccountUpdate($user, false);

		$this->avatarManager->expects($this->never())
			->method('getAvatar');
		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with('alice - nothing to update');

		self::invokePrivate($this->command, 'execute', [$this->consoleInput, $this->consoleOutput]);
		$this->assertSame([], $this->listeners);
	}

	public function testIgnoresBackendWithoutDisplayNames(): void {
		$this->createUser(false);

		$this->accountManager->expects($this->never())
			->method('updateAccount');
		$this->avatarManager->expects($this->never())
			->method('getAvatar');
		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with('alice - nothing to update');

		self::invokePrivate($this->command, 'execute', [$this->consoleInput, $this->consoleOutput]);
	}
}
