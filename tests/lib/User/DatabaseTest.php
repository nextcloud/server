<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User;

use NCU\User\Directory\IUserDirectory;
use OC\User\Database;
use OC\User\User;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\HintException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\Events\ValidatePasswordPolicyEvent;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * Class DatabaseTest
 */
#[Group('DB')]
class DatabaseTest extends Backend {
	/** @var array */
	private $users;

	/** @var Database */
	protected $backend;

	#[\Override]
	public function getUser() {
		$user = parent::getUser();
		$this->users[] = $user;
		return $user;
	}

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createInstanceWithMocks(Database::class, [
			IUserDirectory::class => Server::get(IUserDirectory::class),
		]);

		foreach ($this->backend->getUsers() as $user) {
			$this->backend->deleteUser($user);
		}
	}

	#[\Override]
	protected function tearDown(): void {
		if (!isset($this->users)) {
			return;
		}
		foreach ($this->users as $user) {
			$this->backend->deleteUser($user);
		}
		parent::tearDown();
	}

	public function testVerifyPasswordEvent(): void {
		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');

		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event): void {
					$this->assertInstanceOf(ValidatePasswordPolicyEvent::class, $event);
					/** @var ValidatePasswordPolicyEvent $event */
					$this->assertSame('newpass', $event->getPassword());
				}
			);

		$this->backend->setPassword($user, 'newpass');
		$this->assertSame($user, $this->backend->checkPassword($user, 'newpass'));
	}

	public function testVerifyPasswordEventFail(): void {
		$this->expectException(HintException::class);
		$this->expectExceptionMessage('password change failed');

		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');

		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event): void {
					$this->assertInstanceOf(ValidatePasswordPolicyEvent::class, $event);
					/** @var ValidatePasswordPolicyEvent $event */
					$this->assertSame('newpass', $event->getPassword());
					throw new HintException('password change failed', 'password change failed');
				}
			);

		$this->backend->setPassword($user, 'newpass');
		$this->assertSame($user, $this->backend->checkPassword($user, 'newpass'));
	}

	public function testGetDisplayLabel(): void {
		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');
		$this->assertSame('', $this->backend->getDisplayLabel($user));

		$this->backend->setDisplayName($user, 'Display Label');
		$this->assertSame('Display Label', $this->backend->getDisplayLabel($user));

		$this->assertSame('', $this->backend->getDisplayLabel($this->getUniqueID('missing_')));
	}

	public function testCreateUserInvalidatesCache(): void {
		$user1 = $this->getUniqueID('test_');
		$this->assertFalse($this->backend->userExists($user1));
		$this->backend->createUser($user1, 'pw');
		$this->assertTrue($this->backend->userExists($user1));
	}

	public function testDeleteUserInvalidatesCache(): void {
		$user1 = $this->getUniqueID('test_');
		$this->backend->createUser($user1, 'pw');
		$this->assertTrue($this->backend->userExists($user1));
		$this->backend->deleteUser($user1);
		$this->assertFalse($this->backend->userExists($user1));
		$this->backend->createUser($user1, 'pw2');
		$this->assertTrue($this->backend->userExists($user1));
	}

	#[\Override]
	public function testSearch(): void {
		parent::testSearch();

		$user1 = $this->getUser();
		$this->backend->createUser($user1, 'pass1');

		$user2 = $this->getUser();
		$this->backend->createUser($user2, 'pass1');

		$user1Obj = new User($user1, $this->backend, $this->createMock(IEventDispatcher::class));
		$user2Obj = new User($user2, $this->backend, $this->createMock(IEventDispatcher::class));
		$emailAddr1 = "$user1@nextcloud.com";
		$emailAddr2 = "$user2@nextcloud.com";

		$user1Obj->setDisplayName('User 1 Display');

		$result = $this->backend->getDisplayNames('display');
		$this->assertCount(1, $result);

		$result = $this->backend->getDisplayNames(strtoupper($user1));
		$this->assertCount(1, $result);

		$user1Obj->setEMailAddress($emailAddr1);
		$user2Obj->setEMailAddress($emailAddr2);

		$result = $this->backend->getUsers('@nextcloud.com');
		$this->assertCount(2, $result);

		$result = $this->backend->getDisplayNames('@nextcloud.com');
		$this->assertCount(2, $result);

		$result = $this->backend->getDisplayNames('@nextcloud.COM');
		$this->assertCount(2, $result);
	}

	public function testUserCount(): void {
		$base = $this->backend->countUsers() ?: 0;
		$users = $this->backend->getUsers();
		self::assertEquals($base, count($users));

		$user = $this->getUser();
		$this->backend->createUser($user, $user);
		self::assertEquals($base + 1, $this->backend->countUsers());
	}

	public function testEmailIsOnlyALoginName(): void {
		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');
		$email = "$user@nextcloud.com";

		$userObject = Server::get(IUserManager::class)->get($user) ?? $this->fail();
		$userObject->setSystemEMailAddress($email);

		try {
			// The email address can be used to log in ...
			$this->assertSame($user, $this->backend->checkPassword($email, 'pass1'));
			$this->assertFalse($this->backend->checkPassword($email, 'pass2'));
			$this->assertSame($user, $this->backend->getUserNameFromLoginName($email));
			$this->assertSame($user, $this->backend->getUserNameFromLoginName(strtoupper($user)));

			// ... but it is not a user id
			$this->assertFalse($this->backend->userExists($email));
			$this->assertFalse($this->backend->getHome($email));
			$this->assertTrue($this->backend->userExists($user));
		} finally {
			$userObject->setSystemEMailAddress('');
		}
		$this->assertFalse($this->backend->checkPassword($email, 'pass1'));
	}

	public function testEmailLoginAfterUserIdLookup(): void {
		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');
		$email = "$user@nextcloud.com";

		$userObject = Server::get(IUserManager::class)->get($user) ?? $this->fail();
		$userObject->setSystemEMailAddress($email);

		try {
			// Looking the email up as a user id must not poison the login lookup
			$this->assertFalse($this->backend->userExists($email));
			$this->assertSame($user, $this->backend->checkPassword($email, 'pass1'));
			$this->assertSame($user, $this->backend->getUserNameFromLoginName($email));
		} finally {
			$userObject->setSystemEMailAddress('');
		}
	}

	public function testUserOfAnotherBackendIsIgnored(): void {
		$user = $this->getUniqueID('test_');
		$directory = Server::get(IUserDirectory::class);
		$entry = $directory->assign('other', 'external-' . $user, $user);

		try {
			$this->assertFalse($this->backend->userExists($user));
			$this->assertFalse($this->backend->createUser($user, 'pass1'));
			$this->assertFalse($this->backend->checkPassword($user, 'pass1'));
			$this->assertFalse($this->backend->deleteUser($user));
			$this->assertNotContains($user, $this->backend->getUsers($user));
		} finally {
			$directory->unassign($entry->getBackendId(), $entry);
		}
	}

	public function testUserIdLookupIsCaseInsensitive(): void {
		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');

		$this->assertTrue($this->backend->userExists(strtoupper($user)));
		$this->assertSame($user, $this->backend->getRealUID(strtoupper($user)));
		$this->assertSame($user, $this->backend->checkPassword(strtoupper($user), 'pass1'));
		$this->assertFalse($this->backend->createUser(strtoupper($user), 'pass1'));
	}

	public function testSearchKnownUsersByDisplayName(): void {
		$searcher = $this->getUniqueID('searcher_');
		$known = $this->getUser();
		$unknown = $this->getUser();
		$this->backend->createUser($known, 'pass1');
		$this->backend->createUser($unknown, 'pass1');
		$this->backend->setDisplayName($known, 'Known Person');
		$this->backend->setDisplayName($unknown, 'Unknown Person');

		$connection = Server::get(IDBConnection::class);
		$qb = $connection->getQueryBuilder();
		$qb->insert('known_users')
			->values([
				'known_to' => $qb->createNamedParameter($searcher),
				'known_user' => $qb->createNamedParameter($known),
			])
			->executeStatement();

		try {
			$this->assertSame([$known => 'Known Person'], $this->backend->searchKnownUsersByDisplayName($searcher, 'person'));
		} finally {
			$qb = $connection->getQueryBuilder();
			$qb->delete('known_users')
				->where($qb->expr()->eq('known_to', $qb->createNamedParameter($searcher)))
				->executeStatement();
		}
	}

	public function testLoginWithChangedIdentifier(): void {
		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');
		$directory = Server::get(IUserDirectory::class);
		$directory->setIdentifier(Database::BACKEND_ID, $directory->getByLegacyUid($user), 'renamed_' . $user);

		$this->assertSame($user, $this->backend->checkPassword('RENAMED_' . $user, 'pass1'));
		$this->assertSame($user, $this->backend->getUserNameFromLoginName('renamed_' . $user));
		$this->assertFalse($this->backend->checkPassword($user, 'pass1'));
		$this->assertTrue($this->backend->userExists($user));
		$this->assertFalse($this->backend->userExists('renamed_' . $user));
		$this->assertFalse($this->backend->createUser('renamed_' . $user, 'pass1'));
	}

	public function testCustomHome(): void {
		$user = $this->getUser();
		$this->backend->createUser($user, 'pass1');
		$dataDirectory = Server::get(IConfig::class)->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		$this->assertSame($dataDirectory . '/' . $user, $this->backend->getHome($user));

		$directory = Server::get(IUserDirectory::class);
		$directory->setHome(Database::BACKEND_ID, $directory->getByLegacyUid($user), '/srv/homes/' . $user);
		$this->assertSame('/srv/homes/' . $user, $this->backend->getHome($user));
	}
}
