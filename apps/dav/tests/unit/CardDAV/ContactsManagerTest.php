<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\ContactsManager;
use OCP\Contacts\IManager;
use OCP\IAddressBook;
use OCP\IAddressBookEnabled;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ContactsManagerTest extends TestCase {
	private IManager&MockObject $contactsManager;
	private IURLGenerator&MockObject $urlGenerator;
	private CardDavBackend&MockObject $backend;
	private IL10N&MockObject $l10n;
	private ContactsManager $manager;

	protected function setUp(): void {
		parent::setUp();

		$this->contactsManager = $this->createMock(IManager::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->backend = $this->createMock(CardDavBackend::class);
		$this->l10n = $this->createMock(IL10N::class);

		$this->backend->method('getAddressBooksForUser')
			->willReturnCallback(static fn (string $principalUri): array => match ($principalUri) {
				'principals/users/user01' => [
					['id' => 1, 'uri' => 'default', 'principaluri' => $principalUri, '{DAV:}displayname' => 'Test address book'],
				],
				'principals/system/system' => [
					['id' => 2, 'uri' => 'system', 'principaluri' => $principalUri, '{DAV:}displayname' => 'System address book'],
					['id' => 3, 'uri' => 'trusted-server', 'principaluri' => $principalUri, '{DAV:}displayname' => 'https://remote.example.com'],
				],
				default => [],
			});

		$this->manager = new ContactsManager($this->backend, $this->l10n);
	}

	public function testSetupContactsProvider(): void {
		$registered = [];
		$this->contactsManager->expects($this->exactly(3))
			->method('registerAddressBook')
			->willReturnCallback(function (IAddressBook $addressBook) use (&$registered): void {
				$registered[] = $addressBook->getUri();
			});

		$this->manager->setupContactsProvider($this->contactsManager, 'user01', $this->urlGenerator);

		$this->assertEquals(['default', 'system', 'trusted-server'], $registered);
	}

	public function testSetupSystemContactsProvider(): void {
		$registered = [];
		$this->contactsManager->expects($this->exactly(2))
			->method('registerAddressBook')
			->willReturnCallback(function (IAddressBook $addressBook) use (&$registered): void {
				$registered[] = $addressBook->getUri();
			});

		$this->manager->setupSystemContactsProvider($this->contactsManager, 'user01', $this->urlGenerator);

		$this->assertEquals(['system', 'trusted-server'], $registered);
	}

	/**
	 * @return array<string, bool>
	 */
	private function setupSystemContactsProviderEnabledStates(?string $userId): array {
		$enabled = [];
		$this->contactsManager->method('registerAddressBook')
			->willReturnCallback(function (IAddressBookEnabled $addressBook) use (&$enabled): void {
				$enabled[$addressBook->getUri()] = $addressBook->isEnabled();
			});

		$this->manager->setupSystemContactsProvider($this->contactsManager, $userId, $this->urlGenerator);

		return $enabled;
	}

	public function testSetupSystemContactsProviderUsesUsersViewOfSystemAddressBook(): void {
		$this->backend->expects($this->once())
			->method('getSystemAddressBookForUser')
			->with('principals/users/user01')
			->willReturn(['id' => 2, 'uri' => 'system', 'principaluri' => 'principals/system/system', '{DAV:}displayname' => 'System address book', '{http://owncloud.org/ns}enabled' => '0']);

		$this->assertSame(['system' => false, 'trusted-server' => true], $this->setupSystemContactsProviderEnabledStates('user01'));
	}

	public function testSetupSystemContactsProviderWithoutUser(): void {
		$this->backend->expects($this->never())
			->method('getSystemAddressBookForUser');

		$this->assertSame(['system' => true, 'trusted-server' => true], $this->setupSystemContactsProviderEnabledStates(null));
	}
}
