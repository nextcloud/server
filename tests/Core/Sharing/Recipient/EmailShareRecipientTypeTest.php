<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Core\Sharing\Recipient;

use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\ShareAccessContext;
use OC\Core\Sharing\Recipient\EmailShareRecipientType;
use OC\User\Database;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\ContactsManager;
use OCP\Contacts\IManager;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group(name: 'DB')]
final class EmailShareRecipientTypeTest extends TestCase {
	private IUser $user1;

	private EmailShareRecipientType $recipientType;

	private function createUser(IUserManager $userManager, string $uid, string $password): IUser {
		$user = $userManager->createUser($uid, $password);
		$this->assertNotFalse($user);
		return $user;
	}

	#[\Override]
	public function setUp(): void {
		parent::setUp();

		$userManager = Server::get(IUserManager::class);
		$userManager->clearBackends();
		$userManager->registerBackend(new Database());

		$this->user1 = $this->createUser($userManager, 'user1', 'password');

		self::loginAsUser($this->user1->getUID());

		$this->recipientType = Server::get(EmailShareRecipientType::class);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->user1->delete();

		parent::tearDown();
	}

	public function testValidateRecipient(): void {
		$this->assertTrue($this->recipientType->validateRecipient('example@example.com', null));
		$this->assertFalse($this->recipientType->validateRecipient('example', null));
		$this->assertFalse($this->recipientType->validateRecipient('example@example', null));
		$this->assertFalse($this->recipientType->validateRecipient('example.com', null));
		$this->assertFalse($this->recipientType->validateRecipient('@', null));
		$this->assertFalse($this->recipientType->validateRecipient('example@example.com', 'example.com'));
	}

	public function testGetRecipientDisplayName(): void {
		$this->assertNull($this->recipientType->getRecipientDisplayName('example@example.com', null));
		$this->assertNull($this->recipientType->getRecipientDisplayName('example@example.com', 'https://example.com'));

		$cardDavBackend = Server::get(CardDavBackend::class);
		$contactsManager = Server::get(IManager::class);
		$addressBookId = $cardDavBackend->createAddressBook('principals/users/' . $this->user1->getUID(), 'Personal', []);
		Server::get(ContactsManager::class)->setupContactsProvider($contactsManager, $this->user1->getUID(), Server::get(IURLGenerator::class));

		$contactsManager->createOrUpdate(['EMAIL' => 'example@example.com', 'FN' => 'Email 1'], (string)$addressBookId);

		$this->assertEquals('Email 1', $this->recipientType->getRecipientDisplayName('example@example.com', null));
		$this->assertNull($this->recipientType->getRecipientDisplayName('example@example.com', 'https://example.com'));
		$this->assertNull($this->recipientType->getRecipientDisplayName('example@example.org', null));

		$cardDavBackend->deleteAddressBook($addressBookId);
	}

	public function testSearchRecipients(): void {
		if (Server::get(IDBConnection::class)->getDatabaseProvider() === IDBConnection::PLATFORM_POSTGRES) {
			$this->markTestSkipped('PostgreSQL has unstable test results');
		}

		$cardDavBackend = Server::get(CardDavBackend::class);
		$contactsManager = Server::get(IManager::class);
		$addressBookId = $cardDavBackend->createAddressBook('principals/users/' . $this->user1->getUID(), 'Personal', []);
		Server::get(ContactsManager::class)->setupContactsProvider($contactsManager, $this->user1->getUID(), Server::get(IURLGenerator::class));

		foreach (['email1@example.com', 'email2@example.com', 'email3@example.com', 'email4@example.com'] as $email) {
			$contactsManager->createOrUpdate(['EMAIL' => $email], (string)$addressBookId);
		}

		$accessContext = new ShareAccessContext(currentUser: $this->user1);

		/** @psalm-suppress ArgumentTypeCoercion */
		$generateRecipient = static fn (string $email): ShareRecipient => new ShareRecipient(
			EmailShareRecipientType::class,
			$email,
			null,
		);

		$this->assertEquals(array_map($generateRecipient(...), ['email1@example.com', 'email2@example.com', 'email3@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 3, 0));
		$this->assertEquals(array_map($generateRecipient(...), ['email2@example.com', 'email3@example.com', 'email4@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 3, 1));
		$this->assertEquals(array_map($generateRecipient(...), ['email3@example.com', 'email4@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 4, 2));

		$this->assertEquals(array_map($generateRecipient(...), ['email1@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 1, 0));
		$this->assertEquals(array_map($generateRecipient(...), ['email1@example.com', 'email2@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 2, 0));
		$this->assertEquals(array_map($generateRecipient(...), ['email2@example.com', 'email3@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 2, 1));
		$this->assertEquals(array_map($generateRecipient(...), ['email3@example.com', 'email4@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 2, 2));
		$this->assertEquals(array_map($generateRecipient(...), ['email4@example.com']), $this->recipientType->searchRecipients($accessContext, 'email', 2, 3));

		$this->assertEquals(array_map($generateRecipient(...), ['email1@example.com']), $this->recipientType->searchRecipients($accessContext, 'email1', 2, 0));

		$cardDavBackend->deleteAddressBook($addressBookId);
	}
}
