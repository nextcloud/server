<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User\Directory\Listener;

use NCU\User\Directory\AccountStatus;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OC\User\Directory\DirectoryEntryRepository;
use OC\User\Directory\Listener\UserPreferenceListener;
use OCP\Config\IUserConfig;
use OCP\IDBConnection;
use OCP\Server;
use OCP\User\Events\UserConfigChangedEvent;
use OCP\User\Events\UserConfigDeletedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class UserPreferenceListenerTest extends TestCase {
	private const string BACKEND = 'test_preference_backend';

	private IUserDirectory $directory;

	private IUserConfig $userConfig;

	/** @var list<IDirectoryEntry> */
	private array $entries = [];

	/** @var list<string> */
	private array $outsiders = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->directory = Server::get(IUserDirectory::class);
		$this->userConfig = Server::get(IUserConfig::class);
	}

	#[\Override]
	protected function tearDown(): void {
		foreach ($this->entries as $entry) {
			$this->userConfig->deleteAllUserConfig($entry->getLegacyUid());
			$this->directory->unassign($entry);
		}
		foreach ($this->outsiders as $uid) {
			$this->userConfig->deleteAllUserConfig($uid);
		}
		parent::tearDown();
	}

	private function assign(string $uid): IDirectoryEntry {
		$entry = $this->directory->assign(self::BACKEND, $uid, $uid);
		$this->entries[] = $entry;
		return $entry;
	}

	/**
	 * @return list<string>
	 */
	private function findUids(string $email): array {
		return array_map(static fn (IDirectoryEntry $entry): string => $entry->getLegacyUid(), $this->directory->getByEmail(self::BACKEND, $email));
	}

	public function testEmailFollowsPreference(): void {
		$uid = $this->getUniqueID('email_');
		$this->assign($uid);
		$email = $uid . '@example.com';

		$this->userConfig->setValueString($uid, 'settings', 'email', strtoupper($email));
		$this->assertSame([$uid], $this->findUids($email));

		$this->userConfig->setValueString($uid, 'settings', 'email', 'other-' . $email);
		$this->assertSame([], $this->findUids($email));
		$this->assertSame([$uid], $this->findUids('OTHER-' . $email));

		$this->userConfig->deleteUserConfig($uid, 'settings', 'email');
		$this->assertSame([], $this->findUids('other-' . $email));
	}

	private function getStatus(string $uid): AccountStatus {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('status')
			->from('user_directory')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$result = $qb->executeQuery();
		$status = AccountStatus::from((int)$result->fetchOne());
		$result->closeCursor();
		return $status;
	}

	public function testEnabledFollowsPreference(): void {
		$uid = $this->getUniqueID('enabled_');
		$this->assign($uid);
		$this->assertSame(AccountStatus::Enabled, $this->getStatus($uid));

		$this->userConfig->setValueBool($uid, 'core', 'enabled', false);
		$this->assertSame(AccountStatus::Disabled, $this->getStatus($uid));

		$this->userConfig->deleteUserConfig($uid, 'core', 'enabled');
		$this->assertSame(AccountStatus::Enabled, $this->getStatus($uid));
	}

	public function testDeletingAllUserValuesResetsColumns(): void {
		$uid = $this->getUniqueID('email_');
		$this->assign($uid);
		$email = $uid . '@example.com';

		$this->userConfig->setValueString($uid, 'settings', 'email', $email);
		$this->userConfig->setValueBool($uid, 'core', 'enabled', false);
		$this->userConfig->deleteAllUserConfig($uid);
		$this->assertSame([], $this->findUids($email));
		$this->assertSame(AccountStatus::Enabled, $this->getStatus($uid));

		$this->userConfig->setValueString($uid, 'settings', 'email', $email);
		$this->userConfig->deleteUserConfig($uid, 'settings', 'other');
		$this->assertSame([$uid], $this->findUids($email));
	}

	public function testExistingPreferencesAreCopiedOnAssign(): void {
		$uid = $this->getUniqueID('email_');
		$email = $uid . '@example.com';
		$this->outsiders[] = $uid;
		$this->userConfig->setValueString($uid, 'settings', 'email', $email);
		$this->userConfig->setValueBool($uid, 'core', 'enabled', false);

		$this->assign($uid);

		$this->assertSame([$uid], $this->findUids($email));
		$this->assertSame(AccountStatus::Disabled, $this->getStatus($uid));
	}

	public function testOtherPreferencesAndUsersAreIgnored(): void {
		$uid = $this->getUniqueID('email_');
		$this->assign($uid);
		$outsider = $this->getUniqueID('outsider_');
		$this->outsiders[] = $outsider;

		$this->userConfig->setValueString($outsider, 'settings', 'email', $outsider . '@example.com');
		$this->userConfig->setValueString($uid, 'settings', 'other', $uid . '@example.com');

		$this->assertSame([], $this->findUids($outsider . '@example.com'));
		$this->assertSame([], $this->findUids($uid . '@example.com'));
	}

	/**
	 * @return array<string, array{UserConfigDeletedEvent, string|null|false, string|null|false}>
	 */
	public static function dataDeletedEvents(): array {
		// [event, uid whose email is cleared, uid whose status is reset], with null for all users and false for none
		return [
			'email of a user' => [new UserConfigDeletedEvent('alice', 'settings', 'email'), 'alice', false],
			'enabled of a user' => [new UserConfigDeletedEvent('alice', 'core', 'enabled'), false, 'alice'],
			'all values of a user' => [new UserConfigDeletedEvent('alice', null, null), 'alice', 'alice'],
			'email of all users' => [new UserConfigDeletedEvent(null, 'settings', 'email'), null, false],
			'settings app of all users' => [new UserConfigDeletedEvent(null, 'settings', null), null, false],
			'core app of all users' => [new UserConfigDeletedEvent(null, 'core', null), false, null],
			'other key' => [new UserConfigDeletedEvent('alice', 'settings', 'other'), false, false],
			'other app' => [new UserConfigDeletedEvent(null, 'files', null), false, false],
		];
	}

	#[DataProvider('dataDeletedEvents')]
	public function testDeletedEvents(UserConfigDeletedEvent $event, string|null|false $emailUid, string|null|false $statusUid): void {
		$repository = $this->createMock(DirectoryEntryRepository::class);
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('tableExists')->with('user_directory')->willReturn(true);

		if ($emailUid === false) {
			$repository->expects($this->never())->method('updateEmail');
		} else {
			$repository->expects($this->once())->method('updateEmail')->with($emailUid, null);
		}
		if ($statusUid === false) {
			$repository->expects($this->never())->method('updateStatus');
		} else {
			$repository->expects($this->once())->method('updateStatus')->with($statusUid, AccountStatus::Enabled);
		}

		(new UserPreferenceListener($repository, $connection))->handle($event);
	}

	/**
	 * @return list<array{string, AccountStatus}>
	 */
	public static function dataEnabledValues(): array {
		return [
			['true', AccountStatus::Enabled],
			['1', AccountStatus::Enabled],
			['yes', AccountStatus::Enabled],
			['false', AccountStatus::Disabled],
			['0', AccountStatus::Disabled],
			['NO', AccountStatus::Disabled],
			['off', AccountStatus::Disabled],
		];
	}

	#[DataProvider('dataEnabledValues')]
	public function testEnabledValues(string $value, AccountStatus $status): void {
		$repository = $this->createMock(DirectoryEntryRepository::class);
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('tableExists')->willReturn(true);
		$repository->expects($this->once())->method('updateStatus')->with('alice', $status);

		(new UserPreferenceListener($repository, $connection))->handle(new UserConfigChangedEvent('alice', 'core', 'enabled', $value));
	}

	public function testIgnoredWithoutDirectoryTable(): void {
		$repository = $this->createMock(DirectoryEntryRepository::class);
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('tableExists')->willReturn(false);
		$repository->expects($this->never())->method('updateEmail');
		$repository->expects($this->never())->method('updateStatus');

		$listener = new UserPreferenceListener($repository, $connection);
		$listener->handle(new UserConfigChangedEvent('alice', 'settings', 'email', 'alice@example.com'));
		$listener->handle(new UserConfigChangedEvent('alice', 'core', 'enabled', 'false'));
		$listener->handle(new UserConfigDeletedEvent('alice', null, null));
	}
}
