<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\User;

use OC\Accounts\AccountManager;
use OC\Core\Command\User\PurgeDisabledAccountProperties;
use OC\KnownUser\KnownUserService;
use OCP\Accounts\IAccountManager;
use OCP\Console\ExitCode;
use OCP\Console\IOutput;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class PurgeDisabledAccountPropertiesTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private AccountManager&MockObject $accountManager;
	private KnownUserService&MockObject $knownUserService;
	private IOutput&MockObject $output;
	private PurgeDisabledAccountProperties $command;
	/** @var list<string> */
	private array $messages = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->accountManager = $this->createMock(AccountManager::class);
		$this->knownUserService = $this->createMock(KnownUserService::class);
		$this->output = $this->createMock(IOutput::class);
		$this->output->method('writeln')
			->willReturnCallback(function (string $message): void {
				$this->messages[] = $message;
			});
		$this->command = new PurgeDisabledAccountProperties(
			$this->userManager,
			$this->accountManager,
			$this->knownUserService,
		);
	}

	public static function dataPurge(): array {
		return [
			'pronouns' => [IAccountManager::PROPERTY_PRONOUNS, false, false],
			'additional addresses' => [IAccountManager::COLLECTION_EMAIL, true, false],
			'phone' => [IAccountManager::PROPERTY_PHONE, false, true],
		];
	}

	#[DataProvider('dataPurge')]
	public function testPurge(string $disabled, bool $clearsPrimaryEmail, bool $clearsKnownUsers): void {
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$this->userManager->method('callForAllUsers')
			->willReturnCallback(function (\Closure $callback) use ($alice, $bob): void {
				$callback($alice);
				$callback($bob);
			});
		$this->accountManager->method('getDisabledProperties')->willReturn([$disabled]);
		$this->accountManager->method('purgeDisabledProperties')
			->willReturnCallback(fn (IUser $user): bool => $user === $alice);

		// Leftovers are also removed for users without a stored value
		$bob->expects($clearsPrimaryEmail ? $this->once() : $this->never())
			->method('setPrimaryEMailAddress')
			->with('');
		$knownUsersDeleted = [];
		$this->knownUserService->method('deleteByContactUserId')
			->willReturnCallback(function (string $uid) use (&$knownUsersDeleted): int {
				$knownUsersDeleted[] = $uid;
				return 0;
			});

		$this->assertSame(ExitCode::Success, ($this->command)($this->output));
		$this->assertSame($clearsKnownUsers ? ['alice', 'bob'] : [], $knownUsersDeleted);
		$this->assertContains('Purged account data of 1 user(s).', $this->messages);
	}

	public function testNothingDisabled(): void {
		$this->accountManager->method('getDisabledProperties')->willReturn([]);
		$this->userManager->expects($this->never())->method('callForAllUsers');

		$this->assertSame(ExitCode::Success, ($this->command)($this->output));
	}
}
