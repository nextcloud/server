<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Core\Sharing\Recipient;

use NCU\Sharing\Icon\ShareIconURL;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\ShareAccessContext;
use OC\Core\Sharing\Recipient\UserShareRecipientType;
use OC\Sharing\SharingManager;
use OC\User\Database;
use OC\User\LazyUser;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\ContactsManager;
use OCA\DAV\CardDAV\SyncService;
use OCP\Contacts\IManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Interaction\Receivers\RemoteUserReceiver;
use OCP\Interaction\Receivers\UserReceiver;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group(name: 'DB')]
final class UserShareRecipientTypeTest extends TestCase {
	private IDBConnection $dbConnection;

	private ISharingManager $manager;

	private IUser $user1;

	private IUser $user2;

	private IUser $user3;

	private IUser $user4;

	private UserShareRecipientType $recipientType;

	private const array DISPLAY_NAMES = [
		'user1' => 'User 1',
		'user2' => 'User 2',
		'user3' => 'User 3',
		'user4' => 'User 4',
	];

	private function createUser(IUserManager $userManager, string $uid, string $password): IUser {
		$user = $userManager->createUser($uid, $password);
		$this->assertNotFalse($user);
		$this->assertTrue($user->setDisplayName(self::DISPLAY_NAMES[$uid]));
		$user->setSystemEMailAddress($uid . '@example.com');
		return $user;
	}

	#[\Override]
	public function setUp(): void {
		parent::setUp();

		$this->dbConnection = Server::get(IDBConnection::class);

		$this->manager = Server::get(ISharingManager::class);

		$userManager = Server::get(IUserManager::class);
		$userManager->clearBackends();
		$userManager->registerBackend(new Database());

		$this->user1 = $this->createUser($userManager, 'user1', 'password');
		$this->user2 = $this->createUser($userManager, 'user2', 'password');
		$this->user3 = $this->createUser($userManager, 'user3', 'password');
		$this->user4 = $this->createUser($userManager, 'user4', 'password');

		// Remove system address book cards of users from other tests, they would fill up the paginated contact searches
		Server::get(SyncService::class)->syncInstance();

		$this->recipientType = new UserShareRecipientType(Server::get(IEventDispatcher::class), $this->dbConnection, $userManager, $this->manager);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->user1->delete();
		$this->user2->delete();
		$this->user3->delete();
		$this->user4->delete();

		parent::tearDown();
	}

	public function testValidateRecipient(): void {
		$this->assertTrue($this->recipientType->validateRecipient('user1', null));
		$this->assertFalse($this->recipientType->validateRecipient('invalid', null));
	}

	/**
	 * @return list<array{non-empty-string, non-empty-string, bool}>
	 */
	public static function dataValidateRemoteRecipient(): array {
		return [
			['unknown', 'https://example.com', true],
			['unknown', 'example.com', true],
			['user1', 'example.com', true],
			['unknown/x', 'example.com', false],
			['unknown:x', 'example.com', false],
			['unknown', '@', false],
			['unknown', 'localhost', false],
			['unknown', 'https://localhost', false],
			['unknown', 'http://localhost', false],
			['unknown', 'LOCALHOST', false],
			['unknown', 'localhost/', false],
		];
	}

	#[DataProvider(methodName: 'dataValidateRemoteRecipient')]
	public function testValidateRemoteRecipient(string $recipient, string $instance, bool $expected): void {
		/** @psalm-suppress ArgumentTypeCoercion */
		$this->assertSame($expected, $this->recipientType->validateRecipient($recipient, $instance));
	}

	public function testGetRecipientInteractionReceiver(): void {
		$receiver = $this->recipientType->getRecipientInteractionReceiver('user1', null);
		$this->assertInstanceOf(UserReceiver::class, $receiver);
		$this->assertSame('user1', $receiver->getID());

		$receiver = $this->recipientType->getRecipientInteractionReceiver('user1', 'example.com');
		$this->assertInstanceOf(RemoteUserReceiver::class, $receiver);
		$this->assertSame('user1@example.com', $receiver->getID());
	}

	public function testGetRecipients(): void {
		$this->assertEquals([$this->user1->getUID()], $this->recipientType->getRecipients($this->user1, null));
	}

	public function testGetUsers(): void {
		/** @psalm-suppress ArgumentTypeCoercion, MixedReturnStatement */
		$this->assertEquals([$this->user1], array_map(fn (LazyUser $user): IUser => $this->invokePrivate($user, 'getUser'), $this->recipientType->getUsers($this->user1->getUID())));
	}

