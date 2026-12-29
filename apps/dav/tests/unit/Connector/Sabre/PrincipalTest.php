<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OC\KnownUser\KnownUserService;
use OC\User\User;
use OCA\DAV\CalDAV\Proxy\Proxy;
use OCA\DAV\CalDAV\Proxy\ProxyMapper;
use OCA\DAV\Connector\Sabre\Principal;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\Accounts\IAccountPropertyCollection;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Share\IManager;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Exception;
use Sabre\DAV\PropPatch;
use Test\TestCase;

class PrincipalTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private IGroupManager&MockObject $groupManager;
	private IAccountManager&MockObject $accountManager;
	private IManager&MockObject $shareManager;
	private IUserSession&MockObject $userSession;
	private IAppManager&MockObject $appManager;
	private ProxyMapper&MockObject $proxyMapper;
	private KnownUserService&MockObject $knownUserService;
	private IConfig&MockObject $config;
	private IFactory&MockObject $languageFactory;
	private Principal $connector;

	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->proxyMapper = $this->createMock(ProxyMapper::class);
		$this->knownUserService = $this->createMock(KnownUserService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->languageFactory = $this->createMock(IFactory::class);

		$this->connector = new Principal(
			$this->userManager,
			$this->groupManager,
			$this->accountManager,
			$this->shareManager,
			$this->userSession,
			$this->appManager,
			$this->proxyMapper,
			$this->knownUserService,
			$this->config,
			$this->languageFactory
		);
	}

	public function testGetPrincipalsByPrefixWithoutPrefix(): void {
		$response = $this->connector->getPrincipalsByPrefix('');
		$this->assertSame([], $response);
	}

	public function testGetPrincipalsByPrefixWithUsers(): void {
		$fooUser = $this->createMock(IUser::class);
		$fooUser
			->expects($this->once())
			->method('getUID')
			->willReturn('foo');
		$fooUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Dr. Foo-Bar');
		$fooUser
			->expects($this->once())
			->method('getSystemEMailAddress')
			->willReturn('');
		$barUser = $this->createMock(IUser::class);
		$barUser
			->expects($this->once())
			->method('getUID')
			->willReturn('bar');
		$barUser
			->expects($this->once())
			->method('getSystemEMailAddress')
			->willReturn('bar@nextcloud.com');
		$barUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('bar');
		$this->userManager
			->expects($this->once())
			->method('search')
			->with('')
			->willReturn([$fooUser, $barUser]);

		$this->languageFactory
			->expects($this->exactly(2))
			->method('getUserLanguage')
			->willReturnMap([
				[$fooUser, 'de'],
				[$barUser, 'en'],
			]);

		$fooAccountPropertyCollection = $this->createMock(IAccountPropertyCollection::class);
		$fooAccountPropertyCollection->expects($this->once())
			->method('getProperties')
			->willReturn([]);
		$fooAccount = $this->createMock(IAccount::class);
		$fooAccount->expects($this->once())
			->method('getPropertyCollection')
			->with(IAccountManager::COLLECTION_EMAIL)
			->willReturn($fooAccountPropertyCollection);

		$emailPropertyOne = $this->createMock(IAccountProperty::class);
		$emailPropertyOne->method('getLocallyVerified')
			->willReturn(IAccountManager::VERIFIED);
		$emailPropertyOne->expects($this->once())
			->method('getValue')
			->willReturn('alias@nextcloud.com');
		$emailPropertyTwo = $this->createMock(IAccountProperty::class);
		$emailPropertyTwo->method('getLocallyVerified')
			->willReturn(IAccountManager::VERIFIED);
		$emailPropertyTwo->expects($this->once())
			->method('getValue')
			->willReturn('alias2@nextcloud.com');
		$emailPropertyNotVerified = $this->createMock(IAccountProperty::class);
		$emailPropertyNotVerified->method('getLocallyVerified')
			->willReturn(IAccountManager::NOT_VERIFIED);
		$emailPropertyNotVerified->expects($this->never())
			->method('getValue');
		$emailPropertyInProgress = $this->createMock(IAccountProperty::class);
		$emailPropertyInProgress->method('getLocallyVerified')
			->willReturn(IAccountManager::VERIFICATION_IN_PROGRESS);
		$emailPropertyInProgress->expects($this->never())
			->method('getValue');

		$barAccountPropertyCollection = $this->createMock(IAccountPropertyCollection::class);
		$barAccountPropertyCollection->expects($this->once())
			->method('getProperties')
			->willReturn([$emailPropertyOne, $emailPropertyNotVerified, $emailPropertyTwo, $emailPropertyInProgress]);
		$barAccount = $this->createMock(IAccount::class);
		$barAccount->expects($this->once())
			->method('getPropertyCollection')
			->with(IAccountManager::COLLECTION_EMAIL)
			->willReturn($barAccountPropertyCollection);

		$this->accountManager
			->expects($this->exactly(2))
			->method('getAccount')
			->willReturnMap([
				[$fooUser, $fooAccount],
				[$barUser, $barAccount],
			]);

		$expectedResponse = [
			0 => [
				'uri' => 'principals/users/foo',
				'{DAV:}displayname' => 'Dr. Foo-Bar',
				'{urn:ietf:params:xml:ns:caldav}calendar-user-type' => 'INDIVIDUAL',
				'{http://nextcloud.com/ns}language' => 'de',
			],
			1 => [
				'uri' => 'principals/users/bar',
				'{DAV:}displayname' => 'bar',
				'{urn:ietf:params:xml:ns:caldav}calendar-user-type' => 'INDIVIDUAL',
				'{http://nextcloud.com/ns}language' => 'en',
				'{http://sabredav.org/ns}email-address' => 'bar@nextcloud.com',
				'{DAV:}alternate-URI-set' => ['mailto:alias@nextcloud.com', 'mailto:alias2@nextcloud.com']
			]
		];
		$response = $this->connector->getPrincipalsByPrefix('principals/users');
		$this->assertSame($expectedResponse, $response);
	}

	public function testGetPrincipalsByPrefixEmpty(): void {
		$this->userManager
			->expects($this->once())
			->method('search')
			->with('')
			->willReturn([]);

		$response = $this->connector->getPrincipalsByPrefix('principals/users');
		$this->assertSame([], $response);
	}

	public function testGetPrincipalsByPathWithoutMail(): void {
		$fooUser = $this->createMock(IUser::class);
		$fooUser
			->expects($this->once())
			->method('getUID')
			->willReturn('foo');
		$fooUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('foo');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($fooUser);

		$this->languageFactory
			->expects($this->once())
			->method('getUserLanguage')
			->with($fooUser)
			->willReturn('de');

		$expectedResponse = [
			'uri' => 'principals/users/foo',
			'{DAV:}displayname' => 'foo',
			'{urn:ietf:params:xml:ns:caldav}calendar-user-type' => 'INDIVIDUAL',
			'{http://nextcloud.com/ns}language' => 'de'
		];
		$response = $this->connector->getPrincipalByPath('principals/users/foo');
		$this->assertSame($expectedResponse, $response);
	}

	public function testGetPrincipalsByPathWithMail(): void {
		$fooUser = $this->createMock(IUser::class);
		$fooUser
			->expects($this->once())
			->method('getSystemEMailAddress')
			->willReturn('foo@nextcloud.com');
		$fooUser
			->expects($this->once())
			->method('getUID')
			->willReturn('foo');
		$fooUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('foo');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($fooUser);

		$this->languageFactory
			->expects($this->once())
			->method('getUserLanguage')
			->with($fooUser)
			->willReturn('de');

		$expectedResponse = [
			'uri' => 'principals/users/foo',
			'{DAV:}displayname' => 'foo',
			'{urn:ietf:params:xml:ns:caldav}calendar-user-type' => 'INDIVIDUAL',
			'{http://nextcloud.com/ns}language' => 'de',
			'{http://sabredav.org/ns}email-address' => 'foo@nextcloud.com',
		];
		$response = $this->connector->getPrincipalByPath('principals/users/foo');
		$this->assertSame($expectedResponse, $response);
	}

	public function testGetPrincipalsByPathWithUnverifiedAdditionalMails(): void {
		$fooUser = $this->createMock(IUser::class);
		$fooUser->method('getSystemEMailAddress')
			->willReturn('foo@nextcloud.com');
		$fooUser->method('getUID')
			->willReturn('foo');
		$fooUser->method('getDisplayName')
			->willReturn('foo');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($fooUser);

		$this->languageFactory
			->method('getUserLanguage')
			->with($fooUser)
			->willReturn('de');

		$notVerified = $this->createMock(IAccountProperty::class);
		$notVerified->method('getLocallyVerified')
			->willReturn(IAccountManager::NOT_VERIFIED);
		$notVerified->method('getValue')
			->willReturn('bar@nextcloud.com');
		$inProgress = $this->createMock(IAccountProperty::class);
		$inProgress->method('getLocallyVerified')
			->willReturn(IAccountManager::VERIFICATION_IN_PROGRESS);
		$inProgress->method('getValue')
			->willReturn('baz@nextcloud.com');
		$collection = $this->createMock(IAccountPropertyCollection::class);
		$collection->method('getProperties')
			->willReturn([$notVerified, $inProgress]);
		$account = $this->createMock(IAccount::class);
		$account->method('getPropertyCollection')
			->with(IAccountManager::COLLECTION_EMAIL)
			->willReturn($collection);
		$this->accountManager
			->expects($this->once())
			->method('getAccount')
			->with($fooUser)
			->willReturn($account);

		$expectedResponse = [
			'uri' => 'principals/users/foo',
			'{DAV:}displayname' => 'foo',
			'{urn:ietf:params:xml:ns:caldav}calendar-user-type' => 'INDIVIDUAL',
			'{http://nextcloud.com/ns}language' => 'de',
			'{http://sabredav.org/ns}email-address' => 'foo@nextcloud.com',
		];
		$response = $this->connector->getPrincipalByPath('principals/users/foo');
		$this->assertSame($expectedResponse, $response);
	}

	public function testGetPrincipalsByPathEmpty(): void {
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn(null);

		$response = $this->connector->getPrincipalByPath('principals/users/foo');
		$this->assertNull($response);
	}

	public function testGetGroupMemberSet(): void {
		$response = $this->connector->getGroupMemberSet('principals/users/foo');
		$this->assertSame([], $response);
	}

	public function testGetGroupMemberSetEmpty(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Principal not found');

		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn(null);

		$this->connector->getGroupMemberSet('principals/users/foo/calendar-proxy-read');
	}

	public function testGetGroupMemberSetProxyRead(): void {
		$fooUser = $this->createMock(User::class);
		$fooUser
			->expects($this->once())
			->method('getUID')
			->willReturn('foo');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($fooUser);

		$proxy1 = new Proxy();
		$proxy1->setProxyId('proxyId1');
		$proxy1->setPermissions(1);

		$proxy2 = new Proxy();
		$proxy2->setProxyId('proxyId2');
		$proxy2->setPermissions(3);

		$proxy3 = new Proxy();
		$proxy3->setProxyId('proxyId3');
		$proxy3->setPermissions(3);

		$this->proxyMapper->expects($this->once())
			->method('getProxiesOf')
			->with('principals/users/foo')
			->willReturn([$proxy1, $proxy2, $proxy3]);

		$this->assertEquals(['proxyId1'], $this->connector->getGroupMemberSet('principals/users/foo/calendar-proxy-read'));
	}

	public function testGetGroupMemberSetProxyWrite(): void {
		$fooUser = $this->createMock(User::class);
		$fooUser
			->expects($this->once())
			->method('getUID')
			->willReturn('foo');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($fooUser);

		$proxy1 = new Proxy();
		$proxy1->setProxyId('proxyId1');
		$proxy1->setPermissions(1);

		$proxy2 = new Proxy();
		$proxy2->setProxyId('proxyId2');
		$proxy2->setPermissions(3);

		$proxy3 = new Proxy();
		$proxy3->setProxyId('proxyId3');
		$proxy3->setPermissions(3);

		$this->proxyMapper->expects($this->once())
			->method('getProxiesOf')
			->with('principals/users/foo')
			->willReturn([$proxy1, $proxy2, $proxy3]);

		$this->assertEquals(['proxyId2', 'proxyId3'], $this->connector->getGroupMemberSet('principals/users/foo/calendar-proxy-write'));
	}

	public function testGetGroupMembership(): void {
		$fooUser = $this->createMock(User::class);
		$group1 = $this->createMock(IGroup::class);
		$group1->expects($this->once())
			->method('getGID')
			->willReturn('group1');
		$group2 = $this->createMock(IGroup::class);
		$group2->expects($this->once())
			->method('getGID')
			->willReturn('foo/bar');
		$this->userManager
			->expects($this->exactly(2))
			->method('get')
			->with('foo')
			->willReturn($fooUser);
		$this->groupManager
			->expects($this->once())
			->method('getUserGroups')
			->with($fooUser)
			->willReturn([
				$group1,
				$group2,
			]);

		$proxy1 = new Proxy();
		$proxy1->setOwnerId('proxyId1');
		$proxy1->setPermissions(1);

		$proxy2 = new Proxy();
		$proxy2->setOwnerId('proxyId2');
		$proxy2->setPermissions(3);

		$this->proxyMapper->expects($this->once())
			->method('getProxiesFor')
			->with('principals/users/foo')
			->willReturn([$proxy1, $proxy2]);

		$expectedResponse = [
			'principals/groups/group1',
			'principals/groups/foo%2Fbar',
			'proxyId1/calendar-proxy-read',
			'proxyId2/calendar-proxy-write',
		];
		$response = $this->connector->getGroupMembership('principals/users/foo');
		$this->assertSame($expectedResponse, $response);
	}

	public function testGetGroupMembershipEmpty(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Principal not found');

		$this->userManager
			->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn(null);

		$this->connector->getGroupMembership('principals/users/foo');
	}

	public function testSetGroupMembership(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Setting members of the group is not supported yet');

		$this->connector->setGroupMemberSet('principals/users/foo', ['foo']);
	}

	public function testSetGroupMembershipProxy(): void {
		$fooUser = $this->createMock(User::class);
		$fooUser
			->expects($this->once())
			->method('getUID')
			->willReturn('foo');
		$barUser = $this->createMock(User::class);
		$barUser
			->expects($this->once())
			->method('getUID')
			->willReturn('bar');
		$this->userManager
			->expects($this->exactly(2))
			->method('get')
			->willReturnMap([
				['foo', $fooUser],
				['bar', $barUser],
			]);

		$this->proxyMapper->expects($this->once())
			->method('getProxiesOf')
			->with('principals/users/foo')
			->willReturn([]);

		$this->proxyMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function ($proxy) {
				/** @var Proxy $proxy */
				if ($proxy->getOwnerId() !== 'principals/users/foo') {
					return false;
				}
				if ($proxy->getProxyId() !== 'principals/users/bar') {
					return false;
				}
				if ($proxy->getPermissions() !== 3) {
					return false;
				}

				return true;
			}));
		$auditEvents = $this->captureAuditEvents();

		$this->connector->setGroupMemberSet('principals/users/foo/calendar-proxy-write', ['principals/users/bar']);

		$this->assertDelegationAuditEvents([
			['dav.calendar_delegation.granted', 'granted', 'write'],
		], $auditEvents);
	}

	/**
	 * @return \ArrayObject<int, CriticalActionPerformedEvent>
	 */
	private function captureAuditEvents(): \ArrayObject {
		$auditEvents = new \ArrayObject();
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event) use ($auditEvents): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditEvents[] = $event;
				}
			});
		$this->overwriteService(IEventDispatcher::class, $eventDispatcher);
		return $auditEvents;
	}

	/**
	 * @param list<array{0: string, 1: string, 2: string}> $expected operation, action and access per entry
	 * @param \ArrayObject<int, CriticalActionPerformedEvent> $auditEvents
	 */
	private function assertDelegationAuditEvents(array $expected, \ArrayObject $auditEvents): void {
		$this->assertCount(count($expected), $auditEvents);
		foreach (array_values($expected) as $i => [$operation, $action, $access]) {
			$this->assertSame($operation, $auditEvents[$i]->getOperation());
			$this->assertSame('Calendar delegation of "%s" to "%s" with %s access was ' . $action, $auditEvents[$i]->getLogMessage());
			$this->assertSame([
				'owner' => 'principals/users/foo',
				'delegate' => 'principals/users/bar',
				'access' => $access,
			], $auditEvents[$i]->getParameters());
		}
	}

	private function mockFooAndBarUsers(): void {
		$fooUser = $this->createMock(User::class);
		$fooUser->method('getUID')->willReturn('foo');
		$barUser = $this->createMock(User::class);
		$barUser->method('getUID')->willReturn('bar');
		$this->userManager->method('get')->willReturnMap([
			['foo', $fooUser],
			['bar', $barUser],
		]);
	}

	private function createProxy(int $permissions): Proxy {
		$proxy = new Proxy();
		$proxy->setId(7);
		$proxy->setOwnerId('principals/users/foo');
		$proxy->setProxyId('principals/users/bar');
		$proxy->setPermissions($permissions);
		return $proxy;
	}

	public function testSetGroupMembershipProxyUpgradesReadToWrite(): void {
		$this->mockFooAndBarUsers();
		$this->proxyMapper->method('getProxiesOf')->willReturn([$this->createProxy(ProxyMapper::PERMISSION_READ)]);
		$this->proxyMapper->expects($this->once())->method('update');
		$auditEvents = $this->captureAuditEvents();

		$this->connector->setGroupMemberSet('principals/users/foo/calendar-proxy-write', ['principals/users/bar']);

		$this->assertDelegationAuditEvents([
			['dav.calendar_delegation.granted', 'granted', 'write'],
		], $auditEvents);
	}

	public function testSetGroupMembershipProxyWithoutChangeDoesNotLog(): void {
		$this->mockFooAndBarUsers();
		$this->proxyMapper->method('getProxiesOf')->willReturn([$this->createProxy(ProxyMapper::PERMISSION_READ | ProxyMapper::PERMISSION_WRITE)]);
		$auditEvents = $this->captureAuditEvents();

		$this->connector->setGroupMemberSet('principals/users/foo/calendar-proxy-read', ['principals/users/bar']);

		$this->assertCount(0, $auditEvents);
	}

	public function testSetGroupMembershipProxyRevokesRemovedDelegate(): void {
		$this->mockFooAndBarUsers();
		$proxy = $this->createProxy(ProxyMapper::PERMISSION_READ);
		$this->proxyMapper->method('getProxiesOf')->willReturn([$proxy]);
		$this->proxyMapper->expects($this->once())->method('delete')->with($proxy);
		$auditEvents = $this->captureAuditEvents();

		$this->connector->setGroupMemberSet('principals/users/foo/calendar-proxy-read', []);

		$this->assertDelegationAuditEvents([
			['dav.calendar_delegation.revoked', 'revoked', 'read'],
		], $auditEvents);
	}

	public function testUpdatePrincipal(): void {
		$this->assertSame(0, $this->connector->updatePrincipal('foo', new PropPatch([])));
	}

	public function testSearchPrincipalsWithEmptySearchProperties(): void {
		$this->assertSame([], $this->connector->searchPrincipals('principals/users', []));
	}

	public function testSearchPrincipalsWithWrongPrefixPath(): void {
		$this->assertSame([], $this->connector->searchPrincipals('principals/groups',
			['{http://sabredav.org/ns}email-address' => 'foo']));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'searchPrincipalsDataProvider')]
	public function testSearchPrincipals(bool $sharingEnabled, bool $groupsOnly, string $test, array $result): void {
		$this->shareManager->expects($this->once())
			->method('shareAPIEnabled')
			->willReturn($sharingEnabled);

		$getUserGroupIdsReturnMap = [];

		if ($sharingEnabled) {
			$this->shareManager->expects($this->once())
				->method('allowEnumeration')
				->willReturn(true);

			$this->shareManager->expects($this->once())
				->method('shareWithGroupMembersOnly')
				->willReturn($groupsOnly);

			if ($groupsOnly) {
				$user = $this->createMock(IUser::class);
				$this->userSession->expects($this->atLeastOnce())
					->method('getUser')
					->willReturn($user);

				$getUserGroupIdsReturnMap[] = [$user, ['group1', 'group2', 'group5']];
			}
		} else {
			$this->config->expects($this->never())
				->method('getAppValue');
			$this->shareManager->expects($this->never())
				->method('shareWithGroupMembersOnly');
			$this->groupManager->expects($this->never())
				->method($this->anything());
		}

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');
		$user4 = $this->createMock(IUser::class);
		$user4->method('getUID')->willReturn('user4');

		if ($sharingEnabled) {
			$this->userManager->expects($this->once())
				->method('getByEmail')
				->with('user@example.com')
				->willReturn([$user2, $user3]);

			$this->userManager->expects($this->once())
				->method('searchDisplayName')
				->with('User 12')
				->willReturn([$user3, $user4]);
		} else {
			$this->userManager->expects($this->never())
				->method('getByEmail');

			$this->userManager->expects($this->never())
				->method('searchDisplayName');
		}

		if ($sharingEnabled && $groupsOnly) {
			$getUserGroupIdsReturnMap[] = [$user2, ['group1', 'group3']];
			$getUserGroupIdsReturnMap[] = [$user3, ['group3', 'group4']];
			$getUserGroupIdsReturnMap[] = [$user4, ['group4', 'group5']];
		}

		$this->groupManager->expects($this->any())
			->method('getUserGroupIds')
			->willReturnMap($getUserGroupIdsReturnMap);

		$this->assertEquals($result, $this->connector->searchPrincipals('principals/users',
			['{http://sabredav.org/ns}email-address' => 'user@example.com',
				'{DAV:}displayname' => 'User 12'], $test));
	}

	public static function searchPrincipalsDataProvider(): array {
		return [
			[true, false, 'allof', ['principals/users/user3']],
			[true, false, 'anyof', ['principals/users/user2', 'principals/users/user3', 'principals/users/user4']],
			[true, true, 'allof', []],
			[true, true, 'anyof', ['principals/users/user2', 'principals/users/user4']],
			[false, false, 'allof', []],
			[false, false, 'anyof', []],
		];
	}

	public function testSearchPrincipalByCalendarUserAddressSet(): void {
		$this->shareManager->expects($this->exactly(2))
			->method('shareAPIEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->exactly(2))
			->method('allowEnumeration')
			->willReturn(true);

		$this->shareManager->expects($this->exactly(2))
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');

		$this->userManager->expects($this->once())
			->method('getByEmail')
			->with('user@example.com')
			->willReturn([$user2, $user3]);

		$this->assertEquals([
			'principals/users/user2',
			'principals/users/user3',
		], $this->connector->searchPrincipals('principals/users',
			['{urn:ietf:params:xml:ns:caldav}calendar-user-address-set' => 'user@example.com']));
	}

	public function testSearchPrincipalWithEnumerationDisabledDisplayname(): void {
		$this->shareManager->expects($this->once())
			->method('shareAPIEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('allowEnumeration')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('allowEnumerationFullMatch')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('matchDisplayName')
			->willReturn(true);

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user2->method('getDisplayName')->willReturn('User 2');
		$user2->method('getSystemEMailAddress')->willReturn('user2@foo.bar');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');
		$user3->method('getDisplayName')->willReturn('User 22');
		$user3->method('getSystemEMailAddress')->willReturn('user2@foo.bar123');
		$user4 = $this->createMock(IUser::class);
		$user4->method('getUID')->willReturn('user4');
		$user4->method('getDisplayName')->willReturn('User 222');
		$user4->method('getSystemEMailAddress')->willReturn('user2@foo.bar456');

		$this->userManager->expects($this->once())
			->method('searchDisplayName')
			->with('User 2')
			->willReturn([$user2, $user3, $user4]);

		$this->assertEquals(['principals/users/user2'], $this->connector->searchPrincipals('principals/users',
			['{DAV:}displayname' => 'User 2']));
	}

	public function testSearchPrincipalWithEnumerationDisabledDisplaynameOnFullMatch(): void {
		$this->shareManager->expects($this->once())
			->method('shareAPIEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('allowEnumeration')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('allowEnumerationFullMatch')
			->willReturn(false);

		$this->assertEquals([], $this->connector->searchPrincipals('principals/users',
			['{DAV:}displayname' => 'User 2']));
	}

	public function testSearchPrincipalWithEnumerationDisabledEmail(): void {
		$this->shareManager->expects($this->once())
			->method('shareAPIEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('allowEnumeration')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('allowEnumerationFullMatch')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('matchEmail')
			->willReturn(true);

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user2->method('getDisplayName')->willReturn('User 2');
		$user2->method('getSystemEMailAddress')->willReturn('user2@foo.bar');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');
		$user2->method('getDisplayName')->willReturn('User 22');
		$user2->method('getSystemEMailAddress')->willReturn('user2@foo.bar123');
		$user4 = $this->createMock(IUser::class);
		$user4->method('getUID')->willReturn('user4');
		$user2->method('getDisplayName')->willReturn('User 222');
		$user2->method('getSystemEMailAddress')->willReturn('user2@foo.bar456');

		$this->userManager->expects($this->once())
			->method('getByEmail')
			->with('user2@foo.bar')
			->willReturn([$user2]);

		$this->assertEquals(['principals/users/user2'], $this->connector->searchPrincipals('principals/users',
			['{http://sabredav.org/ns}email-address' => 'user2@foo.bar']));
	}

	public function testSearchPrincipalWithEnumerationDisabledEmailOnFullMatch(): void {
		$this->shareManager->expects($this->once())
			->method('shareAPIEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('allowEnumeration')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$this->shareManager->expects($this->once())
			->method('allowEnumerationFullMatch')
			->willReturn(false);

		$this->assertEquals([], $this->connector->searchPrincipals('principals/users',
			['{http://sabredav.org/ns}email-address' => 'user2@foo.bar']));
	}

	public function testSearchPrincipalWithEnumerationLimitedDisplayname(): void {
		$this->shareManager->expects($this->once())
			->method('shareAPIEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('allowEnumeration')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('limitEnumerationToGroups')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user2->method('getDisplayName')->willReturn('User 2');
		$user2->method('getSystemEMailAddress')->willReturn('user2@foo.bar');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');
		$user3->method('getDisplayName')->willReturn('User 22');
		$user3->method('getSystemEMailAddress')->willReturn('user2@foo.bar123');
		$user4 = $this->createMock(IUser::class);
		$user4->method('getUID')->willReturn('user4');
		$user4->method('getDisplayName')->willReturn('User 222');
		$user4->method('getSystemEMailAddress')->willReturn('user2@foo.bar456');

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($user2);

		$this->groupManager->expects($this->exactly(4))
			->method('getUserGroupIds')
			->willReturnMap([
				[$user2, ['group1']],
				[$user3, ['group1']],
				[$user4, ['group2']],
			]);

		$this->userManager->expects($this->once())
			->method('searchDisplayName')
			->with('User')
			->willReturn([$user2, $user3, $user4]);

		$this->assertEquals([
			'principals/users/user2',
			'principals/users/user3',
		], $this->connector->searchPrincipals('principals/users',
			['{DAV:}displayname' => 'User']));
	}

	public function testSearchPrincipalWithEnumerationLimitedMail(): void {
		$this->shareManager->expects($this->once())
			->method('shareAPIEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('allowEnumeration')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('limitEnumerationToGroups')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user2->method('getDisplayName')->willReturn('User 2');
		$user2->method('getSystemEMailAddress')->willReturn('user2@foo.bar');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');
		$user3->method('getDisplayName')->willReturn('User 22');
		$user3->method('getSystemEMailAddress')->willReturn('user2@foo.bar123');
		$user4 = $this->createMock(IUser::class);
		$user4->method('getUID')->willReturn('user4');
		$user4->method('getDisplayName')->willReturn('User 222');
		$user4->method('getSystemEMailAddress')->willReturn('user2@foo.bar456');

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($user2);

		$this->groupManager->expects($this->exactly(4))
			->method('getUserGroupIds')
			->willReturnMap([
				[$user2, ['group1']],
				[$user3, ['group1']],
				[$user4, ['group2']],
			]);

		$this->userManager->expects($this->once())
			->method('getByEmail')
			->with('user')
			->willReturn([$user2, $user3, $user4]);

		$this->assertEquals([
			'principals/users/user2',
			'principals/users/user3'
		], $this->connector->searchPrincipals('principals/users',
			['{http://sabredav.org/ns}email-address' => 'user']));
	}

	private function createSearchUser(string $uid, string $searchValue): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($searchValue);
		$user->method('getSystemEMailAddress')->willReturn($searchValue);
		return $user;
	}

	public static function searchPrincipalWithEnumerationRestrictionsDataProvider(): array {
		$cases = [];
		foreach (['{DAV:}displayname', '{http://sabredav.org/ns}email-address'] as $property) {
			// phone book restriction only: phone book matches and full matches
			$cases[] = [$property, false, true, true, ['principals/users/bob', 'principals/users/dave']];
			$cases[] = [$property, false, true, false, ['principals/users/bob']];
			// phone book and group restriction: phone book matches and common groups
			$cases[] = [$property, true, true, false, ['principals/users/bob', 'principals/users/carol']];
			// group restriction only: common groups
			$cases[] = [$property, true, false, false, ['principals/users/carol']];
			// no restriction: everybody
			$cases[] = [$property, false, false, false, ['principals/users/bob', 'principals/users/carol', 'principals/users/dave']];
		}
		return $cases;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'searchPrincipalWithEnumerationRestrictionsDataProvider')]
	public function testSearchPrincipalWithEnumerationRestrictions(string $property, bool $limitGroup, bool $limitPhone, bool $fullMatch, array $expected): void {
		$this->shareManager->method('shareAPIEnabled')->willReturn(true);
		$this->shareManager->method('allowEnumeration')->willReturn(true);
		$this->shareManager->method('limitEnumerationToGroups')->willReturn($limitGroup);
		$this->shareManager->method('limitEnumerationToPhone')->willReturn($limitPhone);
		$this->shareManager->method('allowEnumerationFullMatch')->willReturn($fullMatch);
		$this->shareManager->method('matchDisplayName')->willReturn(true);
		$this->shareManager->method('matchEmail')->willReturn(true);
		$this->shareManager->method('shareWithGroupMembersOnly')->willReturn(false);

		$alice = $this->createSearchUser('alice', 'alice');
		$bob = $this->createSearchUser('bob', 'bob');
		$carol = $this->createSearchUser('carol', 'carol');
		$dave = $this->createSearchUser('dave', 'dave');
		$this->userSession->method('getUser')->willReturn($alice);

		$this->userManager->method('searchDisplayName')->with('dave')->willReturn([$bob, $carol, $dave]);
		$this->userManager->method('getByEmail')->with('dave')->willReturn([$bob, $carol, $dave]);

		$this->knownUserService->method('isKnownToUser')
			->willReturnCallback(static fn (string $knownTo, string $contact): bool => $knownTo === 'alice' && $contact === 'bob');

		$this->groupManager->method('getUserGroupIds')->willReturnMap([
			[$alice, ['group1']],
			[$bob, ['group2']],
			[$carol, ['group1']],
			[$dave, ['group2']],
		]);

		$this->assertEquals($expected, $this->connector->searchPrincipals('principals/users', [$property => 'dave']));
	}

	public static function searchPrincipalFullMatchFieldsDataProvider(): array {
		$cases = [];
		foreach ([false, true] as $allowEnumeration) {
			$cases[] = ['{DAV:}displayname', $allowEnumeration, true, false, ['principals/users/dave']];
			$cases[] = ['{DAV:}displayname', $allowEnumeration, false, true, []];
			$cases[] = ['{http://sabredav.org/ns}email-address', $allowEnumeration, false, true, ['principals/users/dave']];
			$cases[] = ['{http://sabredav.org/ns}email-address', $allowEnumeration, true, false, []];
		}
		return $cases;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'searchPrincipalFullMatchFieldsDataProvider')]
	public function testSearchPrincipalOnlyFullMatchesAllowedFields(string $property, bool $allowEnumeration, bool $matchDisplayName, bool $matchEmail, array $expected): void {
		$this->shareManager->method('shareAPIEnabled')->willReturn(true);
		$this->shareManager->method('allowEnumeration')->willReturn($allowEnumeration);
		$this->shareManager->method('limitEnumerationToGroups')->willReturn(true);
		$this->shareManager->method('allowEnumerationFullMatch')->willReturn(true);
		$this->shareManager->method('matchDisplayName')->willReturn($matchDisplayName);
		$this->shareManager->method('matchEmail')->willReturn($matchEmail);

		$dave = $this->createSearchUser('dave', 'dave');
		$this->userSession->method('getUser')->willReturn($this->createSearchUser('alice', 'alice'));
		$this->userManager->method('searchDisplayName')->with('dave')->willReturn([$dave]);
		$this->userManager->method('getByEmail')->with('dave')->willReturn([$dave]);
		$this->groupManager->method('getUserGroupIds')->willReturn([]);

		$this->assertEquals($expected, $this->connector->searchPrincipals('principals/users', [$property => 'dave']));
	}

	public static function searchPrincipalWithGroupMembersOnlyExcludedGroupsDataProvider(): array {
		$cases = [];
		foreach (['{DAV:}displayname', '{http://sabredav.org/ns}email-address'] as $property) {
			foreach ([false, true] as $limitGroup) {
				$cases[] = [$property, $limitGroup, [], ['principals/users/bob', 'principals/users/carol']];
				$cases[] = [$property, $limitGroup, ['everyone'], ['principals/users/carol']];
				$cases[] = [$property, $limitGroup, ['everyone', 'group1'], []];
			}
		}
		return $cases;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'searchPrincipalWithGroupMembersOnlyExcludedGroupsDataProvider')]
	public function testSearchPrincipalWithGroupMembersOnlyExcludedGroups(string $property, bool $limitGroup, array $excludedGroups, array $expected): void {
		$this->shareManager->method('shareAPIEnabled')->willReturn(true);
		$this->shareManager->method('allowEnumeration')->willReturn(true);
		$this->shareManager->method('limitEnumerationToGroups')->willReturn($limitGroup);
		$this->shareManager->method('limitEnumerationToPhone')->willReturn(false);
		$this->shareManager->method('allowEnumerationFullMatch')->willReturn(false);
		$this->shareManager->method('shareWithGroupMembersOnly')->willReturn(true);
		$this->shareManager->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn($excludedGroups);

		$alice = $this->createSearchUser('alice', 'alice');
		$bob = $this->createSearchUser('bob', 'bob');
		$carol = $this->createSearchUser('carol', 'carol');
		$this->userSession->method('getUser')->willReturn($alice);

		$this->userManager->method('searchDisplayName')->with('o')->willReturn([$bob, $carol]);
		$this->userManager->method('getByEmail')->with('o')->willReturn([$bob, $carol]);

		$this->groupManager->method('getUserGroupIds')->willReturnMap([
			[$alice, ['everyone', 'group1']],
			[$bob, ['everyone']],
			[$carol, ['everyone', 'group1']],
		]);

		$this->assertEquals($expected, $this->connector->searchPrincipals('principals/users', [$property => 'o']));
	}

	public function testFindByUriSharingApiDisabled(): void {
		$this->shareManager->expects($this->once())
			->method('shareApiEnabled')
			->willReturn(false);

		$this->assertEquals(null, $this->connector->findByUri('mailto:user@foo.com', 'principals/users'));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'findByUriWithGroupRestrictionDataProvider')]
	public function testFindByUriWithGroupRestriction(string $uri, string $email, ?string $expects): void {
		$this->shareManager->expects($this->once())
			->method('shareApiEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(true);

		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');

		$this->userManager->expects($this->once())
			->method('getByEmail')
			->with($email)
			->willReturn([$email === 'user2@foo.bar' ? $user2 : $user3]);

		if ($email === 'user2@foo.bar') {
			$this->groupManager->expects($this->exactly(2))
				->method('getUserGroupIds')
				->willReturnMap([
					[$user, ['group1', 'group2']],
					[$user2, ['group1', 'group3']],
				]);
		} else {
			$this->groupManager->expects($this->exactly(2))
				->method('getUserGroupIds')
				->willReturnMap([
					[$user, ['group1', 'group2']],
					[$user3, ['group3', 'group3']],
				]);
		}

		$this->assertEquals($expects, $this->connector->findByUri($uri, 'principals/users'));
	}

	public static function findByUriWithGroupRestrictionDataProvider(): array {
		return [
			['mailto:user2@foo.bar', 'user2@foo.bar', 'principals/users/user2'],
			['mailto:user3@foo.bar', 'user3@foo.bar', null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'findByUriWithoutGroupRestrictionDataProvider')]
	public function testFindByUriWithoutGroupRestriction(string $uri, string $email, string $expects): void {
		$this->shareManager->expects($this->once())
			->method('shareApiEnabled')
			->willReturn(true);

		$this->shareManager->expects($this->once())
			->method('shareWithGroupMembersOnly')
			->willReturn(false);

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$user3 = $this->createMock(IUser::class);
		$user3->method('getUID')->willReturn('user3');

		$this->userManager->expects($this->once())
			->method('getByEmail')
			->with($email)
			->willReturn([$email === 'user2@foo.bar' ? $user2 : $user3]);

		$this->assertEquals($expects, $this->connector->findByUri($uri, 'principals/users'));
	}

	public static function findByUriWithoutGroupRestrictionDataProvider(): array {
		return [
			['mailto:user2@foo.bar', 'user2@foo.bar', 'principals/users/user2'],
			['mailto:user3@foo.bar', 'user3@foo.bar', 'principals/users/user3'],
		];
	}

	public function testFindByUriWithGroupRestrictionExcludedGroup(): void {
		$this->shareManager->method('shareApiEnabled')->willReturn(true);
		$this->shareManager->method('shareWithGroupMembersOnly')->willReturn(true);
		$this->shareManager->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn(['everyone']);

		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);
		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');
		$this->userManager->method('getByEmail')->with('user2@foo.bar')->willReturn([$user2]);
		$this->groupManager->method('getUserGroupIds')->willReturnMap([
			[$user, ['group1', 'everyone']],
			[$user2, ['group2', 'everyone']],
		]);

		$this->assertNull($this->connector->findByUri('mailto:user2@foo.bar', 'principals/users'));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'findByUriPrincipalDataProvider')]
	public function testFindByUriPrincipal(string $uri, bool $groupsOnly, ?string $expects): void {
		$this->shareManager->method('shareApiEnabled')->willReturn(true);
		$this->shareManager->method('shareWithGroupMembersOnly')->willReturn($groupsOnly);
		$this->shareManager->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn($groupsOnly ? ['everyone'] : []);

		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('user1');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$users = ['user1' => $currentUser];
		foreach (['user2', 'user3'] as $uid) {
			$users[$uid] = $this->createMock(IUser::class);
			$users[$uid]->method('getUID')->willReturn($uid);
		}
		$this->userManager->method('get')->willReturnCallback(fn (string $uid) => $users[$uid] ?? null);
		$this->groupManager->method('getUserGroupIds')->willReturnCallback(fn (IUser $user) => match ($user->getUID()) {
			'user1' => ['group1', 'everyone'],
			'user2' => ['group1', 'everyone'],
			'user3' => ['group3', 'everyone'],
		});
		$this->groupManager->method('get')->willReturnCallback(function (string $gid) {
			if (!in_array($gid, ['group1', 'group3', 'everyone'], true)) {
				return null;
			}
			$group = $this->createMock(IGroup::class);
			$group->method('getDisplayName')->willReturn($gid);
			return $group;
		});

		$this->assertSame($expects, $this->connector->findByUri($uri, ''));
	}

	public static function findByUriPrincipalDataProvider(): array {
		return [
			['principal:principals/users/user2', false, 'principals/users/user2'],
			['principal:principals/users/user3', false, 'principals/users/user3'],
			['principal:principals/users/unknown', false, null],
			['principal:principals/groups/group3', false, 'principals/groups/group3'],
			['principal:principals/groups/unknown', false, null],
			['principal:principals/users/user2', true, 'principals/users/user2'],
			['principal:principals/users/user3', true, null],
			['principal:principals/users/unknown', true, null],
			['principal:principals/groups/group1', true, 'principals/groups/group1'],
			['principal:principals/groups/group3', true, null],
			['principal:principals/groups/everyone', true, null],
		];
	}

	public function testGetEmailAddressesOfPrincipal(): void {
		$principal = [
			'{http://sabredav.org/ns}email-address' => 'bar@company.org',
			'{DAV:}alternate-URI-set' => [
				'/some/url',
				'mailto:foo@bar.com',
				'mailto:duplicate@example.com',
			],
			'{urn:ietf:params:xml:ns:caldav}calendar-user-address-set' => [
				'mailto:bernard@example.com',
				'mailto:bernard.desruisseaux@example.com',
			],
			'{http://calendarserver.org/ns/}email-address-set' => [
				'mailto:duplicate@example.com',
				'mailto:user@some.org',
			],
		];

		$expected = [
			'bar@company.org',
			'foo@bar.com',
			'duplicate@example.com',
			'bernard@example.com',
			'bernard.desruisseaux@example.com',
			'user@some.org',
		];
		$actual = $this->connector->getEmailAddressesOfPrincipal($principal);
		$this->assertEquals($expected, $actual);
	}
}
