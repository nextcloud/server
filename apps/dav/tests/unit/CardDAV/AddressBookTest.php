<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OCA\DAV\CardDAV\AddressBook;
use OCA\DAV\CardDAV\Card;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\Connector\Sabre\DavAclPlugin;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Sabre\CardDAV\Backend\BackendInterface;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Test\TestCase;

class AddressBookTest extends TestCase {
	public function testMove(): void {
		$backend = $this->createMock(CardDavBackend::class);
		$addressBookInfo = [
			'{http://owncloud.org/ns}owner-principal' => 'user1',
			'{DAV:}displayname' => 'Test address book',
			'principaluri' => 'user2',
			'id' => 666,
			'uri' => 'default',
		];
		$l10n = $this->createMock(IL10N::class);
		$addressBook = new AddressBook($backend, $addressBookInfo, $l10n);

		$card = new Card($backend, $addressBookInfo, ['id' => 5, 'carddata' => 'RANDOM VCF DATA', 'uri' => 'something', 'addressbookid' => 23]);

		$backend->expects($this->once())->method('moveCard')
			->with(23, 'something', 666, 'new')
			->willReturn(true);

		$addressBook->moveInto('new', 'old', $card);
	}

	public function testDelete(): void {
		/** @var MockObject | CardDavBackend $backend */
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->once())->method('updateShares');
		$backend->expects($this->any())->method('getShares')->willReturn([
			['href' => 'principal:user2']
		]);
		$addressBookInfo = [
			'{http://owncloud.org/ns}owner-principal' => 'user1',
			'{DAV:}displayname' => 'Test address book',
			'principaluri' => 'user2',
			'id' => 666,
			'uri' => 'default',
		];
		$l10n = $this->createMock(IL10N::class);
		$logger = $this->createMock(LoggerInterface::class);
		$addressBook = new AddressBook($backend, $addressBookInfo, $l10n);
		$addressBook->delete();
	}

	public function testDeleteFromGroup(): void {
		$this->expectException(Forbidden::class);

		/** @var MockObject | CardDavBackend $backend */
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->never())->method('updateShares');
		$backend->expects($this->any())->method('getShares')->willReturn([
			['href' => 'principal:group2']
		]);
		$addressBookInfo = [
			'{http://owncloud.org/ns}owner-principal' => 'user1',
			'{DAV:}displayname' => 'Test address book',
			'principaluri' => 'user2',
			'id' => 666,
			'uri' => 'default',
		];
		$l10n = $this->createMock(IL10N::class);
		$logger = $this->createMock(LoggerInterface::class);
		$addressBook = new AddressBook($backend, $addressBookInfo, $l10n);
		$addressBook->delete();
	}

	public function testPropPatchShared(): void {
		/** @var MockObject | CardDavBackend $backend */
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->never())->method('updateAddressBook');
		$addressBookInfo = [
			'{http://owncloud.org/ns}owner-principal' => 'user1',
			'{DAV:}displayname' => 'Test address book',
			'principaluri' => 'user2',
			'id' => 666,
			'uri' => 'default',
		];
		$l10n = $this->createMock(IL10N::class);
		$logger = $this->createMock(LoggerInterface::class);
		$addressBook = new AddressBook($backend, $addressBookInfo, $l10n);
		$addressBook->propPatch(new PropPatch(['{DAV:}displayname' => 'Test address book']));
	}

	public function testPropPatchNotShared(): void {
		/** @var MockObject | CardDavBackend $backend */
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->atLeast(1))->method('updateAddressBook');
		$addressBookInfo = [
			'{DAV:}displayname' => 'Test address book',
			'principaluri' => 'user1',
			'id' => 666,
			'uri' => 'default',
		];
		$l10n = $this->createMock(IL10N::class);
		$logger = $this->createMock(LoggerInterface::class);
		$addressBook = new AddressBook($backend, $addressBookInfo, $l10n);
		$addressBook->propPatch(new PropPatch(['{DAV:}displayname' => 'Test address book']));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesReadOnlyInfo')]
	public function testAcl(bool $expectsWrite, ?bool $readOnlyValue, bool $hasOwnerSet): void {
		/** @var MockObject | CardDavBackend $backend */
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->any())->method('applyShareAcl')->willReturnArgument(1);
		$addressBookInfo = [
			'{DAV:}displayname' => 'Test address book',
			'principaluri' => 'user2',
			'id' => 666,
			'uri' => 'default'
		];
		if (!is_null($readOnlyValue)) {
			$addressBookInfo['{http://owncloud.org/ns}read-only'] = $readOnlyValue;
		}
		if ($hasOwnerSet) {
			$addressBookInfo['{http://owncloud.org/ns}owner-principal'] = 'user1';
		}
		$l10n = $this->createMock(IL10N::class);
		$logger = $this->createMock(LoggerInterface::class);
		$addressBook = new AddressBook($backend, $addressBookInfo, $l10n);
		$acl = $addressBook->getACL();
		$childAcl = $addressBook->getChildACL();

		$expectedAcl = [[
			'privilege' => '{DAV:}read',
			'principal' => $hasOwnerSet ? 'user1' : 'user2',
			'protected' => true
		], [
			'privilege' => '{DAV:}write',
			'principal' => $hasOwnerSet ? 'user1' : 'user2',
			'protected' => true
		], [
			'privilege' => '{DAV:}write-acl',
			'principal' => $hasOwnerSet ? 'user1' : 'user2',
			'protected' => true
		], [
			'privilege' => '{DAV:}write-properties',
			'principal' => $hasOwnerSet ? 'user1' : 'user2',
			'protected' => true
		]];
		if ($hasOwnerSet) {
			$expectedAcl[] = [
				'privilege' => '{DAV:}read',
				'principal' => 'user2',
				'protected' => true
			];
			if ($expectsWrite) {
				$expectedAcl[] = [
					'privilege' => '{DAV:}write',
					'principal' => 'user2',
					'protected' => true
				];
			}
		}
		$this->assertEquals($expectedAcl, $acl);
		$this->assertEquals($expectedAcl, $childAcl);
	}

	public static function providesReadOnlyInfo(): array {
		return [
			'read-only property not set' => [true, null, true],
			'read-only property is false' => [true, false, true],
			'read-only property is true' => [false, true, true],
			'read-only property not set and no owner' => [true, null, false],
			'read-only property is false and no owner' => [true, false, false],
			'read-only property is true and no owner' => [false, true, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesSharingPrivileges')]
	public function testOnlyOwnerHoldsWriteAcl(string $principal, bool $readOnly, bool $expectsWrite, bool $expectsWriteAcl): void {
		/** @var CardDavBackend&MockObject $backend */
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('applyShareAcl')->willReturnArgument(1);
		$addressBookInfo = [
			'{DAV:}displayname' => 'Test address book',
			'{http://owncloud.org/ns}owner-principal' => 'user1',
			'{http://owncloud.org/ns}read-only' => $readOnly,
			'principaluri' => 'user2',
			'id' => 666,
			'uri' => 'default',
		];
		$addressBook = new AddressBook($backend, $addressBookInfo, $this->createMock(IL10N::class));

		$aclPlugin = new class($principal) extends DavAclPlugin {
			public function __construct(
				private string $principal,
			) {
				parent::__construct();
			}

			#[\Override]
			public function getCurrentUserPrincipal() {
				return $this->principal;
			}

			#[\Override]
			public function getPrincipalMembership($mainPrincipal) {
				return [];
			}
		};
		$server = new Server(new SimpleCollection('root'));
		$server->addPlugin($aclPlugin);

		$privileges = $aclPlugin->getCurrentUserPrivilegeSet($addressBook);

		$this->assertSame($expectsWrite, in_array('{DAV:}write', $privileges, true));
		$this->assertSame($expectsWriteAcl, in_array('{DAV:}write-acl', $privileges, true));
	}

	public static function providesSharingPrivileges(): array {
		return [
			'owner' => ['user1', false, true, true],
			'owner of read-only share' => ['user1', true, true, true],
			'read-write sharee' => ['user2', false, true, false],
			'read-only sharee' => ['user2', true, false, false],
		];
	}

	private static function cardRows(): array {
		return [
			['id' => 1, 'uri' => 'a.vcf', 'carddata' => '', 'addressbookid' => 666],
			['id' => 2, 'uri' => 'b.vcf', 'carddata' => '', 'addressbookid' => 666],
		];
	}

	public function testGetChildrenLoadsAdditionalProperties(): void {
		$favorite = '{http://nextcloud.com/ns}favorite';
		$path = 'addressbooks/users/user1/default';
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getCards')
			->with(666)
			->willReturn(self::cardRows());
		$backend->expects($this->once())
			->method('getAdditionalPropertiesForCards')
			->with('user1', $path, ['a.vcf', 'b.vcf'])
			->willReturn(['a.vcf' => [$favorite => '1']]);
		$addressBook = new AddressBook($backend, ['principaluri' => 'principals/users/user1', 'id' => 666, 'uri' => 'default', '{DAV:}displayname' => 'Contacts'], $this->createMock(IL10N::class));

		[$cardA, $cardB] = $addressBook->getChildren();

		$this->assertSame([$favorite => '1'], $cardA->getProperties([$favorite]));
		$this->assertSame([], $cardA->getProperties(['{abc}def']));
		$this->assertSame([], $cardB->getProperties([$favorite]));
	}

	public function testGetChildLoadsAdditionalProperties(): void {
		$favorite = '{http://nextcloud.com/ns}favorite';
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getCard')
			->with(666, 'a.vcf')
			->willReturn(self::cardRows()[0]);
		$backend->expects($this->once())
			->method('getAdditionalPropertiesForCards')
			->with('user1', 'addressbooks/users/user1/default', ['a.vcf'])
			->willReturn(['a.vcf' => [$favorite => '1']]);
		$addressBook = new AddressBook($backend, ['principaluri' => 'principals/users/user1', 'id' => 666, 'uri' => 'default', '{DAV:}displayname' => 'Contacts'], $this->createMock(IL10N::class));

		$card = $addressBook->getChild('a.vcf');

		$this->assertSame([$favorite => '1'], $card->getProperties([$favorite]));
	}

	public function testChildExistsDoesNotLoadAdditionalProperties(): void {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getCard')
			->willReturnMap([
				[666, 'a.vcf', self::cardRows()[0]],
				[666, 'missing.vcf', false],
			]);
		$backend->expects($this->never())
			->method('getAdditionalPropertiesForCards');
		$addressBook = new AddressBook($backend, ['principaluri' => 'principals/users/user1', 'id' => 666, 'uri' => 'default', '{DAV:}displayname' => 'Contacts'], $this->createMock(IL10N::class));

		$this->assertTrue($addressBook->childExists('a.vcf'));
		$this->assertFalse($addressBook->childExists('missing.vcf'));
	}

	public function testGetMultipleChildrenLoadsAdditionalPropertiesOfSharee(): void {
		$path = 'addressbooks/users/user2/default_shared_by_user1';
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getMultipleCards')
			->with(666, ['a.vcf', 'b.vcf'])
			->willReturn(self::cardRows());
		$backend->expects($this->once())
			->method('getAdditionalPropertiesForCards')
			->with('user2', $path, ['a.vcf', 'b.vcf'])
			->willReturn(['a.vcf' => ['{http://nextcloud.com/ns}favorite' => '1']]);
		$addressBook = new AddressBook($backend, [
			'{http://owncloud.org/ns}owner-principal' => 'principals/users/user1',
			'principaluri' => 'principals/users/user2',
			'id' => 666,
			'uri' => 'default_shared_by_user1',
			'{DAV:}displayname' => 'Contacts',
		], $this->createMock(IL10N::class));

		[$cardA] = $addressBook->getMultipleChildren(['a.vcf', 'b.vcf']);

		$this->assertSame(['{http://nextcloud.com/ns}favorite' => '1'], $cardA->getProperties(['{http://nextcloud.com/ns}favorite']));
	}

	public function testGetChildrenOutsideUserHomeDoesNotLoadAdditionalProperties(): void {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getCards')
			->willReturn(self::cardRows());
		$backend->expects($this->never())
			->method('getAdditionalPropertiesForCards');
		$addressBook = new AddressBook($backend, ['principaluri' => 'principals/system/system', 'id' => 666, 'uri' => 'system', '{DAV:}displayname' => 'System'], $this->createMock(IL10N::class));

		[$cardA] = $addressBook->getChildren();

		$this->assertSame([], $cardA->getProperties(['{http://nextcloud.com/ns}favorite']));
	}

	public function testAddressBookQueryUsesBackend(): void {
		$filters = [['name' => 'EMAIL', 'test' => 'anyof', 'is-not-defined' => false, 'param-filters' => [], 'text-matches' => []]];
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->once())
			->method('addressBookQuery')
			->with(666, $filters, 'allof', 5)
			->willReturn(['a.vcf']);
		$backend->expects($this->never())
			->method('getCards');
		$addressBook = new AddressBook($backend, ['principaluri' => 'principals/users/user1', 'id' => 666, 'uri' => 'default', '{DAV:}displayname' => 'Contacts'], $this->createMock(IL10N::class));

		$this->assertSame(['a.vcf'], $addressBook->addressBookQuery($filters, 'allof', 5));
	}

	public function testAddressBookQueryFiltersCardsOfOtherBackends(): void {
		$filters = [['name' => 'EMAIL', 'test' => 'anyof', 'is-not-defined' => false, 'param-filters' => [], 'text-matches' => []]];
		$backend = $this->createMock(BackendInterface::class);
		$backend->method('getCards')
			->willReturn([
				['id' => 1, 'uri' => 'a.vcf', 'carddata' => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:A\r\nEND:VCARD\r\n"],
				['id' => 2, 'uri' => 'b.vcf', 'carddata' => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:B\r\nEMAIL:b@example.com\r\nEND:VCARD\r\n"],
				['id' => 3, 'uri' => 'c.vcf', 'carddata' => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:C\r\nEMAIL:c@example.com\r\nEND:VCARD\r\n"],
			]);
		$addressBook = new AddressBook($backend, ['principaluri' => 'principals/users/user1', 'id' => 666, 'uri' => 'default', '{DAV:}displayname' => 'Contacts'], $this->createMock(IL10N::class));

		$this->assertSame(['b.vcf', 'c.vcf'], $addressBook->addressBookQuery($filters, 'anyof', null));
		$this->assertSame(['b.vcf'], $addressBook->addressBookQuery($filters, 'anyof', 1));
	}
}