	public function testGetRecipientDisplayName(): void {
		$this->assertEquals('User 1', $this->recipientType->getRecipientDisplayName($this->user1->getUID(), null));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->user1->getUID(), 'https://example.com'));

		$cardDavBackend = Server::get(CardDavBackend::class);
		$contactsManager = Server::get(IManager::class);
		$addressBookId = $cardDavBackend->createAddressBook('principals/users/' . $this->user1->getUID(), 'Personal', []);
		Server::get(ContactsManager::class)->setupContactsProvider($contactsManager, $this->user1->getUID(), Server::get(IURLGenerator::class));

		$contactsManager->createOrUpdate(['CLOUD' => $this->user1->getUID() . '@https://example.com', 'FN' => 'Remote User 1'], (string)$addressBookId);

		$this->assertEquals('Remote User 1', $this->recipientType->getRecipientDisplayName($this->user1->getUID(), 'https://example.com'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->user2->getUID(), 'https://example.com'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->user1->getUID(), 'https://example.org'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->user1->getUID(), 'http://example.com'));
		$this->assertNull($this->recipientType->getRecipientDisplayName($this->user1->getUID(), 'example.com'));

		$cardDavBackend->deleteAddressBook($addressBookId);
	}

	public function testGetRecipientIcon(): void {
		$this->assertEquals(new ShareIconURL('http://localhost/index.php/avatar/user1/64', 'http://localhost/index.php/avatar/user1/64/dark'), $this->recipientType->getRecipientIcon($this->user1->getUID(), null));
		$this->assertEquals(new ShareIconURL('http://localhost/index.php/avatar/user1@https%253A%2F%2Fexample.com/64', 'http://localhost/index.php/avatar/user1@https%253A%2F%2Fexample.com/64/dark'), $this->recipientType->getRecipientIcon($this->user1->getUID(), 'https://example.com'));
	}

	public function testSearchRecipients(): void {
		if (in_array(Server::get(IDBConnection::class)->getDatabaseProvider(), [IDBConnection::PLATFORM_POSTGRES, IDBConnection::PLATFORM_ORACLE], true)) {
			$this->markTestSkipped('PostgreSQL and Oracle have unstable test results');
		}

		$accessContext = new ShareAccessContext(currentUser: $this->user1);
		self::loginAsUser($this->user1->getUID());

		$generateRecipient = static fn (IUser $user): ShareRecipient => new ShareRecipient(
			UserShareRecipientType::class,
			$user->getUID(),
			null,
		);

		// The UserPlugin already removes the current user (user1 here), leading to one result less than requested.
		// This is an issue of the Collaborators API and can't be easily fixed.
		// If the following tests fail, because different numbers of results are returned: congratulations, you fixed the problem!

		$this->assertEquals(array_map($generateRecipient(...), [$this->user2, $this->user3, $this->user4]), $this->recipientType->searchRecipients($accessContext, 'user', 3, 0));
		$this->assertEquals(array_map($generateRecipient(...), [$this->user2, $this->user3, $this->user4]), $this->recipientType->searchRecipients($accessContext, 'user', 4, 0));
		// Wrong: Offset not applied correctly
		$this->assertEquals(array_map($generateRecipient(...), [$this->user2, $this->user3, $this->user4]), $this->recipientType->searchRecipients($accessContext, 'user', 4, 1));
		$this->assertEquals(array_map($generateRecipient(...), [$this->user3, $this->user4]), $this->recipientType->searchRecipients($accessContext, 'user', 4, 2));

		$this->assertEquals(array_map($generateRecipient(...), [$this->user2]), $this->recipientType->searchRecipients($accessContext, 'user', 1, 0));
		$this->assertEquals(array_map($generateRecipient(...), [$this->user2, $this->user3]), $this->recipientType->searchRecipients($accessContext, 'user', 2, 0));
		$this->assertEquals(array_map($generateRecipient(...), [$this->user2, $this->user3]), $this->recipientType->searchRecipients($accessContext, 'user', 2, 1));
		$this->assertEquals(array_map($generateRecipient(...), [$this->user3, $this->user4]), $this->recipientType->searchRecipients($accessContext, 'user', 2, 2));
		$this->assertEquals(array_map($generateRecipient(...), [$this->user4]), $this->recipientType->searchRecipients($accessContext, 'user', 2, 3));

		$this->assertEquals(array_map($generateRecipient(...), [$this->user2]), $this->recipientType->searchRecipients($accessContext, 'user2', 2, 0));
		$this->assertEquals(array_map($generateRecipient(...), [$this->user2]), $this->recipientType->searchRecipients($accessContext, 'user2@example.com', 2, 0));

		$this->assertEquals([new ShareRecipient(UserShareRecipientType::class, 'example', 'example.com')], $this->recipientType->searchRecipients($accessContext, 'example@example.com', 1, 0));
		$this->assertEquals([new ShareRecipient(UserShareRecipientType::class, 'example', 'https://example.com')], $this->recipientType->searchRecipients($accessContext, 'example@https://example.com', 1, 0));
	}

	public function testDelete(): void {
		$registry = Server::get(ISharingRegistry::class);
		$registry->clear();
		$registry->registerRecipientType($this->recipientType);

		$accessContext = new ShareAccessContext(currentUser: $this->user1);

		$this->dbConnection->beginTransaction();
		$share = $this->manager->createShare($accessContext);
		$this->manager->addShareRecipient($accessContext, $share, new ShareRecipient($this->recipientType::class, $this->user2->getUID(), null));
		$this->dbConnection->commit();

		$before = $this->manager->getTime();
		$this->user2->delete();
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
}
