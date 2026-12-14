<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Core\Sharing\Recipient;

use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\ShareAccessContext;
use OC\Core\Sharing\Recipient\GroupShareRecipientType;
use OC\Group\Database;
use OC\Group\DisplayNameCache;
use OC\Sharing\SharingManager;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\ContactsManager;
use OCP\Contacts\IManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group(name: 'DB')]
final class GroupShareRecipientTypeTest extends TestCase {
	private IDBConnection $dbConnection;

	private ISharingManager $manager;

	private IUser $user1;

	private IGroup $group1;

	private IGroup $group2;

	private IGroup $group3;

	private GroupShareRecipientType $recipientType;

	private const array DISPLAY_NAMES = [
		'group1' => 'Group 1',
		'group2' => 'Group 2',
		'group3' => 'Group 3',
	];

	private function createUser(IUserManager $userManager, string $uid, string $password): IUser {
		$user = $userManager->createUser($uid, $password);
		$this->assertNotFalse($user);
		return $user;
	}

	private function createGroup(IGroupManager $groupManager, string $gid): IGroup {
		$group = $groupManager->createGroup($gid);
		$this->assertNotNull($group);
		$this->assertTrue($group->setDisplayName(self::DISPLAY_NAMES[$gid]));
		return $group;
	}

	#[\Override]
	public function setUp(): void {
		parent::setUp();

		$this->dbConnection = Server::get(IDBConnection::class);

		$this->manager = Server::get(ISharingManager::class);

		$userManager = Server::get(IUserManager::class);
		$this->user1 = $this->createUser($userManager, 'user1', 'password');

		$groupManager = Server::get(IGroupManager::class);
		$groupManager->clearBackends();
		$groupManager->addBackend(new Database());

		$this->group1 = $this->createGroup($groupManager, 'group1');
		$this->group2 = $this->createGroup($groupManager, 'group2');
		$this->group3 = $this->createGroup($groupManager, 'group3');

		$this->group1->addUser($this->user1);

		$this->recipientType = new GroupShareRecipientType(Server::get(IEventDispatcher::class), $this->dbConnection, $groupManager, $this->manager);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->user1->delete();
		$this->group1->delete();
		$this->group2->delete();
		$this->group3->delete();

		parent::tearDown();
	}

	public function testValidateRecipient(): void {
		$this->assertTrue($this->recipientType->validateRecipient('group1'));
		$this->assertFalse($this->recipientType->validateRecipient('invalid'));
	}

	public function testGetRecipientValues(): void {
		$this->assertEquals(['group1'], $this->recipientType->getRecipients($this->user1, null));
	}

	public function testGetRecipientDisplayName(): void {
		// Clear display name cache, because setting the display name on the group doesn't update it in the cache of the manager
		/** @var DisplayNameCache */
		$displayNameCache = self::invokePrivate(Server::get(IGroupManager::class), 'displayNameCache');
		$displayNameCache->clear();

		$this->assertEquals('Group 1', $this->recipientType->getRecipientDisplayName($this->group1->getGID(), null));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->group1->getGID(), 'https://example.com'));

		$cardDavBackend = Server::get(CardDavBackend::class);
		$contactsManager = Server::get(IManager::class);
		$addressBookId = $cardDavBackend->createAddressBook('principals/users/' . $this->user1->getUID(), 'Personal', []);
		Server::get(ContactsManager::class)->setupContactsProvider($contactsManager, $this->user1->getUID(), Server::get(IURLGenerator::class));

		$contactsManager->createOrUpdate(['CLOUD' => $this->group1->getGID() . '@https://example.com', 'FN' => 'Remote Group 1'], (string)$addressBookId);

		$this->assertEquals('Remote Group 1', $this->recipientType->getRecipientDisplayName($this->group1->getGID(), 'https://example.com'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->group2->getGID(), 'https://example.com'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->group1->getGID(), 'https://example.org'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->group1->getGID(), 'http://example.com'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->group1->getGID(), 'example.com'));

		$cardDavBackend->deleteAddressBook($addressBookId);
	}

	public function testSearchRecipients(): void {
		$accessContext = new ShareAccessContext(currentUser: $this->user1);
		self::loginAsUser($this->user1->getUID());

		$generateRecipient = static fn (IGroup $group): ShareRecipient => new ShareRecipient(
			GroupShareRecipientType::class,
			$group->getGID(),
			null,
		);

		$this->assertEquals(array_map($generateRecipient(...), [$this->group1, $this->group2, $this->group3]), $this->recipientType->searchRecipients($accessContext, 'group', 3, 0));
		$this->assertEquals(array_map($generateRecipient(...), [$this->group1]), $this->recipientType->searchRecipients($accessContext, 'group', 1, 0));
		$this->assertEquals(array_map($generateRecipient(...), [$this->group2, $this->group3]), $this->recipientType->searchRecipients($accessContext, 'group', 3, 1));
		$this->assertEquals(array_map($generateRecipient(...), [$this->group2]), $this->recipientType->searchRecipients($accessContext, 'group', 1, 1));

		$this->assertEquals(array_map($generateRecipient(...), [$this->group1]), $this->recipientType->searchRecipients($accessContext, 'group1', 1, 0));

		$this->assertEquals([new ShareRecipient(GroupShareRecipientType::class, 'example', 'example.com')], $this->recipientType->searchRecipients($accessContext, 'example@example.com', 1, 0));
		$this->assertEquals([new ShareRecipient(GroupShareRecipientType::class, 'example', 'https://example.com')], $this->recipientType->searchRecipients($accessContext, 'example@https://example.com', 1, 0));
	}

	public function testDelete(): void {
		$registry = Server::get(ISharingRegistry::class);
		$registry->clear();
		$registry->registerRecipientType($this->recipientType);

		$accessContext = new ShareAccessContext(currentUser: $this->user1);

		$this->dbConnection->beginTransaction();
		$share = $this->manager->createShare($accessContext);
		$this->manager->addShareRecipient($accessContext, $share, new ShareRecipient($this->recipientType::class, $this->group1->getGID(), null));
		$this->dbConnection->commit();

		$before = $this->manager->getTime();
		$this->group1->delete();
		$after = $this->manager->getTime();

		$this->dbConnection->beginTransaction();
		$share = $this->manager->getShare($accessContext, $share->id);
		$this->assertGreaterThanOrEqual(SharingManager::timeToMs($before), SharingManager::timeToMs($share->lastUpdated));
		$this->assertLessThanOrEqual(SharingManager::timeToMs($after), SharingManager::timeToMs($share->lastUpdated));
		$this->assertEquals([], $share->recipients);

		$this->manager->deleteShare($accessContext, $share);
		$this->dbConnection->commit();
		$registry->clear();
	}

	public function testHandleBeginTransactionFails(): void {
		$exception = new \RuntimeException('The transaction could not be started');
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('beginTransaction')
			->willThrowException($exception);
		$connection->expects($this->never())
			->method('rollBack');

		$recipientType = new GroupShareRecipientType(Server::get(IEventDispatcher::class), $connection, Server::get(IGroupManager::class), $this->manager);

		$this->expectExceptionObject($exception);
		$recipientType->handle(new BeforeGroupDeletedEvent($this->group1));
	}
}
