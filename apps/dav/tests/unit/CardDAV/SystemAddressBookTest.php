<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OC\AppFramework\Http\Request;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\SyncService;
use OCA\DAV\CardDAV\SystemAddressbook;
use OCA\Federation\TrustedServers;
use OCP\Accounts\IAccountManager;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\CardDAV\Backend\BackendInterface;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;
use Test\TestCase;

class SystemAddressBookTest extends TestCase {
	private BackendInterface&MockObject $cardDavBackend;
	private array $addressBookInfo;
	private IL10N&MockObject $l10n;
	private IConfig&MockObject $config;
	private IUserSession $userSession;
	private IRequest&MockObject $request;
	private array $server;
	private TrustedServers&MockObject $trustedServers;
	private IGroupManager&MockObject $groupManager;
	private SystemAddressbook $addressBook;

	protected function setUp(): void {
		parent::setUp();

		$this->cardDavBackend = $this->createMock(BackendInterface::class);
		$this->addressBookInfo = [
			'id' => 123,
			'{DAV:}displayname' => 'Accounts',
			'principaluri' => 'principals/system/system',
		];
		$this->l10n = $this->createMock(IL10N::class);
		$this->config = $this->createMock(IConfig::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->request = $this->createMock(Request::class);
		$this->server = [
			'PHP_AUTH_USER' => 'system',
			'PHP_AUTH_PW' => 'shared123',
		];
		$this->request->method('__get')->with('server')->willReturn($this->server);
		$this->trustedServers = $this->createMock(TrustedServers::class);
		$this->groupManager = $this->createMock(IGroupManager::class);

		$this->addressBook = new SystemAddressbook(
			$this->cardDavBackend,
			$this->addressBookInfo,
			$this->l10n,
			$this->config,
			$this->userSession,
			$this->request,
			$this->trustedServers,
			$this->groupManager,
		);
	}

	public function testGetChildrenAsGuest(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('Guests');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$vcfWithScopes = <<<VCF
BEGIN:VCARD
VERSION:3.0
PRODID:-//Sabre//Sabre VObject 4.4.2//EN
UID:admin
FN;X-NC-SCOPE=v2-federated:admin
N;X-NC-SCOPE=v2-federated:admin;;;;
ADR;TYPE=OTHER;X-NC-SCOPE=v2-local:Testing test test test;;;;;;
EMAIL;TYPE=OTHER;X-NC-SCOPE=v2-federated:miau_lalala@gmx.net
TEL;TYPE=OTHER;X-NC-SCOPE=v2-local:+435454454544
CLOUD:admin@http://localhost
END:VCARD
VCF;
		$originalCard = [
			'carddata' => $vcfWithScopes,
		];
		$this->cardDavBackend->expects(self::once())
			->method('getCard')
			->with(123, 'Guests:user.vcf')
			->willReturn($originalCard);

		$children = $this->addressBook->getChildren();

		self::assertCount(1, $children);
	}

	public function testGetFilteredChildForFederation(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$this->trustedServers->expects(self::once())
			->method('getServers')
			->willReturn([
				[
					'shared_secret' => 'shared123',
				],
			]);
		$vcfWithScopes = <<<VCF
BEGIN:VCARD
VERSION:3.0
PRODID:-//Sabre//Sabre VObject 4.4.2//EN
UID:admin
FN;X-NC-SCOPE=v2-federated:admin
N;X-NC-SCOPE=v2-federated:admin;;;;
ADR;TYPE=OTHER;X-NC-SCOPE=v2-local:Testing test test test;;;;;;
EMAIL;TYPE=OTHER;X-NC-SCOPE=v2-federated:miau_lalala@gmx.net
TEL;TYPE=OTHER;X-NC-SCOPE=v2-local:+435454454544
CLOUD:admin@http://localhost
END:VCARD
VCF;
		$originalCard = [
			'carddata' => $vcfWithScopes,
		];
		$this->cardDavBackend->expects(self::once())
			->method('getCard')
			->with(123, 'user.vcf')
			->willReturn($originalCard);

		$card = $this->addressBook->getChild('user.vcf');

		/** @var VCard $vCard */
		$vCard = Reader::read($card->get());
		foreach ($vCard->children() as $child) {
			$scope = $child->offsetGet('X-NC-SCOPE');
			if ($scope !== null) {
				self::assertNotEquals(IAccountManager::SCOPE_PRIVATE, $scope->getValue());
				self::assertNotEquals(IAccountManager::SCOPE_LOCAL, $scope->getValue());
			}
		}
	}

	public function testGetChildNotFound(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$this->trustedServers->expects(self::once())
			->method('getServers')
			->willReturn([
				[
					'shared_secret' => 'shared123',
				],
			]);
		$this->expectException(NotFound::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testGetChildWithoutEnumeration(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testGetChildAsGuest(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('Guests');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testGetChildWithGroupEnumerationRestriction(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$otherUser = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$otherUser->method('getUID')->willReturn('other');
		$group = $this->createMock(IGroup::class);
		$group->expects(self::once())
			->method('getUsers')
			->willReturn([$otherUser]);
		$this->groupManager->expects(self::once())
			->method('getUserGroups')
			->with($user)
			->willReturn([$group]);
		$cardData = <<<VCF
BEGIN:VCARD
VERSION:3.0
PRODID:-//Sabre//Sabre VObject 4.4.2//EN
UID:admin
FN;X-NC-SCOPE=v2-federated:other
END:VCARD
VCF;
		$this->cardDavBackend->expects(self::once())
			->method('getCard')
			->with($this->addressBookInfo['id'], "{$otherUser->getBackendClassName()}:{$otherUser->getUID()}.vcf")
			->willReturn([
				'id' => 123,
				'carddata' => $cardData,
			]);

		$this->addressBook->getChild("{$otherUser->getBackendClassName()}:{$otherUser->getUID()}.vcf");
	}

	public function testGetChildWithPhoneNumberEnumerationRestriction(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'yes'],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testGetOwnChildWithPhoneNumberEnumerationRestriction(): void {
		$this->config->expects(self::exactly(3))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'yes'],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$user->method('getUID')->willReturn('user');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$cardData = <<<VCF
BEGIN:VCARD
VERSION:3.0
PRODID:-//Sabre//Sabre VObject 4.4.2//EN
UID:admin
FN;X-NC-SCOPE=v2-federated:user
END:VCARD
VCF;
		$this->cardDavBackend->expects(self::once())
			->method('getCard')
			->with($this->addressBookInfo['id'], 'LDAP:user.vcf')
			->willReturn([
				'id' => 123,
				'carddata' => $cardData,
			]);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testGetMultipleChildrenWithGroupEnumerationRestriction(): void {
		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$other1 = $this->createMock(IUser::class);
		$other1->method('getUID')->willReturn('other1');
		$other1->method('getBackendClassName')->willReturn('LDAP');
		$other2 = $this->createMock(IUser::class);
		$other2->method('getUID')->willReturn('other2');
		$other2->method('getBackendClassName')->willReturn('LDAP');
		$other3 = $this->createMock(IUser::class);
		$other3->method('getUID')->willReturn('other3');
		$other3->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession
			->method('getUser')
			->willReturn($user);
		$group1 = $this->createMock(IGroup::class);
		$group1
			->method('getUsers')
			->willReturn([$user, $other1]);
		$group2 = $this->createMock(IGroup::class);
		$group2
			->method('getUsers')
			->willReturn([$other1, $other2, $user]);
		$this->groupManager
			->method('getUserGroups')
			->with($user)
			->willReturn([$group1]);
		$this->cardDavBackend->expects(self::once())
			->method('getMultipleCards')
			->with($this->addressBookInfo['id'], [
				SyncService::getCardUri($user),
				SyncService::getCardUri($other1),
			])
			->willReturn([
				[],
				[],
			]);

		$cards = $this->addressBook->getMultipleChildren([
			SyncService::getCardUri($user),
			SyncService::getCardUri($other1),
			// SyncService::getCardUri($other2), // Omitted to test that it's not returned as stray
			SyncService::getCardUri($other3), // No overlapping group with this one
		]);

		self::assertCount(2, $cards);
	}

	public function testGetMultipleChildrenAsGuest(): void {
		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('Guests');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);

		$cards = $this->addressBook->getMultipleChildren(['Database:user1.vcf', 'LDAP:user2.vcf']);

		self::assertEmpty($cards);
	}

	public function testGetMultipleChildren(): void {
		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', 'yes'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', 'no'],
			]);
		$this->trustedServers
			->method('getServers')
			->willReturn([
				[
					'shared_secret' => 'shared123',
				],
			]);
		$cardData = <<<VCF
BEGIN:VCARD
VERSION:3.0
PRODID:-//Sabre//Sabre VObject 4.4.2//EN
UID:admin
FN;X-NC-SCOPE=v2-federated:user
END:VCARD
VCF;
		$this->cardDavBackend->expects(self::once())
			->method('getMultipleCards')
			->with($this->addressBookInfo['id'], ['Database:user1.vcf', 'LDAP:user2.vcf'])
			->willReturn([
				[
					'id' => 123,
					'carddata' => $cardData,
				],
				[
					'id' => 321,
					'carddata' => $cardData,
				],
			]);

		$cards = $this->addressBook->getMultipleChildren(['Database:user1.vcf', 'LDAP:user2.vcf']);

		self::assertCount(2, $cards);
	}

	private function mockShareSettings(bool $enumeration, bool $group, bool $phone): void {
		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_share_dialog_user_enumeration', 'yes', $enumeration ? 'yes' : 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_group', 'no', $group ? 'yes' : 'no'],
				['core', 'shareapi_restrict_user_enumeration_to_phone', 'no', $phone ? 'yes' : 'no'],
			]);
	}

	private function mockFederation(): void {
		$this->mockShareSettings(true, false, false);
		$this->trustedServers->method('getServers')
			->willReturn([
				[
					'shared_secret' => 'shared123',
				],
			]);
		$this->userSession->method('getUser')->willReturn(null);
	}

	private function getFederatedCard(): array {
		return [
			'id' => 123,
			'carddata' => <<<VCF
BEGIN:VCARD
VERSION:3.0
PRODID:-//Sabre//Sabre VObject 4.4.2//EN
UID:admin
FN;X-NC-SCOPE=v2-federated:user
END:VCARD
VCF,
		];
	}

	public function testGetChildForFederationIsReadOnly(): void {
		$this->mockFederation();
		$this->cardDavBackend->method('getCard')
			->with(123, 'LDAP:user.vcf')
			->willReturn($this->getFederatedCard());

		$card = $this->addressBook->getChild('LDAP:user.vcf');

		self::assertEquals($this->addressBook->getChildACL(), $card->getACL());
		self::assertNotContains('{DAV:}all', array_column($card->getACL(), 'privilege'));
		self::assertNotContains('{DAV:}write', array_column($card->getACL(), 'privilege'));
	}

	public function testGetMultipleChildrenForFederationIsReadOnly(): void {
		$this->mockFederation();
		$this->cardDavBackend->method('getMultipleCards')
			->with(123, ['LDAP:user.vcf'])
			->willReturn([$this->getFederatedCard()]);

		$cards = $this->addressBook->getMultipleChildren(['LDAP:user.vcf']);

		self::assertCount(1, $cards);
		self::assertEquals($this->addressBook->getChildACL(), $cards[0]->getACL());
		self::assertNotContains('{DAV:}all', array_column($cards[0]->getACL(), 'privilege'));
		self::assertNotContains('{DAV:}write', array_column($cards[0]->getACL(), 'privilege'));
	}

	private function createAddressBookWithChanges(array $changes): SystemAddressbook {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getChangesForAddressBook')
			->willReturn(['syncToken' => 2] + $changes);
		$this->trustedServers->method('getServers')->willReturn([]);
		return new SystemAddressbook(
			$backend,
			$this->addressBookInfo,
			$this->l10n,
			$this->config,
			$this->userSession,
			$this->request,
			$this->trustedServers,
			$this->groupManager,
		);
	}

	private function mockSessionUser(string $uid, string $backend = 'Database'): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getBackendClassName')->willReturn($backend);
		$this->userSession->method('getUser')->willReturn($user);
		return $user;
	}

	public function testGetChangesWithoutRestrictions(): void {
		$this->mockShareSettings(true, false, false);
		$this->mockSessionUser('user');
		$addressBook = $this->createAddressBookWithChanges([
			'added' => ['Database:added.vcf'],
			'modified' => ['Database:modified.vcf'],
			'deleted' => ['Database:deleted.vcf'],
		]);

		$changes = $addressBook->getChanges(1, 1);

		self::assertSame(['Database:added.vcf'], $changes['added']);
		self::assertSame(['Database:modified.vcf'], $changes['modified']);
		self::assertSame(['Database:deleted.vcf'], $changes['deleted']);
	}

	public static function ownCardOnlyProvider(): array {
		return [
			'enumeration disabled' => [false, false, false, 'Database'],
			'enumeration limited to phone' => [true, false, true, 'Database'],
			'guest' => [true, false, false, 'Guests'],
		];
	}

	#[DataProvider('ownCardOnlyProvider')]
	public function testGetChangesOnlyReportsOwnCard(bool $enumeration, bool $group, bool $phone, string $backend): void {
		$this->mockShareSettings($enumeration, $group, $phone);
		$user = $this->mockSessionUser('user', $backend);
		$ownCardUri = SyncService::getCardUri($user);
		$addressBook = $this->createAddressBookWithChanges([
			'added' => ['Database:added.vcf'],
			'modified' => [$ownCardUri, 'Database:modified.vcf'],
			'deleted' => ['Database:deleted.vcf'],
		]);

		$changes = $addressBook->getChanges(1, 1);

		self::assertSame([], $changes['added']);
		self::assertSame([$ownCardUri], $changes['modified']);
		self::assertSame([], $changes['deleted']);
	}

	public function testGetChangesWithGroupRestrictionOnlyReportsGroupMembers(): void {
		$this->mockShareSettings(true, true, false);
		$user = $this->mockSessionUser('user');
		$member = $this->createMock(IUser::class);
		$member->method('getUID')->willReturn('member');
		$member->method('getBackendClassName')->willReturn('Database');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')
			->willReturn([$user, $member]);
		$this->groupManager->method('getUserGroups')
			->with($user)
			->willReturn([$group]);
		$addressBook = $this->createAddressBookWithChanges([
			'added' => ['Database:member.vcf', 'Database:other.vcf'],
			'modified' => [],
			'deleted' => ['Database:member.vcf', 'Database:deleted.vcf'],
		]);

		$changes = $addressBook->getChanges(1, 1);

		self::assertSame(['Database:member.vcf'], $changes['added']);
		self::assertSame([], $changes['modified']);
		self::assertSame(['Database:member.vcf'], $changes['deleted']);
	}

	public function testGetChangesWithoutSessionUserAndRestrictionsIsEmpty(): void {
		$this->mockShareSettings(false, false, false);
		$this->userSession->method('getUser')->willReturn(null);
		$addressBook = $this->createAddressBookWithChanges([
			'added' => ['Database:added.vcf'],
			'modified' => ['Database:modified.vcf'],
			'deleted' => ['Database:deleted.vcf'],
		]);

		$changes = $addressBook->getChanges(1, 1);

		self::assertSame(2, $changes['syncToken']);
		self::assertSame([], $changes['added']);
		self::assertSame([], $changes['modified']);
		self::assertSame([], $changes['deleted']);
	}

	public function testGetACLDoesNotAllowWritingOrSharing(): void {
		$privileges = array_column($this->addressBook->getACL(), 'privilege');

		self::assertContains('{DAV:}read', $privileges);
		self::assertNotContains('{DAV:}all', $privileges);
		self::assertNotContains('{DAV:}write', $privileges);
		self::assertNotContains('{DAV:}write-acl', $privileges);
	}

	public function testUpdateSharesIsForbidden(): void {
		$this->cardDavBackend->expects(self::never())
			->method(self::anything());
		$this->expectException(Forbidden::class);

		$this->addressBook->updateShares([['href' => 'principal:principals/users/user', 'commonName' => '', 'readOnly' => true]], []);
	}

	public function testPropPatchDoesNotUpdateAddressBook(): void {
		$this->cardDavBackend->expects(self::never())
			->method('updateAddressBook');
		$propPatch = new PropPatch([
			'{DAV:}displayname' => 'Renamed',
			'{urn:ietf:params:xml:ns:carddav}addressbook-description' => 'Described',
		]);

		$this->addressBook->propPatch($propPatch);

		self::assertSame(['{DAV:}displayname', '{urn:ietf:params:xml:ns:carddav}addressbook-description'], $propPatch->getRemainingMutations());
	}
}
