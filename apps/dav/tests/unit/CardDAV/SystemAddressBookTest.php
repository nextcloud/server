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
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager as IShareManager;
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
	private IShareManager&MockObject $shareManager;
	private IUserSession&MockObject $userSession;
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
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->request = $this->createMock(Request::class);
		$this->server = [];
		$this->request->method('__get')->with('server')->willReturnCallback(fn () => $this->server);
		$this->trustedServers = $this->createMock(TrustedServers::class);
		$this->groupManager = $this->createMock(IGroupManager::class);

		$this->addressBook = new SystemAddressbook(
			$this->cardDavBackend,
			$this->addressBookInfo,
			$this->l10n,
			$this->shareManager,
			$this->userSession,
			$this->request,
			$this->trustedServers,
			$this->groupManager,
		);
	}

	private function mockFederatedRequest(): void {
		$this->server = [
			'PHP_AUTH_USER' => 'system',
			'PHP_AUTH_PW' => 'shared123',
		];
	}

	private function mockShareSettings(bool $enumeration, bool $group, bool $phone, bool $ownGroups, array $excludedGroups = []): void {
		$this->shareManager->method('allowEnumeration')->willReturn($enumeration);
		$this->shareManager->method('limitEnumerationToGroups')->willReturn($enumeration && $group);
		$this->shareManager->method('limitEnumerationToPhone')->willReturn($enumeration && $phone);
		$this->shareManager->method('shareWithGroupMembersOnly')->willReturn($ownGroups);
		$this->shareManager->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn($ownGroups ? $excludedGroups : []);
	}

	public function testGetChildrenAsGuest(): void {
		$this->mockShareSettings(true, false, false, false);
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

	public static function providesFederatedCards(): array {
		return [
			'vCard 3.0' => [<<<VCF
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
VCF, []],
			'vCard 4.0' => [<<<VCF
BEGIN:VCARD
VERSION:4.0
PRODID:-//Sabre//Sabre VObject 4.5.6//EN
UID:admin
FN;X-NC-SCOPE=v2-federated:admin
N;X-NC-SCOPE=v2-federated:admin;;;;
EMAIL;TYPE=OTHER;X-NC-SCOPE=v2-federated:miau_lalala@gmx.net
PHOTO;VALUE=URI;X-NC-SCOPE=v2-federated:data:image/png;base64\\,YWJj
LANG;X-NC-SCOPE=v2-local:de-DE
TZ;X-NC-SCOPE=v2-local:Europe/Berlin
CLOUD:admin@http://localhost
END:VCARD
VCF, ['PHOTO']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesFederatedCards')]
	public function testGetFilteredChildForFederation(string $vcfWithScopes, array $expectedProperties): void {
		$this->mockFederatedRequest();
		$this->shareManager->expects(self::never())
			->method('allowEnumeration');
		$this->trustedServers->expects(self::once())
			->method('getServers')
			->willReturn([
				[
					'shared_secret' => 'shared123',
				],
			]);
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
		self::assertNull($vCard->LANG);
		self::assertNull($vCard->TZ);
		foreach ($expectedProperties as $name) {
			self::assertNotNull($vCard->$name, $name . ' should be kept for trusted servers');
		}
	}

	public function testGetChildNotFound(): void {
		$this->mockFederatedRequest();
		$this->shareManager->expects(self::never())
			->method('allowEnumeration');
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

	public static function federationRestrictionProvider(): array {
		return [
			'enumeration disabled' => [false, false, false, false],
			'enumeration limited to phone' => [true, false, true, false],
		];
	}

	public static function federationGroupRestrictionProvider(): array {
		return [
			'enumeration limited to groups' => [true, true, false, false],
			'enumeration limited to groups and phone' => [true, true, true, false],
			'only share with group members' => [true, false, false, true],
			'only share with group members, enumeration disabled' => [false, false, false, true],
		];
	}

	private function mockFederationWithRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederatedRequest();
		$this->mockShareSettings($enumeration, $group, $phone, $ownGroups);
		$this->trustedServers
			->method('getServers')
			->willReturn([
				[
					'shared_secret' => 'shared123',
				],
			]);
		$this->userSession
			->method('getUser')
			->willReturn(null);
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

	#[DataProvider('federationRestrictionProvider')]
	public function testGetChildForFederationBypassesRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederationWithRestrictions($enumeration, $group, $phone, $ownGroups);
		$this->cardDavBackend->expects(self::once())
			->method('getCard')
			->with(123, 'LDAP:user.vcf')
			->willReturn($this->getFederatedCard());

		$card = $this->addressBook->getChild('LDAP:user.vcf');

		self::assertStringContainsString('FN', $card->get());
	}

	#[DataProvider('federationRestrictionProvider')]
	public function testGetMultipleChildrenForFederationBypassesRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederationWithRestrictions($enumeration, $group, $phone, $ownGroups);
		$this->cardDavBackend->expects(self::once())
			->method('getMultipleCards')
			->with(123, ['LDAP:user.vcf'])
			->willReturn([$this->getFederatedCard()]);

		$cards = $this->addressBook->getMultipleChildren(['LDAP:user.vcf']);

		self::assertCount(1, $cards);
	}

	public function testGetChildForFederationIsReadOnly(): void {
		$this->mockFederationWithRestrictions(true, false, false, false);
		$this->cardDavBackend->method('getCard')
			->with(123, 'LDAP:user.vcf')
			->willReturn($this->getFederatedCard());

		$card = $this->addressBook->getChild('LDAP:user.vcf');

		self::assertEquals($this->addressBook->getChildACL(), $card->getACL());
		self::assertNotContains('{DAV:}all', array_column($card->getACL(), 'privilege'));
		self::assertNotContains('{DAV:}write', array_column($card->getACL(), 'privilege'));
	}

	public function testGetMultipleChildrenForFederationIsReadOnly(): void {
		$this->mockFederationWithRestrictions(true, false, false, false);
		$this->cardDavBackend->method('getMultipleCards')
			->with(123, ['LDAP:user.vcf'])
			->willReturn([$this->getFederatedCard()]);

		$cards = $this->addressBook->getMultipleChildren(['LDAP:user.vcf']);

		self::assertCount(1, $cards);
		self::assertEquals($this->addressBook->getChildACL(), $cards[0]->getACL());
		self::assertNotContains('{DAV:}all', array_column($cards[0]->getACL(), 'privilege'));
		self::assertNotContains('{DAV:}write', array_column($cards[0]->getACL(), 'privilege'));
	}

	#[DataProvider('federationRestrictionProvider')]
	public function testGetChangesForFederationBypassesRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederationWithRestrictions($enumeration, $group, $phone, $ownGroups);
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getChangesForAddressBook')
			->willReturn([
				'syncToken' => 2,
				'added' => ['LDAP:added.vcf'],
				'modified' => ['LDAP:modified.vcf'],
				'deleted' => ['LDAP:deleted.vcf'],
			]);
		$backend->expects(self::once())
			->method('getMultipleCards')
			->with(123, ['LDAP:added.vcf', 'LDAP:modified.vcf'])
			->willReturn([
				['uri' => 'LDAP:added.vcf'] + $this->getFederatedCard(),
				['uri' => 'LDAP:modified.vcf'] + $this->getFederatedCard(),
			]);
		$addressBook = new SystemAddressbook(
			$backend,
			$this->addressBookInfo,
			$this->l10n,
			$this->shareManager,
			$this->userSession,
			$this->request,
			$this->trustedServers,
			$this->groupManager,
		);

		$changes = $addressBook->getChanges(1, 1);

		self::assertSame(['LDAP:added.vcf'], $changes['added']);
		self::assertSame(['LDAP:modified.vcf'], $changes['modified']);
		self::assertSame(['LDAP:deleted.vcf'], $changes['deleted']);
	}

	#[DataProvider('federationGroupRestrictionProvider')]
	public function testGetChildForFederationForbiddenWithGroupRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederationWithRestrictions($enumeration, $group, $phone, $ownGroups);
		$this->cardDavBackend->expects(self::never())
			->method('getCard');
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testChildExistsForFederation(): void {
		$this->mockFederationWithRestrictions(true, false, false, false);
		$this->cardDavBackend->method('getCard')
			->willReturnMap([
				[123, 'LDAP:user.vcf', $this->getFederatedCard()],
				[123, 'LDAP:missing.vcf', false],
			]);

		self::assertTrue($this->addressBook->childExists('LDAP:user.vcf'));
		self::assertFalse($this->addressBook->childExists('LDAP:missing.vcf'));
	}

	#[DataProvider('federationGroupRestrictionProvider')]
	public function testChildExistsForFederationForbiddenWithGroupRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederationWithRestrictions($enumeration, $group, $phone, $ownGroups);
		$this->cardDavBackend->expects(self::never())
			->method('getCard');
		$this->expectException(Forbidden::class);

		$this->addressBook->childExists('LDAP:user.vcf');
	}

	#[DataProvider('federationGroupRestrictionProvider')]
	public function testGetMultipleChildrenForFederationEmptyWithGroupRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederationWithRestrictions($enumeration, $group, $phone, $ownGroups);
		$this->cardDavBackend->expects(self::never())
			->method('getMultipleCards');

		$cards = $this->addressBook->getMultipleChildren(['LDAP:user.vcf']);

		self::assertSame([], $cards);
	}

	#[DataProvider('federationGroupRestrictionProvider')]
	public function testGetChangesForFederationReportsDeletedWithGroupRestrictions(bool $enumeration, bool $group, bool $phone, bool $ownGroups): void {
		$this->mockFederationWithRestrictions($enumeration, $group, $phone, $ownGroups);
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getChangesForAddressBook')
			->willReturn([
				'syncToken' => 2,
				'added' => ['LDAP:added.vcf'],
				'modified' => ['LDAP:modified.vcf'],
				'deleted' => ['LDAP:deleted.vcf'],
			]);
		$backend->expects(self::never())
			->method('getMultipleCards');
		$addressBook = new SystemAddressbook(
			$backend,
			$this->addressBookInfo,
			$this->l10n,
			$this->shareManager,
			$this->userSession,
			$this->request,
			$this->trustedServers,
			$this->groupManager,
		);

		$changes = $addressBook->getChanges(1, 1);

		self::assertSame([], $changes['added']);
		self::assertSame([], $changes['modified']);
		self::assertSame(['LDAP:deleted.vcf', 'LDAP:added.vcf', 'LDAP:modified.vcf'], $changes['deleted']);
	}

	public function testGetChangesForFederationReportsMissingAndLocalOnlyCardsAsDeleted(): void {
		$this->mockFederationWithRestrictions(true, false, false, false);
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getChangesForAddressBook')
			->willReturn([
				'syncToken' => 2,
				'added' => ['LDAP:visible.vcf', 'LDAP:missing.vcf'],
				'modified' => ['LDAP:local.vcf'],
				'deleted' => ['LDAP:deleted.vcf'],
			]);
		$backend->expects(self::once())
			->method('getMultipleCards')
			->with(123, ['LDAP:visible.vcf', 'LDAP:missing.vcf', 'LDAP:local.vcf'])
			->willReturn([
				['uri' => 'LDAP:visible.vcf'] + $this->getFederatedCard(),
				[
					'id' => 124,
					'uri' => 'LDAP:local.vcf',
					'carddata' => "BEGIN:VCARD\r\nVERSION:3.0\r\nPRODID:-//Sabre//Sabre VObject 4.4.2//EN\r\nUID:local\r\nFN;X-NC-SCOPE=v2-local:local\r\nEND:VCARD\r\n",
				],
			]);
		$addressBook = new SystemAddressbook(
			$backend,
			$this->addressBookInfo,
			$this->l10n,
			$this->shareManager,
			$this->userSession,
			$this->request,
			$this->trustedServers,
			$this->groupManager,
		);

		$changes = $addressBook->getChanges(1, 1);

		self::assertSame(['LDAP:visible.vcf'], $changes['added']);
		self::assertSame([], $changes['modified']);
		self::assertSame(['LDAP:deleted.vcf', 'LDAP:missing.vcf', 'LDAP:local.vcf'], $changes['deleted']);
	}

	private function createAddressBookWithChanges(array $changes): SystemAddressbook {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getChangesForAddressBook')
			->willReturn(['syncToken' => 2] + $changes);
		return new SystemAddressbook(
			$backend,
			$this->addressBookInfo,
			$this->l10n,
			$this->shareManager,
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
		$this->mockShareSettings(true, false, false, false);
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
		$this->mockShareSettings($enumeration, $group, $phone, false);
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
		$this->mockShareSettings(true, true, false, false);
		$user = $this->mockSessionUser('user');
		$member = $this->createMock(IUser::class);
		$group = $this->createMock(IGroup::class);
		$group->method('searchUsers')
			->with('')
			->willReturn(['user' => $user, 'member' => $member]);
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
		$this->mockShareSettings(false, false, false, false);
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

	public function testGetChildWithoutEnumeration(): void {
		$this->mockShareSettings(false, false, false, false);
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testChildExistsWithoutEnumeration(): void {
		$this->mockShareSettings(false, false, false, false);
		$this->cardDavBackend->expects(self::never())->method('getCard');
		$this->expectException(Forbidden::class);

		$this->addressBook->childExists('LDAP:user.vcf');
	}

	public function testGetChildAsGuest(): void {
		$this->mockShareSettings(true, false, false, false);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('Guests');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testGetChildWithGroupEnumerationRestriction(): void {
		$this->mockShareSettings(true, true, false, false);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$otherUser = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$otherUser->method('getUID')->willReturn('other');
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('sales');
		$this->groupManager->expects(self::once())
			->method('isInGroup')
			->with('other', 'sales')
			->willReturn(true);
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

	public function testGetChildWithOwnGroupsOnlyRestriction(): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$otherUser = $this->createMock(IUser::class);
		$otherUser->method('getUID')->willReturn('other');
		$otherUser->method('getBackendClassName')->willReturn('LDAP');
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('sales');
		$this->groupManager->expects(self::once())
			->method('isInGroup')
			->with('other', 'sales')
			->willReturn(true);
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

	public function testGetChildForbiddenWithOwnGroupsOnlyRestriction(): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$this->groupManager->expects(self::once())
			->method('getUserGroups')
			->with($user)
			->willReturn([]);
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:other.vcf');
	}

	public function testGetChildForbiddenThroughExcludedGroupWithOwnGroupsOnlyRestriction(): void {
		$this->mockShareSettings(true, false, false, true, ['everyone']);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$excludedGroup = $this->createMock(IGroup::class);
		$excludedGroup->method('getGID')->willReturn('everyone');
		$this->groupManager->expects(self::never())
			->method('isInGroup');
		$this->groupManager->expects(self::once())
			->method('getUserGroups')
			->with($user)
			->willReturn([$excludedGroup]);
		$this->cardDavBackend->expects(self::never())
			->method('getCard');
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:other.vcf');
	}

	public function testGetChildWithGroupEnumerationAndOwnGroupsOnlyRestrictionIgnoresExcludedGroup(): void {
		$this->mockShareSettings(true, true, false, true, ['everyone']);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$other = $this->createMock(IUser::class);
		$other->method('getUID')->willReturn('other');
		$other->method('getBackendClassName')->willReturn('LDAP');
		$excludedGroup = $this->createMock(IGroup::class);
		$excludedGroup->method('getGID')->willReturn('everyone');
		$this->groupManager->expects(self::never())
			->method('isInGroup');
		$this->groupManager->expects(self::once())
			->method('getUserGroups')
			->with($user)
			->willReturn([$excludedGroup]);
		$this->cardDavBackend->expects(self::never())
			->method('getCard');
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild(SyncService::getCardUri($other));
	}

	public function testGetChildDoesNotCheckGroupsForOwnCard(): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->expects(self::never())->method('isInGroup');
		$this->cardDavBackend->expects(self::once())
			->method('getCard')
			->with(123, 'LDAP:user.vcf')
			->willReturn($this->getFederatedCard());

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public static function inaccessibleCardUriProvider(): array {
		return [
			'guest' => ['Guests:other.vcf'],
			'no backend separator' => ['other.vcf'],
			'not a card' => ['LDAP:other.txt'],
		];
	}

	#[DataProvider('inaccessibleCardUriProvider')]
	public function testGetChildForbiddenForInaccessibleCardUri(string $cardUri): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(true);
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('sales');
		$this->groupManager->method('getUserGroups')->willReturn([$group]);
		$this->cardDavBackend->expects(self::never())->method('getCard');
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild($cardUri);
	}

	#[DataProvider('inaccessibleCardUriProvider')]
	public function testChildExistsForbiddenForInaccessibleCardUri(string $cardUri): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(true);
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('sales');
		$this->groupManager->method('getUserGroups')->willReturn([$group]);
		$this->cardDavBackend->expects(self::never())->method('getCard');
		$this->expectException(Forbidden::class);

		$this->addressBook->childExists($cardUri);
	}

	#[DataProvider('inaccessibleCardUriProvider')]
	public function testGetMultipleChildrenOmitsInaccessibleCardUri(string $cardUri): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->method('getUser')->willReturn($user);
		$group = $this->createMock(IGroup::class);
		$group->method('searchUsers')->willReturn(['other' => $this->createMock(IUser::class)]);
		$this->groupManager->method('getUserGroups')->willReturn([$group]);
		$this->cardDavBackend->expects(self::once())
			->method('getMultipleCards')
			->with(123, [])
			->willReturn([]);

		self::assertSame([], $this->addressBook->getMultipleChildren([$cardUri]));
	}

	public static function memberCardUriProvider(): array {
		return [
			'numeric user id' => ['Database:123.vcf', '123'],
			'user id with separator' => ['Database:a:b.vcf', 'a:b'],
		];
	}

	#[DataProvider('memberCardUriProvider')]
	public function testGetMultipleChildrenMatchesUserIdFromCardUri(string $cardUri, string $uid): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->method('getUser')->willReturn($user);
		$group = $this->createMock(IGroup::class);
		$group->method('searchUsers')->with('')->willReturn([$uid => $this->createMock(IUser::class)]);
		$this->groupManager->method('getUserGroups')->willReturn([$group]);
		$this->cardDavBackend->expects(self::once())
			->method('getMultipleCards')
			->with(123, [$cardUri])
			->willReturn([$this->getFederatedCard()]);

		self::assertCount(1, $this->addressBook->getMultipleChildren([$cardUri]));
	}

	#[DataProvider('memberCardUriProvider')]
	public function testGetChildMatchesUserIdFromCardUri(string $cardUri, string $uid): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->method('getUser')->willReturn($user);
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('sales');
		$this->groupManager->method('getUserGroups')->willReturn([$group]);
		$this->groupManager->expects(self::once())
			->method('isInGroup')
			->with($uid, 'sales')
			->willReturn(true);
		$this->cardDavBackend->expects(self::once())
			->method('getCard')
			->with(123, $cardUri)
			->willReturn($this->getFederatedCard());

		$this->addressBook->getChild($cardUri);
	}

	public function testGetChildWithPhoneNumberEnumerationRestriction(): void {
		$this->mockShareSettings(true, false, true, false);
		$user = $this->createMock(IUser::class);
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$this->expectException(Forbidden::class);

		$this->addressBook->getChild('LDAP:user.vcf');
	}

	public function testGetOwnChildWithPhoneNumberEnumerationRestriction(): void {
		$this->mockShareSettings(true, false, true, false);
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
		$this->mockShareSettings(true, true, false, false);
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
			->method('searchUsers')
			->with('')
			->willReturn(['user' => $user, 'other1' => $other1]);
		$group2 = $this->createMock(IGroup::class);
		$group2
			->method('searchUsers')
			->with('')
			->willReturn(['other1' => $other1, 'other2' => $other2, 'user' => $user]);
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

	public function testGetMultipleChildrenWithOwnGroupsOnlyRestriction(): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$other1 = $this->createMock(IUser::class);
		$other1->method('getUID')->willReturn('other1');
		$other1->method('getBackendClassName')->willReturn('LDAP');
		$other2 = $this->createMock(IUser::class);
		$other2->method('getUID')->willReturn('other2');
		$other2->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession
			->method('getUser')
			->willReturn($user);
		$group1 = $this->createMock(IGroup::class);
		$group1
			->method('searchUsers')
			->with('')
			->willReturn(['user' => $user, 'other1' => $other1]);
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
			SyncService::getCardUri($other2), // No overlapping group with this one
		]);

		self::assertCount(2, $cards);
	}

	public function testGetMultipleChildrenWithOwnGroupsOnlyRestrictionIgnoresExcludedGroup(): void {
		$this->mockShareSettings(true, false, false, true, ['everyone']);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$colleague = $this->createMock(IUser::class);
		$colleague->method('getUID')->willReturn('colleague');
		$colleague->method('getBackendClassName')->willReturn('LDAP');
		$stranger = $this->createMock(IUser::class);
		$stranger->method('getUID')->willReturn('stranger');
		$stranger->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession
			->method('getUser')
			->willReturn($user);
		$excludedGroup = $this->createMock(IGroup::class);
		$excludedGroup->method('getGID')->willReturn('everyone');
		$excludedGroup->expects(self::never())->method('searchUsers');
		$sharedGroup = $this->createMock(IGroup::class);
		$sharedGroup->method('getGID')->willReturn('sales');
		$sharedGroup->method('searchUsers')->with('')->willReturn(['user' => $user, 'colleague' => $colleague]);
		$this->groupManager
			->method('getUserGroups')
			->with($user)
			->willReturn([$excludedGroup, $sharedGroup]);
		$this->cardDavBackend->expects(self::once())
			->method('getMultipleCards')
			->with($this->addressBookInfo['id'], [
				SyncService::getCardUri($user),
				SyncService::getCardUri($colleague),
			])
			->willReturn([
				[],
				[],
			]);

		$cards = $this->addressBook->getMultipleChildren([
			SyncService::getCardUri($user),
			SyncService::getCardUri($colleague),
			SyncService::getCardUri($stranger), // Only shares the excluded group
		]);

		self::assertCount(2, $cards);
	}

	public function testGetChildrenWithOwnGroupsOnlyRestrictionKeepsOwnCardWhenAllGroupsExcluded(): void {
		$this->mockShareSettings(true, false, false, true, ['everyone']);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession
			->method('getUser')
			->willReturn($user);
		$excludedGroup = $this->createMock(IGroup::class);
		$excludedGroup->method('getGID')->willReturn('everyone');
		$this->groupManager
			->method('getUserGroups')
			->with($user)
			->willReturn([$excludedGroup]);
		$this->cardDavBackend->expects(self::once())
			->method('getMultipleCards')
			->with($this->addressBookInfo['id'], [SyncService::getCardUri($user)])
			->willReturn([[]]);

		$cards = $this->addressBook->getChildren();

		self::assertCount(1, $cards);
	}

	public function testGetChildrenWithOwnGroupsOnlyRestriction(): void {
		$this->mockShareSettings(true, false, false, true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('LDAP');
		$other1 = $this->createMock(IUser::class);
		$other1->method('getUID')->willReturn('other1');
		$other1->method('getBackendClassName')->willReturn('LDAP');
		$this->userSession
			->method('getUser')
			->willReturn($user);
		$group1 = $this->createMock(IGroup::class);
		$group1
			->method('getUsers')
			->willReturn([$user, $other1]);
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

		$cards = $this->addressBook->getChildren();

		self::assertCount(2, $cards);
	}

	public function testGetMultipleChildrenAsGuest(): void {
		$this->mockShareSettings(true, false, false, false);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$user->method('getBackendClassName')->willReturn('Guests');
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($user);
		$this->cardDavBackend->method('getMultipleCards')
			->with(123, [])
			->willReturn([]);

		$cards = $this->addressBook->getMultipleChildren(['Database:user1.vcf', 'LDAP:user2.vcf']);

		self::assertEmpty($cards);
	}

	public function testGetMultipleChildren(): void {
		$this->mockFederatedRequest();
		$this->mockShareSettings(true, false, false, false);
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

	private function createSystemAddressBookWithBackend(CardDavBackend&MockObject $backend, string $uri, bool $enumeration = true): SystemAddressbook {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$user->method('getBackendClassName')->willReturn('Database');
		$this->userSession->method('getUser')->willReturn($user);
		$this->mockShareSettings($enumeration, false, false, false);

		return new SystemAddressbook(
			$backend,
			array_merge($this->addressBookInfo, ['uri' => $uri]),
			$this->l10n,
			$this->shareManager,
			$this->userSession,
			$this->request,
			$this->trustedServers,
			$this->groupManager,
		);
	}

	public static function dataGetChildrenLoadsAdditionalPropertiesOfSessionUser(): array {
		return [
			'in the user home' => [SystemAddressbook::URI_SHARED, 'addressbooks/users/user1/' . SystemAddressbook::URI_SHARED],
			'in the system home' => ['system', 'addressbooks/system/system/system'],
		];
	}

	#[DataProvider('dataGetChildrenLoadsAdditionalPropertiesOfSessionUser')]
	public function testGetChildrenLoadsAdditionalPropertiesOfSessionUser(string $uri, string $path): void {
		$favorite = '{http://nextcloud.com/ns}favorite';
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getCards')
			->willReturn([['id' => 1, 'uri' => 'Database:user2.vcf', 'carddata' => '']]);
		$backend->expects($this->once())
			->method('getAdditionalPropertiesForCards')
			->with('user1', $path, ['Database:user2.vcf'])
			->willReturn(['Database:user2.vcf' => [$favorite => '1']]);

		$cards = $this->createSystemAddressBookWithBackend($backend, $uri)->getChildren();

		$this->assertSame([$favorite => '1'], $cards[0]->getProperties([$favorite]));
	}

	public function testChildExistsDoesNotLoadAdditionalProperties(): void {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getCard')
			->willReturnMap([
				[123, 'Database:user2.vcf', ['id' => 1, 'uri' => 'Database:user2.vcf', 'carddata' => '']],
				[123, 'Database:missing.vcf', false],
			]);
		$backend->expects($this->never())
			->method('getAdditionalPropertiesForCards');
		$addressBook = $this->createSystemAddressBookWithBackend($backend, SystemAddressbook::URI_SHARED);

		$this->assertTrue($addressBook->childExists('Database:user2.vcf'));
		$this->assertFalse($addressBook->childExists('Database:missing.vcf'));
	}

	public function testAddressBookQueryHidesGuestsAndAppliesLimitAfterwards(): void {
		$filters = [['name' => 'FN', 'test' => 'anyof', 'is-not-defined' => false, 'param-filters' => [], 'text-matches' => []]];
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->once())
			->method('addressBookQuery')
			->with(123, $filters, 'anyof', null)
			->willReturn(['Guests:guest.vcf', 'Database:user2.vcf', 'Database:user3.vcf']);

		$addressBook = $this->createSystemAddressBookWithBackend($backend, SystemAddressbook::URI_SHARED);

		$this->assertSame(['Database:user2.vcf'], $addressBook->addressBookQuery($filters, 'anyof', 1));
	}

	public function testAddressBookQueryWithoutEnumerationOnlyFindsOwnCard(): void {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('addressBookQuery')
			->willReturn(['Database:user1.vcf', 'Database:user2.vcf']);

		$addressBook = $this->createSystemAddressBookWithBackend($backend, SystemAddressbook::URI_SHARED, false);

		$this->assertSame(['Database:user1.vcf'], $addressBook->addressBookQuery([], 'anyof', null));
	}

	public function testAddressBookQueryWithoutUserFindsNothing(): void {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->expects($this->never())
			->method('addressBookQuery');
		$this->userSession->method('getUser')->willReturn(null);

		$addressBook = new SystemAddressbook($backend, $this->addressBookInfo, $this->l10n, $this->shareManager, $this->userSession, $this->request, $this->trustedServers, $this->groupManager);

		$this->assertSame([], $addressBook->addressBookQuery([], 'anyof', null));
	}
}
