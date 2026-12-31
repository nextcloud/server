<?php

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Provisioning_API\Tests\Controller;

use Exception;
use OC\Accounts\AccountProperty;
use OC\Accounts\AccountPropertyCollection;
use OC\Authentication\Token\RemoteWipe;
use OC\Group\DisplayNameCache as GroupDisplayNameCache;
use OC\Group\Manager;
use OC\KnownUser\KnownUserService;
use OC\PhoneNumberUtil;
use OC\SubAdmin;
use OCA\Provisioning_API\Controller\UsersController;
use OCA\Settings\Mailer\NewUserMailHelper;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\Accounts\IAccountPropertyCollection;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCSController;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\IUserFolder;
use OCP\Files\Storage\IStorage;
use OCP\Group\ISubAdmin;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IL10N;
use OCP\IPhoneNumberUtil;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Mail\IEMailTemplate;
use OCP\Security\Events\GenerateSecurePasswordEvent;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Test\TestCase;

#[Group(name: 'DB')]
class UsersControllerTest extends TestCase {
	protected IUserManager&MockObject $userManager;
	protected IConfig&MockObject $config;
	protected Manager&MockObject $groupManager;
	protected IUserSession&MockObject $userSession;
	protected LoggerInterface&MockObject $logger;
	protected UsersController&MockObject $api;
	protected IAccountManager&MockObject $accountManager;
	protected ISubAdmin&MockObject $subAdminManager;
	protected IURLGenerator&MockObject $urlGenerator;
	protected IRequest&MockObject $request;
	private IFactory&MockObject $l10nFactory;
	private NewUserMailHelper&MockObject $newUserMailHelper;
	private ISecureRandom&MockObject $secureRandom;
	private RemoteWipe&MockObject $remoteWipe;
	private KnownUserService&MockObject $knownUserService;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IRootFolder $rootFolder;
	private IPhoneNumberUtil $phoneNumberUtil;
	private IAppManager $appManager;
	private IAppConfig&MockObject $appConfig;
	private GroupDisplayNameCache&MockObject $groupDisplayNameCache;
	/** @var list<string> */
	private array $disabledProperties = [];

	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->groupManager = $this->createMock(Manager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->accountManager->method('isPropertyEnabled')
			->willReturnCallback(fn (string $property): bool => !in_array($property, $this->disabledProperties, true));
		$this->subAdminManager = $this->createMock(ISubAdmin::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->newUserMailHelper = $this->createMock(NewUserMailHelper::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->remoteWipe = $this->createMock(RemoteWipe::class);
		$this->knownUserService = $this->createMock(KnownUserService::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->phoneNumberUtil = new PhoneNumberUtil();
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->groupDisplayNameCache = $this->createMock(GroupDisplayNameCache::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $txt, array $replacement = []) => sprintf($txt, ...$replacement));
		$this->l10nFactory->method('get')->with('provisioning_api')->willReturn($l10n);

		$this->api = $this->getMockBuilder(UsersController::class)
			->setConstructorArgs([
				'provisioning_api',
				$this->request,
				$this->userManager,
				$this->config,
				$this->groupManager,
				$this->userSession,
				$this->accountManager,
				$this->subAdminManager,
				$this->l10nFactory,
				$this->rootFolder,
				$this->urlGenerator,
				$this->logger,
				$this->newUserMailHelper,
				$this->secureRandom,
				$this->remoteWipe,
				$this->knownUserService,
				$this->eventDispatcher,
				$this->phoneNumberUtil,
				$this->appManager,
				$this->appConfig,
				$this->groupDisplayNameCache,
				Server::get(ISetupManager::class),
			])
			->onlyMethods(['fillStorageInfo'])
			->getMock();
	}

	public function testGetUsersAsAdmin(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->once())
			->method('getUID')
			->willReturn('admin');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->willReturn(true);
		$this->userManager
			->expects($this->once())
			->method('search')
			->with('MyCustomSearch')
			->willReturn(['Admin' => [], 'Foo' => [], 'Bar' => []]);

		$expected = [
			'users' => [
				'Admin',
				'Foo',
				'Bar',
			],
		];
		$this->assertEquals($expected, $this->api->getUsers('MyCustomSearch')->getData());
	}

	public function testGetUsersAsSubAdmin(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->once())
			->method('getUID')
			->willReturn('subadmin');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->willReturn(false);
		$firstGroup = $this->getMockBuilder('OCP\IGroup')
			->disableOriginalConstructor()
			->getMock();
		$firstGroup
			->expects($this->once())
			->method('getGID')
			->willReturn('FirstGroup');
		$secondGroup = $this->getMockBuilder('OCP\IGroup')
			->disableOriginalConstructor()
			->getMock();
		$secondGroup
			->expects($this->once())
			->method('getGID')
			->willReturn('SecondGroup');
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdmin')
			->with($loggedInUser)
			->willReturn(true);
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->with($loggedInUser)
			->willReturn([$firstGroup, $secondGroup]);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->any())
			->method('displayNamesInGroup')->willReturnOnConsecutiveCalls(['AnotherUserInTheFirstGroup' => []], ['UserInTheSecondGroup' => []]);

		$expected = [
			'users' => [
				'AnotherUserInTheFirstGroup',
				'UserInTheSecondGroup',
			],
		];
		$this->assertEquals($expected, $this->api->getUsers('MyCustomSearch')->getData());
	}

	public function testGetUsersDetailsReturnsEmptyGroupsList(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->once())
			->method('getUID')
			->willReturn('admin');

		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($this->subAdminManager);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('isDelegatedAdmin')
			->with('admin')
			->willReturn(false);

		$this->userManager
			->expects($this->once())
			->method('search')
			->with('MyCustomSearch', 3, 0)
			->willReturn(['UID' => []]);

		$api = $this->getMockBuilder(UsersController::class)
			->setConstructorArgs([
				'provisioning_api',
				$this->request,
				$this->userManager,
				$this->config,
				$this->groupManager,
				$this->userSession,
				$this->accountManager,
				$this->subAdminManager,
				$this->l10nFactory,
				$this->rootFolder,
				$this->urlGenerator,
				$this->logger,
				$this->newUserMailHelper,
				$this->secureRandom,
				$this->remoteWipe,
				$this->knownUserService,
				$this->eventDispatcher,
				$this->phoneNumberUtil,
				$this->appManager,
				$this->appConfig,
				$this->groupDisplayNameCache,
				Server::get(ISetupManager::class),
			])
			->onlyMethods(['getUserData'])
			->getMock();

		$api->expects($this->once())
			->method('getUserData')
			->with('UID')
			->willReturn([
				'id' => 'UID',
				'groups' => [],
			]);

		$this->assertEquals([
			'users' => [
				'UID' => [
					'id' => 'UID',
					'groups' => [],
				],
			],
			'groups' => [],
		], $api->getUsersDetails('MyCustomSearch', 3)->getData());
	}

	private function createUserMock(string $uid, bool $enabled): MockObject&IUser {
		$mockUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$mockUser
			->method('getUID')
			->willReturn($uid);
		$mockUser
			->method('isEnabled')
			->willReturn($enabled);
		return $mockUser;
	}

	public function testGetDisabledUsersAsAdmin(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->once())
			->method('getUID')
			->willReturn('admin');
		$this->userSession
			->expects($this->atLeastOnce())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->willReturn(true);
		$this->userManager
			->expects($this->once())
			->method('getDisabledUsers')
			->with(3, 0, 'MyCustomSearch')
			->willReturn([
				$this->createUserMock('admin', false),
				$this->createUserMock('foo', false),
				$this->createUserMock('bar', false),
			]);

		$expected = [
			'users' => [
				'admin' => ['id' => 'admin'],
				'foo' => ['id' => 'foo'],
				'bar' => ['id' => 'bar'],
			],
		];
		$this->assertEquals($expected, $this->api->getDisabledUsersDetails('MyCustomSearch', 3)->getData());
	}

	public function testGetDisabledUsersDetailsSetsLinkHeaderWhenMoreResultsExist(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->method('getUID')
			->willReturn('admin');
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->method('isAdmin')
			->willReturn(true);
		$this->userManager
			->method('getDisabledUsers')
			->with(2, 0, 'MyCustomSearch')
			->willReturn([
				$this->createUserMock('foo', false),
				$this->createUserMock('bar', false),
			]);

		$this->request
			->method('getRequestUri')
			->willReturn('/ocs/v2.php/apps/provisioning_api/api/v1/users/disabled?search=MyCustomSearch&limit=2');
		$this->urlGenerator
			->method('getAbsoluteURL')
			->with('/ocs/v2.php/apps/provisioning_api/api/v1/users/disabled')
			->willReturn('https://cloud.example.com/ocs/v2.php/apps/provisioning_api/api/v1/users/disabled');

		$response = $this->api->getDisabledUsersDetails('MyCustomSearch', 2, 0);
		$this->assertSame(
			'<https://cloud.example.com/ocs/v2.php/apps/provisioning_api/api/v1/users/disabled?search=MyCustomSearch&limit=2&offset=2>; rel="next"',
			$response->getHeaders()['Link']
		);
	}

	public function testGetDisabledUsersAsSubAdmin(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->once())
			->method('getUID')
			->willReturn('subadmin');
		$this->userSession
			->expects($this->atLeastOnce())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->willReturn(false);
		$firstGroup = $this->getMockBuilder('OCP\IGroup')
			->disableOriginalConstructor()
			->getMock();
		$secondGroup = $this->getMockBuilder('OCP\IGroup')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdmin')
			->with($loggedInUser)
			->willReturn(true);
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->with($loggedInUser)
			->willReturn([$firstGroup, $secondGroup]);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->never())
			->method('displayNamesInGroup');

		$firstGroup
			->expects($this->once())
			->method('searchUsers')
			->with('MyCustomSearch')
			->willReturn([
				$this->createUserMock('user1', false),
				$this->createUserMock('bob', true),
				$this->createUserMock('user2', false),
				$this->createUserMock('alice', true),
			]);

		$secondGroup
			->expects($this->once())
			->method('searchUsers')
			->with('MyCustomSearch')
			->willReturn([
				$this->createUserMock('user2', false),
				$this->createUserMock('joe', true),
				$this->createUserMock('user3', false),
				$this->createUserMock('jim', true),
				$this->createUserMock('john', true),
			]);

		$expected = [
			'users' => [
				'user1' => ['id' => 'user1'],
				'user2' => ['id' => 'user2'],
				'user3' => ['id' => 'user3'],
			],
		];
		$this->assertEquals($expected, $this->api->getDisabledUsersDetails('MyCustomSearch', 3)->getData());
	}

	public function testGetEnabledUsersDetailsAsAdminSkipsDisabledUntilPageIsFull(): void {
		$loggedInUser = $this->createUserMock('admin', true);
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->method('getSubAdmin')
			->willReturn($this->subAdminManager);
		$this->groupManager
			->method('isAdmin')
			->willReturn(true);
		$this->userManager
			->expects($this->exactly(3))
			->method('search')
			->willReturnMap([
				['MyCustomSearch', 2, 0, ['user1' => $this->createUserMock('user1', false), 'user2' => $this->createUserMock('user2', false)]],
				['MyCustomSearch', 2, 2, ['alice' => $this->createUserMock('alice', true), 'user3' => $this->createUserMock('user3', false)]],
				['MyCustomSearch', 2, 4, ['bob' => $this->createUserMock('bob', true), 'joe' => $this->createUserMock('joe', true)]],
			]);

		$this->request
			->method('getRequestUri')
			->willReturn('/ocs/v2.php/cloud/users/details?search=MyCustomSearch&limit=2&enabled=1');
		$this->urlGenerator
			->method('getAbsoluteURL')
			->with('/ocs/v2.php/cloud/users/details')
			->willReturn('https://cloud.example.com/ocs/v2.php/cloud/users/details');

		$response = $this->api->getUsersDetails('MyCustomSearch', 2, 0, true);
		$this->assertSame(['alice', 'bob', 'joe'], array_keys($response->getData()['users']));
		$this->assertSame(
			'<https://cloud.example.com/ocs/v2.php/cloud/users/details?search=MyCustomSearch&enabled=1&limit=2&offset=6>; rel="next"',
			$response->getHeaders()['Link']
		);
	}

	public function testGetDisabledUsersDetailsAsAdminViaEnabledFilter(): void {
		$this->userSession
			->method('getUser')
			->willReturn($this->createUserMock('admin', true));
		$this->groupManager
			->method('getSubAdmin')
			->willReturn($this->subAdminManager);
		$this->groupManager
			->method('isAdmin')
			->willReturn(true);
		$this->userManager
			->expects($this->exactly(2))
			->method('search')
			->willReturnMap([
				['MyCustomSearch', 2, 0, ['alice' => $this->createUserMock('alice', true), 'user1' => $this->createUserMock('user1', false)]],
				['MyCustomSearch', 2, 2, ['user2' => $this->createUserMock('user2', false), 'bob' => $this->createUserMock('bob', true)]],
			]);

		$this->request
			->method('getRequestUri')
			->willReturn('/ocs/v2.php/cloud/users/details?search=MyCustomSearch&limit=2&enabled=0');
		$this->urlGenerator
			->method('getAbsoluteURL')
			->with('/ocs/v2.php/cloud/users/details')
			->willReturn('https://cloud.example.com/ocs/v2.php/cloud/users/details');

		$response = $this->api->getUsersDetails('MyCustomSearch', 2, 0, false);
		$this->assertSame(['user1', 'user2'], array_keys($response->getData()['users']));
		$this->assertSame(
			'<https://cloud.example.com/ocs/v2.php/cloud/users/details?search=MyCustomSearch&enabled=0&limit=2&offset=4>; rel="next"',
			$response->getHeaders()['Link']
		);
	}

	public function testGetUsersDetailsWithoutEnabledFilterReturnsAllUsers(): void {
		$this->userSession
			->method('getUser')
			->willReturn($this->createUserMock('admin', true));
		$this->groupManager
			->method('getSubAdmin')
			->willReturn($this->subAdminManager);
		$this->groupManager
			->method('isAdmin')
			->willReturn(true);
		$this->userManager
			->expects($this->once())
			->method('search')
			->with('MyCustomSearch', 2, 0)
			->willReturn(['alice' => $this->createUserMock('alice', true), 'user1' => $this->createUserMock('user1', false)]);

		$this->request
			->method('getRequestUri')
			->willReturn('/ocs/v2.php/cloud/users/details?search=MyCustomSearch&limit=2');
		$this->urlGenerator
			->method('getAbsoluteURL')
			->with('/ocs/v2.php/cloud/users/details')
			->willReturn('https://cloud.example.com/ocs/v2.php/cloud/users/details');

		$response = $this->api->getUsersDetails('MyCustomSearch', 2, 0);
		$this->assertSame(['alice', 'user1'], array_keys($response->getData()['users']));
		$this->assertSame(
			'<https://cloud.example.com/ocs/v2.php/cloud/users/details?search=MyCustomSearch&limit=2&offset=2>; rel="next"',
			$response->getHeaders()['Link']
		);
	}

	public function testGetEnabledUsersDetailsAsAdminStopsAtEndOfResults(): void {
		$loggedInUser = $this->createUserMock('admin', true);
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->method('getSubAdmin')
			->willReturn($this->subAdminManager);
		$this->groupManager
			->method('isAdmin')
			->willReturn(true);
		$this->userManager
			->expects($this->exactly(3))
			->method('search')
			->willReturnMap([
				['MyCustomSearch', 2, 0, ['alice' => $this->createUserMock('alice', true), 'user1' => $this->createUserMock('user1', false)]],
				['MyCustomSearch', 2, 2, ['user2' => $this->createUserMock('user2', false)]],
				['MyCustomSearch', 2, 4, []],
			]);

		$response = $this->api->getUsersDetails('MyCustomSearch', 2, 0, true);
		$this->assertSame(['alice'], array_keys($response->getData()['users']));
		$this->assertArrayNotHasKey('Link', $response->getHeaders());
	}

	public function testGetUsersDetailsAsSubAdminFiltersByEnabledState(): void {
		$loggedInUser = $this->createUserMock('subadmin', true);
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->method('isAdmin')
			->willReturn(false);
		$firstGroup = $this->createMock(IGroup::class);
		$secondGroup = $this->createMock(IGroup::class);
		$subAdminManager = $this->createMock(SubAdmin::class);
		$subAdminManager
			->method('isSubAdmin')
			->with($loggedInUser)
			->willReturn(true);
		$subAdminManager
			->method('getSubAdminsGroups')
			->with($loggedInUser)
			->willReturn([$firstGroup, $secondGroup]);
		$this->groupManager
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->never())
			->method('displayNamesInGroup');

		$firstGroup
			->method('searchUsers')
			->with('MyCustomSearch')
			->willReturn([
				$this->createUserMock('user1', false),
				$this->createUserMock('bob', true),
				$this->createUserMock('alice', true),
			]);
		$secondGroup
			->method('searchUsers')
			->with('MyCustomSearch')
			->willReturn([
				$this->createUserMock('alice', true),
				$this->createUserMock('user2', false),
				$this->createUserMock('joe', true),
				$this->createUserMock('jim', true),
			]);

		$response = $this->api->getUsersDetails('MyCustomSearch', 2, 1, true);
		$this->assertSame(['alice', 'joe'], array_keys($response->getData()['users']));

		$response = $this->api->getUsersDetails('MyCustomSearch', 2, 0, false);
		$this->assertSame(['user1', 'user2'], array_keys($response->getData()['users']));
	}

	public function testGetEnabledLastLoggedInUsersSkipsDisabledAndMissingUntilPageIsFull(): void {
		$this->userSession
			->method('getUser')
			->willReturn($this->createUserMock('admin', true));
		$users = [
			'user1' => $this->createUserMock('user1', false),
			'alice' => $this->createUserMock('alice', true),
			'bob' => $this->createUserMock('bob', true),
		];
		$this->userManager
			->method('get')
			->willReturnCallback(fn (string $uid) => $users[$uid] ?? null);
		$this->userManager
			->expects($this->exactly(2))
			->method('getLastLoggedInUsers')
			->willReturnMap([
				[2, 0, 'MyCustomSearch', ['user1', 'alice']],
				[2, 2, 'MyCustomSearch', ['removed', 'bob']],
			]);

		$this->request
			->method('getRequestUri')
			->willReturn('/ocs/v2.php/cloud/users/recent?search=MyCustomSearch&limit=2&enabled=1');
		$this->urlGenerator
			->method('getAbsoluteURL')
			->with('/ocs/v2.php/cloud/users/recent')
			->willReturn('https://cloud.example.com/ocs/v2.php/cloud/users/recent');

		$api = $this->getMockBuilder(UsersController::class)
			->setConstructorArgs([
				'provisioning_api',
				$this->request,
				$this->userManager,
				$this->config,
				$this->groupManager,
				$this->userSession,
				$this->accountManager,
				$this->subAdminManager,
				$this->l10nFactory,
				$this->rootFolder,
				$this->urlGenerator,
				$this->logger,
				$this->newUserMailHelper,
				$this->secureRandom,
				$this->remoteWipe,
				$this->knownUserService,
				$this->eventDispatcher,
				$this->phoneNumberUtil,
				$this->appManager,
				$this->appConfig,
				$this->groupDisplayNameCache,
				Server::get(ISetupManager::class),
			])
			->onlyMethods(['getUserData'])
			->getMock();
		$api->method('getUserData')
			->willReturnCallback(fn (string $uid) => ['id' => $uid]);

		$response = $api->getLastLoggedInUsers('MyCustomSearch', 2, 0, true);
		$this->assertSame(['alice', 'bob'], array_keys($response->getData()['users']));
		$this->assertSame(
			'<https://cloud.example.com/ocs/v2.php/cloud/users/recent?search=MyCustomSearch&enabled=1&limit=2&offset=4>; rel="next"',
			$response->getHeaders()['Link']
		);
	}

	public function testSearchFilteredUsersCollectsDisabledUsers(): void {
		$pages = [
			0 => [$this->createUserMock('alice', true), null],
			2 => [$this->createUserMock('user1', false), $this->createUserMock('bob', true)],
			4 => [$this->createUserMock('user2', false)],
		];

		[$users, $nextOffset, $hasMore] = self::invokePrivate($this->api, 'searchFilteredUsers', [
			fn (?int $limit, int $offset): array => $pages[$offset] ?? [],
			2,
			0,
			false,
		]);

		$this->assertSame(['user1', 'user2'], array_map(fn (IUser $user): string => $user->getUID(), $users));
		$this->assertSame(6, $nextOffset);
		$this->assertTrue($hasMore);
	}

	public function testSearchFilteredUsersDoesNotSkipUsersOfMultipleBackends(): void {
		$backends = [];
		foreach (['a', 'b'] as $backend) {
			for ($i = 0; $i < 30; $i++) {
				$backends[$backend][] = $this->createUserMock(sprintf('%s%02d', $backend, $i), $i % 3 !== 0);
			}
		}
		// Like IUserManager::search(), limit and offset are applied per backend
		$search = function (?int $limit, int $offset) use ($backends): array {
			$page = [];
			foreach ($backends as $users) {
				$page = array_merge($page, array_slice($users, $offset, $limit));
			}
			return $page;
		};

		$found = [];
		$offset = 0;
		do {
			[$users, $offset, $hasMore] = self::invokePrivate($this->api, 'searchFilteredUsers', [$search, 25, $offset, true]);
			foreach ($users as $user) {
				$found[] = $user->getUID();
			}
		} while ($hasMore);

		$this->assertCount(40, $found);
		$this->assertCount(40, array_unique($found));
	}

	public function testSearchFilteredUsersStopsAfterTenSourcePages(): void {
		$calls = 0;
		$search = function (?int $limit, int $offset) use (&$calls): array {
			$calls++;
			return [$this->createUserMock('user' . $offset, false), $this->createUserMock('user' . ($offset + 1), false)];
		};

		[$users, $nextOffset, $hasMore] = self::invokePrivate($this->api, 'searchFilteredUsers', [$search, 2, 0, true]);

		$this->assertSame([], $users);
		$this->assertSame(10, $calls);
		$this->assertSame(20, $nextOffset);
		$this->assertTrue($hasMore);
	}

	public function testAddUserAlreadyExisting(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(102);

		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('AlreadyExistingUser')
			->willReturn(true);
		$this->logger
			->expects($this->once())
			->method('error')
			->with('Failed addUser attempt: User already exists.', ['app' => 'ocs_api']);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);

		$this->api->addUser('AlreadyExistingUser', 'password', '', '', []);
	}

	public function testAddUserNonExistingGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Group NonExistingGroup does not exist');
		$this->expectExceptionCode(104);

		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('groupExists')
			->with('NonExistingGroup')
			->willReturn(false);

		$this->api->addUser('NewUser', 'pass', '', '', ['NonExistingGroup']);
	}

	public function testAddUserExistingGroupNonExistingGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Group NonExistingGroup does not exist');
		$this->expectExceptionCode(104);

		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);
		$this->groupManager
			->expects($this->exactly(2))
			->method('groupExists')
			->willReturnMap([
				['ExistingGroup', true],
				['NonExistingGroup', false]
			]);

		$this->api->addUser('NewUser', 'pass', '', '', ['ExistingGroup', 'NonExistingGroup']);
	}

	public function testAddUserSuccessful(): void {
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->with('NewUser', 'PasswordOfTheNewUser')
			->willReturn($this->createMock(IUser::class));
		$this->logger
			->expects($this->once())
			->method('info')
			->with('Successful addUser call with userid: NewUser', ['app' => 'ocs_api']);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);

		$this->assertTrue(key_exists(
			'id',
			$this->api->addUser('NewUser', 'PasswordOfTheNewUser')->getData()
		));
	}

	public function testAddUserSuccessfulWithDisplayName(): void {
		$api = $this->getMockBuilder(UsersController::class)
			->setConstructorArgs([
				'provisioning_api',
				$this->request,
				$this->userManager,
				$this->config,
				$this->groupManager,
				$this->userSession,
				$this->accountManager,
				$this->subAdminManager,
				$this->l10nFactory,
				$this->rootFolder,
				$this->urlGenerator,
				$this->logger,
				$this->newUserMailHelper,
				$this->secureRandom,
				$this->remoteWipe,
				$this->knownUserService,
				$this->eventDispatcher,
				$this->phoneNumberUtil,
				$this->appManager,
				$this->appConfig,
				$this->groupDisplayNameCache,
				Server::get(ISetupManager::class),
			])
			->onlyMethods(['editUser'])
			->getMock();

		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->with('NewUser', 'PasswordOfTheNewUser')
			->willReturn($this->createMock(IUser::class));
		$this->logger
			->expects($this->once())
			->method('info')
			->with('Successful addUser call with userid: NewUser', ['app' => 'ocs_api']);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->any())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);
		$api
			->expects($this->once())
			->method('editUser')
			->with('NewUser', 'display', 'DisplayNameOfTheNewUser');

		$this->assertTrue(key_exists(
			'id',
			$api->addUser('NewUser', 'PasswordOfTheNewUser', 'DisplayNameOfTheNewUser')->getData()
		));
	}

	public function testAddUserSuccessfulGenerateUserID(): void {
		$this->config
			->expects($this->any())
			->method('getAppValue')
			->willReturnCallback(function ($appid, $key, $default) {
				if ($key === 'newUser.generateUserID') {
					return 'yes';
				}
				return null;
			});
		$this->userManager
			->expects($this->any())
			->method('userExists')
			->with($this->anything())
			->willReturn(false);
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->with($this->anything(), 'PasswordOfTheNewUser')
			->willReturn($this->createMock(IUser::class));
		$this->logger
			->expects($this->once())
			->method('info')
			->with($this->stringStartsWith('Successful addUser call with userid: '), ['app' => 'ocs_api']);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);
		$this->secureRandom->expects($this->any())
			->method('generate')
			->with(10)
			->willReturnCallback(function () {
				return (string)rand(100000000, 999999999);
			});

		$this->assertTrue(key_exists(
			'id',
			$this->api->addUser('', 'PasswordOfTheNewUser')->getData()
		));
	}

	public function testAddUserSuccessfulGeneratePassword(): void {
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$newUser = $this->createMock(IUser::class);
		$newUser->expects($this->once())
			->method('setSystemEMailAddress');
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->willReturn($newUser);
		$this->logger
			->expects($this->once())
			->method('info')
			->with('Successful addUser call with userid: NewUser', ['app' => 'ocs_api']);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);
		$this->eventDispatcher
			->expects($this->once())
			->method('dispatchTyped')
			->with(new GenerateSecurePasswordEvent());

		$this->assertTrue(key_exists(
			'id',
			$this->api->addUser('NewUser', '', '', 'foo@bar')->getData()
		));
	}

	/**
	 * `newUser.sendEmail` has to be read as a boolean. It is stored as an untyped
	 * 'yes'/'no' string on instances created before Nextcloud 33 and as a typed
	 * boolean once the account settings toggle has been used, so comparing it to
	 * the string 'yes' silently skipped the mail on upgraded instances.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataAddUserWelcomeMail')]
	public function testAddUserSendsWelcomeMailWhenEnabled(bool $enabled): void {
		$this->appConfig
			->expects($this->atLeastOnce())
			->method('getValueBool')
			->with('core', 'newUser.sendEmail', true)
			->willReturn($enabled);

		$newUser = $this->createMock(IUser::class);
		$newUser->expects($this->once())
			->method('setSystemEMailAddress')
			->with('foo@bar.com');
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->willReturn($newUser);
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);

		$emailTemplate = $this->createMock(IEMailTemplate::class);
		$this->newUserMailHelper
			->expects($enabled ? $this->once() : $this->never())
			->method('generateTemplate')
			->willReturn($emailTemplate);
		$this->newUserMailHelper
			->expects($enabled ? $this->once() : $this->never())
			->method('sendMail')
			->with($newUser, $emailTemplate);

		$this->api->addUser('NewUser', 'PasswordOfTheNewUser', '', 'foo@bar.com');
	}

	public static function dataAddUserWelcomeMail(): array {
		return [
			'enabled' => [true],
			'disabled' => [false],
		];
	}

	public function testAddUserSuccessfulLowercaseEmail(): void {
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$newUser = $this->createMock(IUser::class);
		$newUser->expects($this->once())
			->method('setSystemEMailAddress')
			->with('foo@bar.com');
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->willReturn($newUser);
		$this->logger
			->expects($this->once())
			->method('info')
			->with('Successful addUser call with userid: NewUser', ['app' => 'ocs_api']);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);
		$this->eventDispatcher
			->expects($this->once())
			->method('dispatchTyped')
			->with(new GenerateSecurePasswordEvent());

		$this->assertTrue(key_exists(
			'id',
			$this->api->addUser('NewUser', '', '', 'fOo@BaR.CoM')->getData()
		));
	}

	public function testAddUserFailedToGenerateUserID(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Could not create non-existing user ID');
		$this->expectExceptionCode(111);

		$this->config
			->expects($this->any())
			->method('getAppValue')
			->willReturnCallback(function ($appid, $key, $default) {
				if ($key === 'newUser.generateUserID') {
					return 'yes';
				}
				return null;
			});
		$this->userManager
			->expects($this->any())
			->method('userExists')
			->with($this->anything())
			->willReturn(true);
		$this->userManager
			->expects($this->never())
			->method('createUser');
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);

		$this->api->addUser('', 'PasswordOfTheNewUser')->getData();
	}

	public function testAddUserEmailRequired(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Required email address was not provided');
		$this->expectExceptionCode(110);

		$this->config
			->expects($this->any())
			->method('getAppValue')
			->willReturnCallback(function ($appid, $key, $default) {
				if ($key === 'newUser.requireEmail') {
					return 'yes';
				}
				return null;
			});
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$this->userManager
			->expects($this->never())
			->method('createUser');
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);

		$this->assertTrue(key_exists(
			'id',
			$this->api->addUser('NewUser', 'PasswordOfTheNewUser')->getData()
		));
	}

	public function testAddUserExistingGroup(): void {
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('groupExists')
			->with('ExistingGroup')
			->willReturn(true);
		$uid = 'NewUser';
		$user = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$user
			->method('getUID')
			->willReturn($uid);
		$user
			->method('getHome')
			->willReturn($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data') . '/' . $uid);
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->with($uid, 'PasswordOfTheNewUser')
			->willReturn($user);
		$group = $this->getMockBuilder('OCP\IGroup')
			->disableOriginalConstructor()
			->getMock();
		$group
			->expects($this->once())
			->method('addUser')
			->with($user);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('ExistingGroup')
			->willReturn($group);

		$calls = [
			['Successful addUser call with userid: ' . $uid, ['app' => 'ocs_api']],
			['Added userid ' . $uid . ' to group ExistingGroup', ['app' => 'ocs_api']],
		];
		$this->logger
			->expects($this->exactly(2))
			->method('info')
			->willReturnCallback(function () use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
			});

		$this->assertArrayHasKey('id', $this->api->addUser($uid, 'PasswordOfTheNewUser', '', '', ['ExistingGroup'])->getData());
		$this->assertTrue(Server::get(ISetupManager::class)->isSetupComplete($user));
	}

	public function testAddUserUnsuccessful(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Bad request');
		$this->expectExceptionCode(101);

		$exception = new Exception('User backend not found.');
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->with('NewUser', 'PasswordOfTheNewUser')
			->willThrowException($exception);
		$this->logger
			->expects($this->once())
			->method('error')
			->with(
				'Failed addUser attempt with exception.',
				[
					'app' => 'ocs_api',
					'exception' => $exception
				]
			);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('adminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('adminUser')
			->willReturn(true);

		$this->api->addUser('NewUser', 'PasswordOfTheNewUser');
	}

	public function testAddUserAsSubAdminNoGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('No group specified (required for sub-admins)');
		$this->expectExceptionCode(106);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('regularUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('regularUser')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->with()
			->willReturn($subAdminManager);

		$this->api->addUser('NewUser', 'PasswordOfTheNewUser', '', '', []);
	}

	public function testAddUserAsSubAdminValidGroupNotSubAdmin(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Insufficient privileges for group ExistingGroup');
		$this->expectExceptionCode(105);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('regularUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('regularUser')
			->willReturn(false);
		$existingGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('ExistingGroup')
			->willReturn($existingGroup);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($loggedInUser, $existingGroup)
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->with()
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->once())
			->method('groupExists')
			->with('ExistingGroup')
			->willReturn(true);

		$this->api->addUser('NewUser', 'PasswordOfTheNewUser', '', '', ['ExistingGroup'])->getData();
	}

	public function testAddUserAsSubAdminExistingGroups(): void {
		$this->userManager
			->expects($this->once())
			->method('userExists')
			->with('NewUser')
			->willReturn(false);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('subAdminUser');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subAdminUser')
			->willReturn(false);
		$this->groupManager
			->expects($this->exactly(2))
			->method('groupExists')
			->willReturnMap([
				['ExistingGroup1', true],
				['ExistingGroup2', true]
			]);
		$user = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$user
			->method('getUID')
			->willReturn('NewUser');
		$user
			->method('getHome')
			->willReturn($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data') . '/NewUser');
		$this->userManager
			->expects($this->once())
			->method('createUser')
			->with('NewUser', 'PasswordOfTheNewUser')
			->willReturn($user);
		$existingGroup1 = $this->getMockBuilder('OCP\IGroup')
			->disableOriginalConstructor()
			->getMock();
		$existingGroup2 = $this->getMockBuilder('OCP\IGroup')
			->disableOriginalConstructor()
			->getMock();
		$existingGroup1
			->expects($this->once())
			->method('addUser')
			->with($user);
		$existingGroup2
			->expects($this->once())
			->method('addUser')
			->with($user);
		$this->groupManager
			->expects($this->exactly(4))
			->method('get')
			->willReturnMap([
				['ExistingGroup1', $existingGroup1],
				['ExistingGroup2', $existingGroup2]
			]);

		$calls = [
			['Successful addUser call with userid: NewUser', ['app' => 'ocs_api']],
			['Added userid NewUser to group ExistingGroup1', ['app' => 'ocs_api']],
			['Added userid NewUser to group ExistingGroup2', ['app' => 'ocs_api']],
		];
		$this->logger
			->expects($this->exactly(3))
			->method('info')
			->willReturnCallback(function () use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
			});
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$subAdminManager
			->expects($this->exactly(2))
			->method('isSubAdminOfGroup')
			->willReturnMap([
				[$loggedInUser, $existingGroup1, true],
				[$loggedInUser, $existingGroup2, true],
			]);

		$this->assertArrayHasKey('id', $this->api->addUser('NewUser', 'PasswordOfTheNewUser', '', '', ['ExistingGroup1', 'ExistingGroup2'])->getData());
	}

	public function testGetUserTargetDoesNotExist(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('User does not exist');
		$this->expectExceptionCode(404);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn(null);

		$this->api->getUser('UserToGet');
	}

	public function testGetUserDataAsAdmin(): void {
		$group0 = $this->createMock(IGroup::class);
		$group1 = $this->createMock(IGroup::class);
		$group2 = $this->createMock(IGroup::class);
		$group3 = $this->createMock(IGroup::class);
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser->expects($this->once())
			->method('getSystemEMailAddress')
			->willReturn('demo@nextcloud.com');
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->method('get')
			->with('UID')
			->willReturn($targetUser);
		$this->groupManager
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$this->groupManager
			->expects($this->any())
			->method('getUserGroupIds')
			->willReturn(['group0', 'group1', 'group2']);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->willReturn([$group3]);
		$group3->expects($this->once())
			->method('getGID')
			->willReturn('group3');
		$this->groupDisplayNameCache
			->method('getDisplayName')
			->willReturnCallback(function (string $gid): string {
				return ucfirst($gid);
			});

		$this->mockAccount($targetUser, [
			IAccountManager::PROPERTY_ADDRESS => ['value' => 'address'],
			IAccountManager::PROPERTY_PHONE => ['value' => 'phone'],
			IAccountManager::PROPERTY_TWITTER => ['value' => 'twitter'],
			IAccountManager::PROPERTY_BLUESKY => ['value' => 'bluesky'],
			IAccountManager::PROPERTY_FEDIVERSE => ['value' => 'fediverse'],
			IAccountManager::PROPERTY_WEBSITE => ['value' => 'website'],
			IAccountManager::PROPERTY_ORGANISATION => ['value' => 'organisation'],
			IAccountManager::PROPERTY_ROLE => ['value' => 'role'],
			IAccountManager::PROPERTY_HEADLINE => ['value' => 'headline'],
			IAccountManager::PROPERTY_BIOGRAPHY => ['value' => 'biography'],
			IAccountManager::PROPERTY_PROFILE_ENABLED => ['value' => '1'],
			IAccountManager::PROPERTY_PRONOUNS => ['value' => 'they/them'],
		], [
			'unverified@nextcloud.com' => IAccountManager::NOT_VERIFIED,
			'verified@nextcloud.com' => IAccountManager::VERIFIED,
			'pending@nextcloud.com' => IAccountManager::VERIFICATION_IN_PROGRESS,
		]);
		$this->config
			->method('getUserValue')
			->willReturnMap([
				['UID', 'core', 'enabled', 'true', 'true'],
			]);
		$this->api
			->expects($this->once())
			->method('fillStorageInfo')
			->with($targetUser)
			->willReturn(['DummyValue']);

		$backend = $this->createMock(UserInterface::class);
		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(true);

		$targetUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Demo User');
		$targetUser
			->expects($this->once())
			->method('getDisplayLabel')
			->willReturn('Demo User');
		$targetUser
			->expects($this->once())
			->method('getHome')
			->willReturn('/var/www/newtcloud/data/UID');
		$targetUser
			->expects($this->exactly(2))
			->method('getLastLogin')
			->willReturn(1521191471);
		$targetUser
			->expects($this->once())
			->method('getFirstLogin')
			->willReturn(1511191471);
		$targetUser
			->expects($this->once())
			->method('getBackendClassName')
			->willReturn('Database');
		$targetUser
			->expects($this->once())
			->method('getBackend')
			->willReturn($backend);
		$targetUser
			->method('getUID')
			->willReturn('UID');

		$this->l10nFactory
			->expects($this->once())
			->method('getUserLanguage')
			->with($targetUser)
			->willReturn('de');

		$expected = [
			'id' => 'UID',
			'enabled' => true,
			'storageLocation' => '/var/www/newtcloud/data/UID',
			'firstLoginTimestamp' => 1511191471,
			'lastLoginTimestamp' => 1521191471,
			'lastLogin' => 1521191471000,
			'backend' => 'Database',
			'subadmin' => ['group3'],
			'quota' => ['DummyValue'],
			'email' => 'demo@nextcloud.com',
			'displayname' => 'Demo User',
			'display-name' => 'Demo User',
			'displayLabel' => 'Demo User',
			'phone' => 'phone',
			'address' => 'address',
			'website' => 'website',
			'twitter' => 'twitter',
			'bluesky' => 'bluesky',
			'fediverse' => 'fediverse',
			'groups' => ['group0', 'group1', 'group2'],
			'language' => 'de',
			'locale' => null,
			'timezone' => null,
			'backendCapabilities' => [
				'setDisplayName' => true,
				'setPassword' => true,
			],
			'additional_mail' => ['verified@nextcloud.com'],
			'organisation' => 'organisation',
			'role' => 'role',
			'headline' => 'headline',
			'biography' => 'biography',
			'profile_enabled' => '1',
			'notify_email' => null,
			'manager' => '',
			'pronouns' => 'they/them',
		];
		$this->assertEquals($expected, $this->invokePrivate($this->api, 'getUserData', ['UID']));
	}

	public function testGetUserDataAsSubAdminAndUserIsAccessible(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser
			->expects($this->once())
			->method('getSystemEMailAddress')
			->willReturn('demo@nextcloud.com');
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->method('get')
			->with('UID')
			->willReturn($targetUser);
		$this->groupManager
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$this->groupManager
			->expects($this->any())
			->method('getUserGroups')
			->willReturn([]);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->willReturn([]);
		$this->groupManager
			->expects($this->exactly(2))
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->config
			->method('getUserValue')
			->willReturnMap([
				['UID', 'core', 'enabled', 'true', 'true'],
			]);
		$this->api
			->expects($this->once())
			->method('fillStorageInfo')
			->with($targetUser)
			->willReturn(['DummyValue']);

		$backend = $this->createMock(UserInterface::class);
		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(true);

		$targetUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Demo User');
		$targetUser
			->expects($this->once())
			->method('getDisplayLabel')
			->willReturn('Demo User');
		$targetUser
			->expects($this->never())
			->method('getHome');
		$targetUser
			->expects($this->exactly(2))
			->method('getLastLogin')
			->willReturn(1521191471);
		$targetUser
			->expects($this->once())
			->method('getFirstLogin')
			->willReturn(1511191471);
		$targetUser
			->expects($this->once())
			->method('getBackendClassName')
			->willReturn('Database');
		$targetUser
			->expects($this->once())
			->method('getBackend')
			->willReturn($backend);
		$targetUser
			->method('getUID')
			->willReturn('UID');

		$this->mockAccount($targetUser, [
			IAccountManager::PROPERTY_ADDRESS => ['value' => 'address'],
			IAccountManager::PROPERTY_PHONE => ['value' => 'phone'],
			IAccountManager::PROPERTY_TWITTER => ['value' => 'twitter'],
			IAccountManager::PROPERTY_BLUESKY => ['value' => 'bluesky'],
			IAccountManager::PROPERTY_FEDIVERSE => ['value' => 'fediverse'],
			IAccountManager::PROPERTY_WEBSITE => ['value' => 'website'],
			IAccountManager::PROPERTY_ORGANISATION => ['value' => 'organisation'],
			IAccountManager::PROPERTY_ROLE => ['value' => 'role'],
			IAccountManager::PROPERTY_HEADLINE => ['value' => 'headline'],
			IAccountManager::PROPERTY_BIOGRAPHY => ['value' => 'biography'],
			IAccountManager::PROPERTY_PROFILE_ENABLED => ['value' => '1'],
			IAccountManager::PROPERTY_PRONOUNS => ['value' => 'they/them'],
		]);

		$this->l10nFactory
			->expects($this->once())
			->method('getUserLanguage')
			->with($targetUser)
			->willReturn('da');

		$expected = [
			'id' => 'UID',
			'enabled' => true,
			'firstLoginTimestamp' => 1511191471,
			'lastLoginTimestamp' => 1521191471,
			'lastLogin' => 1521191471000,
			'backend' => 'Database',
			'subadmin' => [],
			'quota' => ['DummyValue'],
			'email' => 'demo@nextcloud.com',
			'displayname' => 'Demo User',
			'display-name' => 'Demo User',
			'displayLabel' => 'Demo User',
			'phone' => 'phone',
			'address' => 'address',
			'website' => 'website',
			'twitter' => 'twitter',
			'bluesky' => 'bluesky',
			'fediverse' => 'fediverse',
			'groups' => [],
			'language' => 'da',
			'locale' => null,
			'timezone' => null,
			'backendCapabilities' => [
				'setDisplayName' => true,
				'setPassword' => true,
			],
			'additional_mail' => [],
			'organisation' => 'organisation',
			'role' => 'role',
			'headline' => 'headline',
			'biography' => 'biography',
			'profile_enabled' => '1',
			'notify_email' => null,
			'manager' => '',
			'pronouns' => 'they/them',
		];
		$this->assertEquals($expected, $this->invokePrivate($this->api, 'getUserData', ['UID']));
	}

	public function testGetUserDataAsSubAdminAndUserIsNotAccessible(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(4))
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->invokePrivate($this->api, 'getUser', ['UserToGet']);
	}

	public function testGetUserDataAsSubAdminSelfLookup(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->method('get')
			->with('UID')
			->willReturn($targetUser);
		$this->groupManager
			->method('isAdmin')
			->with('UID')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(false);
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->willReturn([]);
		$this->groupManager
			->expects($this->exactly(2))
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->any())
			->method('getUserGroups')
			->willReturn([]);
		$this->api
			->expects($this->once())
			->method('fillStorageInfo')
			->with($targetUser)
			->willReturn(['DummyValue']);

		$backend = $this->createMock(UserInterface::class);
		$backend->expects($this->atLeastOnce())
			->method('implementsActions')
			->willReturn(false);

		$targetUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Subadmin User');
		$targetUser
			->expects($this->once())
			->method('getDisplayLabel')
			->willReturn('Subadmin User');
		$targetUser
			->expects($this->once())
			->method('getSystemEMailAddress')
			->willReturn('subadmin@nextcloud.com');
		$targetUser
			->method('getUID')
			->willReturn('UID');
		$targetUser
			->expects($this->never())
			->method('getHome');
		$targetUser
			->expects($this->exactly(2))
			->method('getLastLogin')
			->willReturn(1521191471);
		$targetUser
			->expects($this->once())
			->method('getFirstLogin')
			->willReturn(1511191471);
		$targetUser
			->expects($this->once())
			->method('getBackendClassName')
			->willReturn('Database');
		$targetUser
			->expects($this->once())
			->method('getBackend')
			->willReturn($backend);
		$this->mockAccount($targetUser, [
			IAccountManager::PROPERTY_ADDRESS => ['value' => 'address'],
			IAccountManager::PROPERTY_PHONE => ['value' => 'phone'],
			IAccountManager::PROPERTY_TWITTER => ['value' => 'twitter'],
			IAccountManager::PROPERTY_BLUESKY => ['value' => 'bluesky'],
			IAccountManager::PROPERTY_FEDIVERSE => ['value' => 'fediverse'],
			IAccountManager::PROPERTY_WEBSITE => ['value' => 'website'],
			IAccountManager::PROPERTY_ORGANISATION => ['value' => 'organisation'],
			IAccountManager::PROPERTY_ROLE => ['value' => 'role'],
			IAccountManager::PROPERTY_HEADLINE => ['value' => 'headline'],
			IAccountManager::PROPERTY_BIOGRAPHY => ['value' => 'biography'],
			IAccountManager::PROPERTY_PROFILE_ENABLED => ['value' => '1'],
			IAccountManager::PROPERTY_PRONOUNS => ['value' => 'they/them'],
		], [
			'verified@nextcloud.com' => IAccountManager::VERIFIED,
			'pending@nextcloud.com' => IAccountManager::VERIFICATION_IN_PROGRESS,
		]);

		$this->l10nFactory
			->expects($this->once())
			->method('getUserLanguage')
			->with($targetUser)
			->willReturn('ru');

		$expected = [
			'id' => 'UID',
			'firstLoginTimestamp' => 1511191471,
			'lastLoginTimestamp' => 1521191471,
			'lastLogin' => 1521191471000,
			'backend' => 'Database',
			'subadmin' => [],
			'quota' => ['DummyValue'],
			'email' => 'subadmin@nextcloud.com',
			'displayname' => 'Subadmin User',
			'display-name' => 'Subadmin User',
			'displayLabel' => 'Subadmin User',
			'phone' => 'phone',
			'address' => 'address',
			'website' => 'website',
			'twitter' => 'twitter',
			'bluesky' => 'bluesky',
			'fediverse' => 'fediverse',
			'groups' => [],
			'language' => 'ru',
			'locale' => null,
			'timezone' => null,
			'backendCapabilities' => [
				'setDisplayName' => false,
				'setPassword' => false,
			],
			'additional_mail' => ['verified@nextcloud.com'],
			'organisation' => 'organisation',
			'role' => 'role',
			'headline' => 'headline',
			'biography' => 'biography',
			'profile_enabled' => '1',
			'notify_email' => null,
			'manager' => '',
			'pronouns' => 'they/them',
		];
		$this->assertEquals($expected, $this->invokePrivate($this->api, 'getUserData', ['UID']));
	}

	public static function dataSearchByPhoneNumbers(): array {
		return [
			'Invalid country' => ['Not a country code', ['12345' => ['NaN']], 400, null, null, []],
			'No number to search' => ['DE', ['12345' => ['NaN']], 200, null, null, []],
			'Valid number but no match' => ['DE', ['12345' => ['0711 / 25 24 28-90']], 200, ['+4971125242890'], [], []],
			'Invalid number' => ['FR', ['12345' => ['0711 / 25 24 28-90']], 200, null, null, []],
			'Invalid and valid number' => ['DE', ['12345' => ['NaN', '0711 / 25 24 28-90']], 200, ['+4971125242890'], [], []],
			'Valid and invalid number' => ['DE', ['12345' => ['0711 / 25 24 28-90', 'NaN']], 200, ['+4971125242890'], [], []],
			'Valid number and a match' => ['DE', ['12345' => ['0711 / 25 24 28-90']], 200, ['+4971125242890'], ['+4971125242890' => 'admin'], ['12345' => 'admin@localhost']],
			'Same number twice, later hits' => ['DE', ['12345' => ['0711 / 25 24 28-90'], '23456' => ['0711 / 25 24 28-90']], 200, ['+4971125242890'], ['+4971125242890' => 'admin'], ['23456' => 'admin@localhost']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSearchByPhoneNumbers')]
	public function testSearchByPhoneNumbers(string $location, array $search, int $status, ?array $searchUsers, ?array $userMatches, array $expected): void {
		$knownTo = 'knownTo';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn($knownTo);
		$this->userSession->method('getUser')
			->willReturn($user);

		if ($searchUsers === null) {
			$this->accountManager->expects($this->never())
				->method('searchUsers');
		} else {
			$this->accountManager->expects($this->once())
				->method('searchUsers')
				->with(IAccountManager::PROPERTY_PHONE, $searchUsers)
				->willReturn($userMatches);

			$this->knownUserService->expects($this->once())
				->method('deleteKnownTo')
				->with($knownTo);

			$this->knownUserService->expects($this->exactly(count($expected)))
				->method('storeIsKnownToUser')
				->with($knownTo, $this->anything());
		}

		$this->urlGenerator->method('getAbsoluteURL')
			->with('/')
			->willReturn('https://localhost/');

		$response = $this->api->searchByPhoneNumbers($location, $search);

		self::assertEquals($status, $response->getStatus());
		self::assertEquals($expected, $response->getData());
	}

	public function testEditUserRegularUserSelfEditChangeDisplayName(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser
			->expects($this->once())
			->method('canChangeDisplayName')
			->willReturn(true);
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->once())
			->method('setDisplayName')
			->with('NewDisplayName')
			->willReturn(true);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'display', 'NewDisplayName')->getData());
	}

	public function testEditUserRegularUserSelfEditChangeEmailValid(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser
			->expects($this->atLeastOnce())
			->method('canEditProperty')
			->willReturnCallback(
				fn (string $property): bool => match($property) {
					IAccountManager::PROPERTY_EMAIL => true,
					default => false,
				});
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->once())
			->method('setSystemEMailAddress')
			->with('demo@nextcloud.com');
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$this->config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default) => $default);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'email', 'demo@nextcloud.com')->getData());
	}

	public function testEditUserRegularUserSelfEditAddAdditionalEmailValid(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$userAccount = $this->createMock(IAccount::class);

		$this->accountManager
			->expects($this->once())
			->method('getAccount')
			->with($targetUser)
			->willReturn($userAccount);
		$this->accountManager
			->expects($this->once())
			->method('updateAccount')
			->with($userAccount);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'additional_mail', 'demo1@nextcloud.com')->getData());
	}

	public function testEditUserRegularUserSelfEditAddAdditionalEmailMainAddress(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$targetUser
			->expects($this->any())
			->method('getSystemEMailAddress')
			->willReturn('demo@nextcloud.com');

		$userAccount = $this->createMock(IAccount::class);

		$this->accountManager
			->expects($this->never())
			->method('getAccount')
			->with($targetUser)
			->willReturn($userAccount);
		$this->accountManager
			->expects($this->never())
			->method('updateAccount')
			->with($userAccount);

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);
		$this->api->editUser('UserToEdit', 'additional_mail', 'demo@nextcloud.com')->getData();
	}

	public function testEditUserRegularUserSelfEditAddAdditionalEmailDuplicate(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$property = $this->createMock(IAccountProperty::class);
		$property->method('getValue')
			->willReturn('demo1@nextcloud.com');
		$collection = $this->createMock(IAccountPropertyCollection::class);
		$collection->method('getPropertyByValue')
			->with('demo1@nextcloud.com')
			->willReturn($property);

		$userAccount = $this->createMock(IAccount::class);
		$userAccount->method('getPropertyCollection')
			->with(IAccountManager::COLLECTION_EMAIL)
			->willReturn($collection);

		$this->accountManager
			->expects($this->once())
			->method('getAccount')
			->with($targetUser)
			->willReturn($userAccount);
		$this->accountManager
			->expects($this->never())
			->method('updateAccount')
			->with($userAccount);

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);
		$this->api->editUser('UserToEdit', 'additional_mail', 'demo1@nextcloud.com')->getData();
	}

	public static function dataEditUserAddAdditionalEmailVerification(): array {
		return [
			'user adds own address' => ['bob', 'bob', false, false],
			'admin adds own address' => ['admin', 'admin', true, false],
			'admin adds address for other user' => ['admin', 'bob', true, true],
			'subadmin adds address for user in their group' => ['subadmin', 'bob', false, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataEditUserAddAdditionalEmailVerification')]
	public function testEditUserAddAdditionalEmailVerification(string $currentUid, string $targetUid, bool $isAdmin, bool $expectVerified): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn($currentUid);
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $currentUid === $targetUid ? $currentUser : $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn($targetUid);
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userManager->method('get')->with($targetUid)->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturnCallback(fn (string $uid): bool => $isAdmin && $uid === $currentUid);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->willReturnCallback(fn (IUser $a, IUser $b): bool => $a->getUID() === 'subadmin');
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$property = $this->createMock(IAccountProperty::class);
		$property->expects($expectVerified ? $this->once() : $this->never())
			->method('setLocallyVerified')
			->with(IAccountManager::VERIFIED);
		$collection = $this->createMock(IAccountPropertyCollection::class);
		$added = false;
		$collection->expects($this->once())->method('addPropertyWithDefaults')->with('new@example.com')
			->willReturnCallback(function () use (&$added, $collection) {
				$added = true;
				return $collection;
			});
		$collection->method('getPropertyByValue')->willReturnCallback(function (string $v) use (&$added, $property) {
			return $added && $v === 'new@example.com' ? $property : null;
		});
		$account = $this->createMock(IAccount::class);
		$account->method('getPropertyCollection')->willReturn($collection);
		$this->accountManager->method('getAccount')->willReturn($account);
		$this->accountManager->expects($this->once())->method('updateAccount')->with($account);

		$this->api->editUser($targetUid, IAccountManager::COLLECTION_EMAIL, 'New@example.com ');
	}

	public function testEditUserRegularUserSelfEditChangeEmailInvalid(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$targetUser
			->expects($this->atLeastOnce())
			->method('canEditProperty')
			->willReturnCallback(
				fn (string $property): bool => match($property) {
					IAccountManager::PROPERTY_EMAIL => true,
					default => false,
				});

		$this->config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default) => $default);

		$this->api->editUser('UserToEdit', 'email', 'demo.org');
	}

	public static function selfEditChangePropertyProvider(): array {
		return [
			[IAccountManager::PROPERTY_TWITTER, '@oldtwitter', '@newtwitter'],
			[IAccountManager::PROPERTY_BLUESKY, 'old.bluesky', 'new.bluesky'],
			[IAccountManager::PROPERTY_FEDIVERSE, '@oldFediverse@floss.social', '@newFediverse@floss.social'],
			[IAccountManager::PROPERTY_PHONE, '1234', '12345'],
			[IAccountManager::PROPERTY_ADDRESS, 'Something street 2', 'Another street 3'],
			[IAccountManager::PROPERTY_WEBSITE, 'https://examplesite1', 'https://examplesite2'],
			[IAccountManager::PROPERTY_ORGANISATION, 'Organisation A', 'Organisation B'],
			[IAccountManager::PROPERTY_ROLE, 'Human', 'Alien'],
			[IAccountManager::PROPERTY_HEADLINE, 'Hi', 'Hello'],
			[IAccountManager::PROPERTY_BIOGRAPHY, 'A biography', 'Another biography'],
			[IAccountManager::PROPERTY_PROFILE_ENABLED, '1', '0'],
			[IAccountManager::PROPERTY_PRONOUNS, 'they/them', 'he/him'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'selfEditChangePropertyProvider')]
	public function testEditUserRegularUserSelfEditChangeProperty($propertyName, $oldValue, $newValue): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$loggedInUser
			->expects($this->atLeastOnce())
			->method('canEditProperty')
			->willReturnCallback(
				fn (string $property): bool => match($property) {
					$propertyName => true,
					default => false,
				});
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($loggedInUser);

		$backend = $this->createMock(UserInterface::class);
		$loggedInUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$propertyMock = $this->createMock(IAccountProperty::class);
		$propertyMock->expects($this->any())
			->method('getName')
			->willReturn($propertyName);
		$propertyMock->expects($this->any())
			->method('getValue')
			->willReturn($oldValue);
		$propertyMock->expects($this->once())
			->method('setValue')
			->with($newValue)
			->willReturnSelf();
		$propertyMock->expects($this->any())
			->method('getScope')
			->willReturn(IAccountManager::SCOPE_LOCAL);

		$accountMock = $this->createMock(IAccount::class);
		$accountMock->expects($this->any())
			->method('getProperty')
			->with($propertyName)
			->willReturn($propertyMock);

		$this->accountManager->expects($this->atLeastOnce())
			->method('getAccount')
			->with($loggedInUser)
			->willReturn($accountMock);
		$this->accountManager->expects($this->once())
			->method('updateAccount')
			->with($accountMock);

		$this->assertEquals([], $this->api->editUser('UserToEdit', $propertyName, $newValue)->getData());
	}

	public function selfEditChangePropertyScopeProvider() {
		return [
			[IAccountManager::PROPERTY_AVATAR, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_DISPLAYNAME, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_EMAIL, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_TWITTER, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_BLUESKY, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_FEDIVERSE, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_PHONE, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_ADDRESS, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_WEBSITE, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_ORGANISATION, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_ROLE, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_HEADLINE, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_BIOGRAPHY, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_PROFILE_ENABLED, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
			[IAccountManager::PROPERTY_PRONOUNS, IAccountManager::SCOPE_LOCAL, IAccountManager::SCOPE_FEDERATED],
		];
	}

	public static function dataEditUserDisabledProperty(): array {
		return [
			'value' => [IAccountManager::PROPERTY_PRONOUNS, 'they/them'],
			'scope' => [IAccountManager::PROPERTY_PRONOUNS . 'Scope', IAccountManager::SCOPE_PRIVATE],
			'additional email' => [IAccountManager::COLLECTION_EMAIL, 'alice@private.example'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEditUserDisabledProperty')]
	public function testEditUserDisabledProperty(string $key, string $value): void {
		$this->disabledProperties = [IAccountManager::PROPERTY_PRONOUNS, IAccountManager::COLLECTION_EMAIL];

		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser->method('getUID')->willReturn('admin');
		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('UserToEdit');
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userSession->method('getUser')->willReturn($loggedInUser);
		$this->userManager->method('get')->with('UserToEdit')->willReturn($targetUser);
		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('getSubAdmin')->willReturn($this->subAdminManager);

		$this->accountManager->expects($this->never())
			->method('updateAccount');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(113);

		$this->api->editUser('UserToEdit', $key, $value);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'selfEditChangePropertyProvider')]
	public function testEditUserRegularUserSelfEditChangePropertyScope($propertyName, $oldScope, $newScope): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($loggedInUser);

		$backend = $this->createMock(UserInterface::class);
		$loggedInUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$propertyMock = $this->createMock(IAccountProperty::class);
		$propertyMock->expects($this->any())
			->method('getName')
			->willReturn($propertyName);
		$propertyMock->expects($this->any())
			->method('getValue')
			->willReturn('somevalue');
		$propertyMock->expects($this->any())
			->method('getScope')
			->willReturn($oldScope);
		$propertyMock->expects($this->atLeastOnce())
			->method('setScope')
			->with($newScope)
			->willReturnSelf();

		$accountMock = $this->createMock(IAccount::class);
		$accountMock->expects($this->any())
			->method('getProperty')
			->with($propertyName)
			->willReturn($propertyMock);

		$this->accountManager->expects($this->atLeastOnce())
			->method('getAccount')
			->with($loggedInUser)
			->willReturn($accountMock);
		$this->accountManager->expects($this->once())
			->method('updateAccount')
			->with($accountMock);

		$this->assertEquals([], $this->api->editUser('UserToEdit', $propertyName . 'Scope', $newScope)->getData());
	}

	public function testEditUserRegularUserSelfEditChangePassword(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->once())
			->method('canChangePassword')
			->willReturn(true);
		$targetUser
			->expects($this->once())
			->method('setPassword')
			->with('NewPassword');
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'password', 'NewPassword')->getData());
	}

	public function testEditUserRegularUserSelfEditChangeQuota(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(113);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->api->editUser('UserToEdit', 'quota', 'NewQuota');
	}

	public function testEditUserAdminUserSelfEditChangeValidQuota(): void {
		$this->appConfig
			->expects($this->once())
			->method('getValueInt')
			->with('files', 'max_quota', -1)
			->willReturn(-1);
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser->expects($this->once())
			->method('setQuota')
			->with('2.9 MB');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->exactly(3))
			->method('isAdmin')
			->with('UID')
			->willReturn(true);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->eventDispatcher->expects($this->never())
			->method('dispatchTyped');

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'quota', '3042824')->getData());
	}

	public function testEditUserAdminUserSelfEditChangeInvalidQuota(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Invalid quota value: ABC');
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->exactly(3))
			->method('isAdmin')
			->with('UID')
			->willReturn(true);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->api->editUser('UserToEdit', 'quota', 'ABC');
	}

	public function testEditUserAdminUserEditChangeValidQuota(): void {
		$this->appConfig
			->expects($this->once())
			->method('getValueInt')
			->with('files', 'max_quota', -1)
			->willReturn(-1);
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser->expects($this->once())
			->method('setQuota')
			->with('2.9 MB');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->eventDispatcher->expects($this->never())
			->method('dispatchTyped');

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'quota', '3042824')->getData());
	}

	public function testEditUserSelfEditChangeLanguage(): void {
		$this->l10nFactory->expects($this->once())
			->method('languageExists')
			->willReturnCallback(fn ($app, $lang) => in_array($lang, ['en', 'de', 'sv'], true));
		$this->config->expects($this->any())
			->method('getSystemValue')
			->willReturnMap([
				['allow_user_to_change_display_name', true, true],
				['force_language', false, false],
			]);

		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');
		$targetUser = $this->createMock(IUser::class);
		$this->config->expects($this->once())
			->method('setUserValue')
			->with('UserToEdit', 'core', 'lang', 'de');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->atLeastOnce())
			->method('isAdmin')
			->with('UserToEdit')
			->willReturn(false);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'language', 'de')->getData());
	}

	public static function dataEditUserSelfEditChangeLanguageButForced(): array {
		return [
			['de'],
			[true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEditUserSelfEditChangeLanguageButForced')]
	public function testEditUserSelfEditChangeLanguageButForced($forced): void {
		$this->expectException(OCSException::class);

		$this->config->expects($this->any())
			->method('getSystemValue')
			->willReturnMap([
				['allow_user_to_change_display_name', true, true],
				['force_language', false, $forced],
			]);

		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');
		$targetUser = $this->createMock(IUser::class);
		$this->config->expects($this->never())
			->method('setUserValue');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->atLeastOnce())
			->method('isAdmin')
			->with('UserToEdit')
			->willReturn(false);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'language', 'de')->getData());
	}

	public function testEditUserAdminEditChangeLanguage(): void {
		$this->l10nFactory->expects($this->once())
			->method('languageExists')
			->willReturnCallback(fn ($app, $lang) => in_array($lang, ['en', 'de', 'sv'], true));

		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->createMock(IUser::class);
		$this->config->expects($this->once())
			->method('setUserValue')
			->with('UserToEdit', 'core', 'lang', 'de');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$subAdminManager = $this->createMock(SubAdmin::class);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->expectAuditEvent('users.user.account_updated', ['userId' => 'UserToEdit', 'field' => 'language'], 'Account of user "%s" was changed: %s');

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'language', 'de')->getData());
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEditUserSelfEditChangeLanguageButForced')]
	public function testEditUserAdminEditChangeLanguageInvalidLanguage(): void {
		$this->expectException(OCSException::class);

		$this->l10nFactory->expects($this->once())
			->method('languageExists')
			->willReturnCallback(fn ($app, $lang) => in_array($lang, ['en', 'de', 'sv'], true));

		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->createMock(IUser::class);
		$this->config->expects($this->never())
			->method('setUserValue');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$subAdminManager = $this->createMock(SubAdmin::class);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'language', 'ru')->getData());
	}

	/**
	 * Debian and Ubuntu ship the tz database's backward links in a separate
	 * tzdata-legacy package, so pick an alias this platform actually knows
	 * instead of hardcoding one.
	 */
	private static function findBackwardCompatibleTimezone(): ?string {
		$aliases = array_diff(
			\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),
			\DateTimeZone::listIdentifiers(),
		);
		return $aliases === [] ? null : reset($aliases);
	}

	public static function dataEditUserSelfEditChangeTimezone(): array {
		return [
			'primary identifier' => ['Europe/Vienna'],
			'backward compatible alias' => [self::findBackwardCompatibleTimezone()],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataEditUserSelfEditChangeTimezone')]
	public function testEditUserSelfEditChangeTimezone(?string $timezone): void {
		if ($timezone === null) {
			$this->markTestSkipped('No backward compatible timezone aliases in this platform\'s tz database');
		}

		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');
		$targetUser = $this->createMock(IUser::class);
		$this->config->expects($this->once())
			->method('setUserValue')
			->with('UserToEdit', 'core', 'timezone', $timezone);
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->atLeastOnce())
			->method('isAdmin')
			->with('UserToEdit')
			->willReturn(false);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'timezone', $timezone)->getData());
	}

	public function testEditUserSelfEditChangeTimezoneInvalid(): void {
		$this->expectException(OCSException::class);

		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');
		$targetUser = $this->createMock(IUser::class);
		$this->config->expects($this->never())
			->method('setUserValue');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->atLeastOnce())
			->method('isAdmin')
			->with('UserToEdit')
			->willReturn(false);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->api->editUser('UserToEdit', 'timezone', 'Mars/Olympus_Mons');
	}

	public function testEditUserSubadminUserAccessible(): void {
		$this->appConfig
			->expects($this->once())
			->method('getValueInt')
			->with('files', 'max_quota', -1)
			->willReturn(-1);
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser->expects($this->once())
			->method('setQuota')
			->with('2.9 MB');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$backend = $this->createMock(UserInterface::class);
		$targetUser
			->expects($this->any())
			->method('getBackend')
			->willReturn($backend);

		$this->assertEquals([], $this->api->editUser('UserToEdit', 'quota', '3042824')->getData());
	}

	public function testEditUserSubadminUserInaccessible(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToEdit')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');

		$this->api->editUser('UserToEdit', 'quota', 'value');
	}

	public function testUpdateUserAsAdminMultipleFields(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('canChangeDisplayName')->willReturn(true);
		$backend = $this->createMock(UserInterface::class);
		$backend->method('implementsActions')->willReturn(true);
		$targetUser->method('getBackend')->willReturn($backend);
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$targetUser->expects($this->once())->method('setDisplayName')->with('New Name')->willReturn(true);
		$targetUser->expects($this->once())->method('setSystemEMailAddress')->with('new@example.com');

		$this->eventDispatcher->expects($this->never())
			->method('dispatchTyped');

		$result = $this->api->editUserMultiField('targetuser', displayName: 'New Name', email: 'new@example.com');

		$this->assertInstanceOf(DataResponse::class, $result);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateUserValidationErrorsCollected(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$longPassword = str_repeat('a', 470);

		$result = $this->api->editUserMultiField('targetuser', password: $longPassword, email: 'not-an-email');

		$this->assertInstanceOf(DataResponse::class, $result);
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result->getStatus());
		$data = $result->getData();
		$this->assertArrayHasKey('errors', $data);
		$this->assertArrayHasKey('password', $data['errors']);
		$this->assertArrayHasKey('email', $data['errors']);
	}

	public function testUpdateUserEmptyPayloadSucceeds(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$targetUser->expects($this->never())->method('setDisplayName');
		$targetUser->expects($this->never())->method('setPassword');

		$this->eventDispatcher->expects($this->never())
			->method('dispatchTyped');

		$result = $this->api->editUserMultiField('targetuser');

		$this->assertInstanceOf(DataResponse::class, $result);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateUserUnauthorized(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('regularuser');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('anotheruser');
		$this->userManager->method('get')->with('anotheruser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		// editUserMultiField uses OCSForbiddenException (not OCSException) for
		// permission failures — more semantically correct than the older editUser pattern.
		$this->expectException(OCSForbiddenException::class);
		$this->api->editUserMultiField('anotheruser', displayName: 'Hacked');
	}

	public function testUpdateUserNotFound(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$this->userManager->method('get')->with('ghost')->willReturn(null);

		$this->expectExceptionCode(OCSController::RESPOND_NOT_FOUND);
		$this->expectException(OCSException::class);
		$this->api->editUserMultiField('ghost', displayName: 'Ghost');
	}

	public function testUpdateUserGroupDiff(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$oldGroup = $this->createMock(IGroup::class);
		$oldGroup->method('getGID')->willReturn('oldgroup');
		$newGroup = $this->createMock(IGroup::class);
		$newGroup->method('getGID')->willReturn('newgroup');

		$this->groupManager->method('getUserGroupIds')->willReturn(['oldgroup']);
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->groupManager->method('get')->willReturnMap([
			['newgroup', $newGroup],
			['oldgroup', $oldGroup],
		]);

		$oldGroup->expects($this->once())->method('removeUser')->with($targetUser);
		$newGroup->expects($this->once())->method('addUser')->with($targetUser);
		$oldGroup->expects($this->never())->method('addUser');
		$newGroup->expects($this->never())->method('removeUser');

		$result = $this->api->editUserMultiField('targetuser', groups: ['newgroup']);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateUserSelfEditCannotChangeQuota(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('regularuser');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('regularuser');
		$this->userManager->method('get')->with('regularuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$targetUser->expects($this->never())->method('setQuota');

		$result = $this->api->editUserMultiField('regularuser', quota: 'none');
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result->getStatus());
		$this->assertArrayHasKey('quota', $result->getData()['errors']);
	}

	public function testUpdateUserSelfEditCannotChangeManager(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('regularuser');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('regularuser');
		$this->userManager->method('get')->with('regularuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$targetUser->expects($this->never())->method('setManagerUids');

		$result = $this->api->editUserMultiField('regularuser', manager: 'boss');
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result->getStatus());
		$this->assertArrayHasKey('manager', $result->getData()['errors']);
	}

	public function testUpdateUserDelegatedAdminCannotAddToAdminGroup(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('delegatedadmin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isDelegatedAdmin')->with('delegatedadmin')->willReturn(true);
		$this->groupManager->method('isInGroup')->with('targetuser', 'admin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);
		$this->groupManager->method('groupExists')->willReturn(true);

		$this->groupManager->method('getUserGroups')->willReturn([]);

		$adminGroup = $this->createMock(IGroup::class);
		$adminGroup->method('getGID')->willReturn('admin');
		// The admin group's addUser must never be called
		$adminGroup->expects($this->never())->method('addUser');

		$normalGroup = $this->createMock(IGroup::class);
		$normalGroup->method('getGID')->willReturn('staff');
		$normalGroup->expects($this->once())->method('addUser')->with($targetUser);

		$this->groupManager->method('get')->willReturnMap([
			['admin', $adminGroup],
			['staff', $normalGroup],
		]);

		$result = $this->api->editUserMultiField('targetuser', groups: ['admin', 'staff']);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	/**
	 * Wire up a sub-admin ('subadmin') editing an accessible account ('targetuser').
	 *
	 * @param list<string> $gids Every group of the scenario, mocked and returned by ID
	 * @param list<string> $subAdminGids Groups the caller is sub-admin of
	 * @param list<string> $memberGids Groups the account is currently a member of
	 * @return array{0: IUser&MockObject, 1: ISubAdmin&MockObject, 2: array<string, IGroup&MockObject>}
	 */
	private function mockSubAdminEditing(array $gids, array $subAdminGids, array $memberGids): array {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('subadmin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->groupManager->method('getUserGroupIds')->willReturn($memberGids);

		$groups = [];
		foreach ($gids as $gid) {
			$group = $this->createMock(IGroup::class);
			$group->method('getGID')->willReturn($gid);
			$groups[$gid] = $group;
		}
		$this->groupManager->method('get')
			->willReturnMap(array_map(fn (string $gid): array => [$gid, $groups[$gid]], $gids));

		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->with($currentUser, $targetUser)->willReturn(true);
		$subAdmin->method('getSubAdminsGroups')
			->willReturn(array_map(fn (string $gid): IGroup => $groups[$gid], $subAdminGids));
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		return [$targetUser, $subAdmin, $groups];
	}

	public function testUpdateUserSubAdminCanAddToOwnGroup(): void {
		[$targetUser, , $groups] = $this->mockSubAdminEditing(
			gids: ['staff', 'marketing'],
			subAdminGids: ['staff'],
			memberGids: ['marketing'],
		);

		$groups['staff']->expects($this->once())->method('addUser')->with($targetUser);
		// The membership the sub-admin cannot administer is repeated, not changed
		$groups['marketing']->expects($this->never())->method('addUser');
		$groups['marketing']->expects($this->never())->method('removeUser');

		$result = $this->api->editUserMultiField('targetuser', groups: ['marketing', 'staff']);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateUserSubAdminCannotAddToForeignGroup(): void {
		[, , $groups] = $this->mockSubAdminEditing(
			gids: ['staff', 'secret'],
			subAdminGids: ['staff'],
			memberGids: ['staff'],
		);

		$groups['secret']->expects($this->never())->method('addUser');

		$result = $this->api->editUserMultiField('targetuser', groups: ['staff', 'secret']);
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result->getStatus());
		$this->assertSame('Insufficient privileges for group secret', $result->getData()['errors']['groups']);
	}

	public function testUpdateUserSubAdminCanRemoveFromOwnGroup(): void {
		[$targetUser, , $groups] = $this->mockSubAdminEditing(
			gids: ['staff', 'sales'],
			subAdminGids: ['staff', 'sales'],
			memberGids: ['staff', 'sales'],
		);

		$groups['staff']->expects($this->once())->method('removeUser')->with($targetUser);
		$groups['sales']->expects($this->never())->method('removeUser');

		$result = $this->api->editUserMultiField('targetuser', groups: ['sales']);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateUserSubAdminCannotRemoveLastGroupTheyAdminister(): void {
		[, , $groups] = $this->mockSubAdminEditing(
			gids: ['staff'],
			subAdminGids: ['staff'],
			memberGids: ['staff'],
		);

		$groups['staff']->expects($this->never())->method('removeUser');

		$result = $this->api->editUserMultiField('targetuser', groups: []);
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result->getStatus());
		$this->assertArrayHasKey('groups', $result->getData()['errors']);
	}

	public function testUpdateUserSubAdminKeepsGroupsOutsideTheirScope(): void {
		[, , $groups] = $this->mockSubAdminEditing(
			gids: ['staff', 'marketing'],
			subAdminGids: ['staff'],
			memberGids: ['staff', 'marketing'],
		);

		// The sub-admin UI only offers the groups they administer, so 'marketing' is
		// absent from the request without the sub-admin ever asking to remove it
		$groups['marketing']->expects($this->never())->method('removeUser');
		$groups['staff']->expects($this->never())->method('removeUser');

		$result = $this->api->editUserMultiField('targetuser', groups: ['staff']);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateUserSubAdminCannotChangeSubAdminGroups(): void {
		[, $subAdmin, ] = $this->mockSubAdminEditing(
			gids: ['staff'],
			subAdminGids: ['staff'],
			memberGids: ['staff'],
		);

		$subAdmin->expects($this->never())->method('createSubAdmin');

		$result = $this->api->editUserMultiField('targetuser', subadminGroups: ['staff']);
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result->getStatus());
		$this->assertArrayHasKey('subadminGroups', $result->getData()['errors']);
	}

	public function testUpdateUserCannotCreateSubAdminOfAdminGroup(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);

		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('getSubAdminsGroups')->willReturn([]);
		$subAdmin->method('isSubAdminOfGroup')->willReturn(false);
		// createSubAdmin must never be called for the admin group
		$subAdmin->expects($this->never())->method('createSubAdmin');
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$this->groupManager->method('groupExists')->willReturn(true);
		$this->groupManager->method('getUserGroups')->willReturn([]);

		$adminGroup = $this->createMock(IGroup::class);
		$adminGroup->method('getGID')->willReturn('admin');
		$this->groupManager->method('get')->willReturnMap([
			['admin', $adminGroup],
		]);

		$result = $this->api->editUserMultiField('targetuser', subadminGroups: ['admin']);
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateUserForceLanguageBlocksNonAdmin(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('regularuser');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('regularuser');
		$this->userManager->method('get')->with('regularuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		// force_language is set — regular users cannot change language
		$this->config->method('getSystemValue')
			->with('force_language', false)
			->willReturn('en');

		$result = $this->api->editUserMultiField('regularuser', language: 'de');
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result->getStatus());
		$this->assertArrayHasKey('language', $result->getData()['errors']);
	}

	public function testEditUserMultiFieldClearDisplayName(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('canChangeDisplayName')->willReturn(true);
		$backend = $this->createMock(UserInterface::class);
		$backend->method('implementsActions')->willReturn(true);
		$targetUser->method('getBackend')->willReturn($backend);
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$targetUser->expects($this->once())->method('setDisplayName')->with('')->willReturn(true);

		$result = $this->api->editUserMultiField('targetuser', displayName: '');
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testEditUserMultiFieldByAdminIsAudited(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($this->createMock(ISubAdmin::class));
		$this->l10nFactory->method('languageExists')->willReturn(true);

		$this->expectAuditEvent('users.user.account_updated', ['userId' => 'targetuser', 'field' => 'language'], 'Account of user "%s" was changed: %s');

		$result = $this->api->editUserMultiField('targetuser', quota: 'default', language: 'de');
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testEditUserMultiValueByAdminIsAudited(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('getSubAdmin')->willReturn($this->createMock(ISubAdmin::class));

		$collection = $this->createMock(IAccountPropertyCollection::class);
		$collection->expects($this->once())
			->method('removePropertyByValue')
			->with('old@example.com');
		$account = $this->createMock(IAccount::class);
		$account->method('getPropertyCollection')->willReturn($collection);
		$this->accountManager->method('getAccount')->willReturn($account);
		$this->accountManager->expects($this->once())
			->method('updateAccount')
			->with($account);

		$this->expectAuditEvent('users.user.account_updated', ['userId' => 'targetuser', 'field' => IAccountManager::COLLECTION_EMAIL], 'Account of user "%s" was changed: %s');

		$this->api->editUserMultiValue('targetuser', IAccountManager::COLLECTION_EMAIL, 'old@example.com', '');
	}

	public static function dataEditUserMultiValueAddEmailVerification(): array {
		return [
			'user adds own address' => ['bob', 'bob', false, '', 'alice@example.com', false],
			'user re-adds own address' => ['bob', 'bob', false, 'alice@example.com', 'alice@example.com', false],
			'admin adds own address' => ['admin', 'admin', true, '', 'admin2@example.com', false],
			'admin adds address for other user' => ['admin', 'bob', true, '', 'bob2@example.com', true],
			'admin replaces address for other user' => ['admin', 'bob', true, 'old@example.com', 'bob2@example.com', true],
			'subadmin adds address for user in their group' => ['subadmin', 'bob', false, '', 'bob2@example.com', true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataEditUserMultiValueAddEmailVerification')]
	public function testEditUserMultiValueAddEmailVerification(string $currentUid, string $targetUid, bool $isAdmin, string $key, string $value, bool $expectVerified): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn($currentUid);
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $currentUid === $targetUid ? $currentUser : $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn($targetUid);
		$targetUser->method('canEditProperty')->willReturn(true);
		$this->userManager->method('get')->with($targetUid)->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturnCallback(fn (string $uid): bool => $isAdmin && $uid === $currentUid);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isUserAccessible')->willReturnCallback(fn (IUser $a, IUser $b): bool => $a->getUID() === $b->getUID() || $a->getUID() === 'subadmin');
		$this->groupManager->method('getSubAdmin')->willReturn($subAdmin);

		$property = $this->createMock(IAccountProperty::class);
		$property->expects($expectVerified ? $this->once() : $this->never())
			->method('setLocallyVerified')
			->with(IAccountManager::VERIFIED);
		$collection = $this->createMock(IAccountPropertyCollection::class);
		$collection->expects($this->once())->method('removePropertyByValue')->with($key);
		$added = false;
		$collection->expects($this->once())->method('addPropertyWithDefaults')->with($value)
			->willReturnCallback(function () use (&$added, $collection) {
				$added = true;
				return $collection;
			});
		$collection->method('getPropertyByValue')->willReturnCallback(function (string $v) use (&$added, $value, $property) {
			return $added && $v === $value ? $property : null;
		});
		$account = $this->createMock(IAccount::class);
		$account->method('getPropertyCollection')->willReturn($collection);
		$this->accountManager->method('getAccount')->willReturn($account);
		$this->accountManager->expects($this->once())->method('updateAccount')->with($account);

		$this->api->editUserMultiValue($targetUid, IAccountManager::COLLECTION_EMAIL, $key, $value);
	}

	public static function dataEditUserMultiValueDisabledAdditionalEmail(): array {
		return [
			'value' => [IAccountManager::COLLECTION_EMAIL, 'alice@private.example'],
			'scope' => [IAccountManager::COLLECTION_EMAIL . 'Scope', IAccountManager::SCOPE_PRIVATE],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEditUserMultiValueDisabledAdditionalEmail')]
	public function testEditUserMultiValueDisabledAdditionalEmail(string $collectionName, string $value): void {
		$this->disabledProperties = [IAccountManager::COLLECTION_EMAIL];

		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('alice');
		$currentUser->method('canEditProperty')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($currentUser);
		$this->userManager->method('get')->with('alice')->willReturn($currentUser);
		$this->groupManager->method('getSubAdmin')->willReturn($this->createMock(ISubAdmin::class));

		$this->accountManager->expects($this->never())->method('updateAccount');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(103);
		$this->api->editUserMultiValue('alice', $collectionName, '', $value);
	}

	public function testEditUserMultiValueRejectsExistingAddress(): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($currentUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('bob');
		$this->userManager->method('get')->with('bob')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturnCallback(fn (string $uid): bool => $uid === 'admin');
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($this->createMock(ISubAdmin::class));

		$collection = $this->createMock(IAccountPropertyCollection::class);
		$collection->method('getPropertyByValue')
			->with('existing@example.com')
			->willReturn($this->createMock(IAccountProperty::class));
		$collection->expects($this->never())->method('removePropertyByValue');
		$collection->expects($this->never())->method('addPropertyWithDefaults');
		$account = $this->createMock(IAccount::class);
		$account->method('getPropertyCollection')->willReturn($collection);
		$this->accountManager->method('getAccount')->willReturn($account);
		$this->accountManager->expects($this->never())->method('updateAccount');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);
		$this->api->editUserMultiValue('bob', IAccountManager::COLLECTION_EMAIL, 'old@example.com', 'Existing@example.com ');
	}

	public static function dataEditUserMultiValuePreservesScope(): array {
		return [
			'federated scope preserved' => [IAccountManager::SCOPE_FEDERATED, 'old@example.com', 'new@example.com', IAccountManager::SCOPE_FEDERATED],
			'published scope preserved' => [IAccountManager::SCOPE_PUBLISHED, 'old@example.com', 'new@example.com', IAccountManager::SCOPE_PUBLISHED],
			'private scope preserved' => [IAccountManager::SCOPE_PRIVATE, 'old@example.com', 'new@example.com', IAccountManager::SCOPE_PRIVATE],
			'unknown key defaults to local scope' => [IAccountManager::SCOPE_FEDERATED, 'missing@example.com', 'new@example.com', IAccountManager::SCOPE_LOCAL],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEditUserMultiValuePreservesScope')]
	public function testEditUserMultiValuePreservesScope(
		string $initialScope,
		string $key,
		string $newValue,
		string $expectedScope,
	): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$user->method('canEditProperty')->willReturn(true);
		$this->userSession->method('getUser')->willReturn($user);
		$this->userManager->method('get')->with('bob')->willReturn($user);
		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isDelegatedAdmin')->willReturn(false);
		$this->groupManager->method('getSubAdmin')->willReturn($this->createMock(ISubAdmin::class));

		$existing = new AccountProperty(
			IAccountManager::COLLECTION_EMAIL,
			'old@example.com',
			$initialScope,
			IAccountManager::NOT_VERIFIED,
			'',
		);
		$existing->setLocallyVerified(IAccountManager::VERIFIED);

		$collection = new AccountPropertyCollection(IAccountManager::COLLECTION_EMAIL);
		$collection->addProperty($existing);

		$account = $this->createMock(IAccount::class);
		$account->method('getPropertyCollection')
			->with(IAccountManager::COLLECTION_EMAIL)
			->willReturn($collection);
		$this->accountManager->method('getAccount')->with($user)->willReturn($account);
		$this->accountManager->expects($this->once())->method('updateAccount')->with($account);

		$this->api->editUserMultiValue('bob', IAccountManager::COLLECTION_EMAIL, $key, $newValue);

		$updated = $collection->getPropertyByValue($newValue);
		$this->assertNotNull($updated);
		$this->assertSame($expectedScope, $updated->getScope());
		$this->assertSame(IAccountManager::NOT_VERIFIED, $updated->getLocallyVerified());
		if ($key === 'old@example.com') {
			$this->assertNull($collection->getPropertyByValue('old@example.com'));
		}
	}

	public function testEditUserPasswordByAdminIsNotAuditedAsAccountUpdate(): void {
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($loggedInUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$targetUser->method('canChangePassword')->willReturn(true);
		$targetUser->method('getBackend')->willReturn($this->createMock(UserInterface::class));
		$targetUser->expects($this->once())
			->method('setPassword')
			->with('NewPassword');
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);
		$this->groupManager->method('getSubAdmin')->willReturn($this->createMock(ISubAdmin::class));

		$this->eventDispatcher->expects($this->never())
			->method('dispatchTyped');

		$this->api->editUser('targetuser', 'password', 'NewPassword');
	}

	public static function dataWipeUserDevices(): array {
		return [
			'tokens marked for wipe' => [true],
			'no wipeable tokens' => [false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataWipeUserDevices')]
	public function testWipeUserDevices(bool $marked): void {
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($loggedInUser);

		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')->willReturn('targetuser');
		$this->userManager->method('get')->with('targetuser')->willReturn($targetUser);

		$this->groupManager->method('isAdmin')->willReturnCallback(fn (string $uid): bool => $uid === 'admin');
		$this->groupManager->method('getSubAdmin')->willReturn($this->createMock(ISubAdmin::class));

		$this->remoteWipe->expects($this->once())
			->method('markAllTokensForWipe')
			->with($targetUser)
			->willReturn($marked);

		if ($marked) {
			$this->expectAuditEvent('auth.remote_wipe.requested', ['userId' => 'targetuser'], 'Remote wipe was requested for all devices of user "%s"');
		} else {
			$this->eventDispatcher->expects($this->never())
				->method('dispatchTyped');
		}

		$this->api->wipeUserDevices('targetuser');
	}

	private function expectAuditEvent(string $operation, array $parameters, string $message): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === $operation
				&& $event->getParameters() === $parameters
				&& $event->getLogMessage() === $message));
	}

	public function testDeleteUserNotExistingUser(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UserToEdit');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToDelete')
			->willReturn(null);

		$this->api->deleteUser('UserToDelete');
	}

	public function testDeleteUserSelf(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('UID');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UID');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToDelete')
			->willReturn($targetUser);

		$this->api->deleteUser('UserToDelete');
	}

	public function testDeleteSuccessfulUserAsAdmin(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UID');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToDelete')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$targetUser
			->expects($this->once())
			->method('delete')
			->willReturn(true);

		$this->assertEquals([], $this->api->deleteUser('UserToDelete')->getData());
	}

	public function testDeleteUnsuccessfulUserAsAdmin(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UID');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToDelete')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$targetUser
			->expects($this->once())
			->method('delete')
			->willReturn(false);

		$this->api->deleteUser('UserToDelete');
	}

	public function testDeleteSuccessfulUserAsSubadmin(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UID');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToDelete')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->once())
			->method('delete')
			->willReturn(true);

		$this->assertEquals([], $this->api->deleteUser('UserToDelete')->getData());
	}

	public function testDeleteUnsuccessfulUserAsSubadmin(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UID');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToDelete')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->once())
			->method('delete')
			->willReturn(false);

		$this->api->deleteUser('UserToDelete');
	}

	public function testDeleteUserAsSubAdminAndUserIsNotAccessible(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UID');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToDelete')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->api->deleteUser('UserToDelete');
	}

	public function testGetUsersGroupsTargetUserNotExisting(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->api->getUsersGroups('UserToLookup');
	}

	public function testGetUsersGroupsSelfTargetted(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->exactly(3))
			->method('getUID')
			->willReturn('UserToLookup');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UserToLookup');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToLookup')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('getUserGroupIds')
			->with($targetUser)
			->willReturn(['DummyValue']);

		$this->assertEquals(['groups' => ['DummyValue']], $this->api->getUsersGroups('UserToLookup')->getData());
	}

	public function testGetUsersGroupsForAdminUser(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->exactly(3))
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UserToLookup');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToLookup')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('getUserGroupIds')
			->with($targetUser)
			->willReturn(['DummyValue']);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);

		$this->assertEquals(['groups' => ['DummyValue']], $this->api->getUsersGroups('UserToLookup')->getData());
	}

	public function testGetUsersGroupsForSubAdminUserAndUserIsAccessible(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->exactly(3))
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UserToLookup');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToLookup')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$group1 = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$group1
			->expects($this->any())
			->method('getGID')
			->willReturn('Group1');
		$group2 = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$group2
			->expects($this->any())
			->method('getGID')
			->willReturn('Group2');
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->with($loggedInUser)
			->willReturn([$group1, $group2]);
		$this->groupManager
			->expects($this->any())
			->method('getUserGroupIds')
			->with($targetUser)
			->willReturn(['Group1']);

		$this->assertEquals(['groups' => ['Group1']], $this->api->getUsersGroups('UserToLookup')->getData());
	}

	public function testGetUsersGroupsForSubAdminUserAndUserIsInaccessible(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->exactly(3))
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('UserToLookup');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToLookup')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->any())
			->method('getUserGroupIds')
			->with($targetUser)
			->willReturn(['Group1']);

		$this->api->getUsersGroups('UserToLookup');
	}

	public function testAddToGroupWithTargetGroupNotExisting(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(102);

		$this->groupManager->expects($this->once())
			->method('get')
			->with('GroupToAddTo')
			->willReturn(null);

		$this->api->addToGroup('TargetUser', 'GroupToAddTo');
	}

	public function testAddToGroupWithNoGroupSpecified(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);

		$this->api->addToGroup('TargetUser');
	}

	public function testAddToGroupWithTargetUserNotExisting(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(103);

		$targetGroup = $this->createMock(IGroup::class);
		$this->groupManager->expects($this->once())
			->method('get')
			->with('GroupToAddTo')
			->willReturn($targetGroup);

		$this->api->addToGroup('TargetUser', 'GroupToAddTo');
	}

	public function testAddToGroupNoSubadmin(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(104);

		$targetUser = $this->createMock(IUser::class);
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser->expects($this->exactly(2))
			->method('getUID')
			->willReturn('subadmin');

		$targetGroup = $this->createMock(IGroup::class);
		$targetGroup->expects($this->never())
			->method('addUser')
			->with($targetUser);

		$this->groupManager->expects($this->once())
			->method('get')
			->with('GroupToAddTo')
			->willReturn($targetGroup);

		$subAdminManager = $this->createMock(SubAdmin::class);
		$subAdminManager->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($loggedInUser, $targetGroup)
			->willReturn(false);

		$this->groupManager->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);

		$this->userManager->expects($this->once())
			->method('get')
			->with('TargetUser')
			->willReturn($targetUser);

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->api->addToGroup('TargetUser', 'GroupToAddTo');
	}

	public function testAddToGroupSuccessAsSubadmin(): void {
		$targetUser = $this->createMock(IUser::class);
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser->expects($this->exactly(2))
			->method('getUID')
			->willReturn('subadmin');

		$targetGroup = $this->createMock(IGroup::class);
		$targetGroup->expects($this->once())
			->method('addUser')
			->with($targetUser);

		$this->groupManager->expects($this->once())
			->method('get')
			->with('GroupToAddTo')
			->willReturn($targetGroup);

		$subAdminManager = $this->createMock(SubAdmin::class);
		$subAdminManager->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($loggedInUser, $targetGroup)
			->willReturn(true);

		$subAdminManager->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);

		$this->groupManager->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);

		$this->userManager->expects($this->once())
			->method('get')
			->with('TargetUser')
			->willReturn($targetUser);

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->assertEquals(new DataResponse(), $this->api->addToGroup('TargetUser', 'GroupToAddTo'));
	}

	public function testAddInvisibleUserToGroupFailAsSubadmin(): void {
		$targetUser = $this->createMock(IUser::class);
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('subadmin');

		$targetGroup = $this->createMock(IGroup::class);

		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('GroupToAddTo')
			->willReturn($targetGroup);

		$subAdminManager = $this->createMock(SubAdmin::class);
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($loggedInUser, $targetGroup)
			->willReturn(true);

		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(false);

		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);

		$this->userManager
			->expects($this->once())
			->method('get')
			->with('TargetUser')
			->willReturn($targetUser);

		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(104);
		$this->api->addToGroup('TargetUser', 'GroupToAddTo');
	}

	public function testAddToGroupSuccessAsAdmin(): void {
		$targetUser = $this->createMock(IUser::class);
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser->expects($this->exactly(2))
			->method('getUID')
			->willReturn('admin');

		$targetGroup = $this->createMock(IGroup::class);
		$targetGroup->expects($this->once())
			->method('addUser')
			->with($targetUser);

		$this->groupManager->expects($this->once())
			->method('get')
			->with('GroupToAddTo')
			->willReturn($targetGroup);

		$subAdminManager = $this->createMock(SubAdmin::class);
		$subAdminManager->expects($this->never())
			->method('isSubAdminOfGroup');

		$this->groupManager->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager->expects($this->once())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);

		$this->userManager->expects($this->once())
			->method('get')
			->with('TargetUser')
			->willReturn($targetUser);

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->assertEquals(new DataResponse(), $this->api->addToGroup('TargetUser', 'GroupToAddTo'));
	}

	public function testRemoveFromGroupWithNoTargetGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->api->removeFromGroup('TargetUser', '');
	}

	public function testRemoveFromGroupWithEmptyTargetGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);

		$this->api->removeFromGroup('TargetUser', '');
	}

	public function testRemoveFromGroupWithNotExistingTargetGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(102);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('TargetGroup')
			->willReturn(null);

		$this->api->removeFromGroup('TargetUser', 'TargetGroup');
	}

	public function testRemoveFromGroupWithNotExistingTargetUser(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(103);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('TargetGroup')
			->willReturn($targetGroup);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('TargetUser')
			->willReturn(null);

		$this->api->removeFromGroup('TargetUser', 'TargetGroup');
	}

	public function testRemoveFromGroupWithoutPermission(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(104);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('unauthorizedUser');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('TargetGroup')
			->willReturn($targetGroup);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('TargetUser')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('unauthorizedUser')
			->willReturn(false);

		$this->api->removeFromGroup('TargetUser', 'TargetGroup');
	}

	public function testRemoveFromGroupAsAdminFromAdmin(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Cannot remove yourself from the admin group');
		$this->expectExceptionCode(105);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('admin');
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$targetGroup
			->expects($this->once())
			->method('getGID')
			->willReturn('admin');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('admin')
			->willReturn($targetGroup);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('Admin')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->any())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);

		$this->api->removeFromGroup('Admin', 'admin');
	}

	public function testRemoveFromGroupAsSubAdminFromSubAdmin(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Cannot remove yourself from this group as you are a sub-admin');
		$this->expectExceptionCode(105);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser
			->expects($this->once())
			->method('getUID')
			->willReturn('subadmin');
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$targetGroup
			->expects($this->any())
			->method('getGID')
			->willReturn('subadmin');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('subadmin')
			->willReturn($targetGroup);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('SubAdmin')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($loggedInUser, $targetGroup)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->any())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);

		$this->api->removeFromGroup('SubAdmin', 'subadmin');
	}

	public function testRemoveFromGroupAsSubAdminFromLastSubAdminGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Not viable to remove user from the last group you are sub-admin of');
		$this->expectExceptionCode(105);

		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$targetGroup
			->expects($this->any())
			->method('getGID')
			->willReturn('subadmin');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('subadmin')
			->willReturn($targetGroup);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('AnotherUser')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($loggedInUser, $targetGroup)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->with($loggedInUser)
			->willReturn([$targetGroup]);

		$this->groupManager
			->expects($this->any())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getUserGroupIds')
			->with($targetUser)
			->willReturn(['subadmin', 'other group']);

		$this->api->removeFromGroup('AnotherUser', 'subadmin');
	}

	public function testRemoveFromGroupSuccessful(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('admin')
			->willReturn($targetGroup);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('AnotherUser')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$this->groupManager
			->expects($this->any())
			->method('isAdmin')
			->with('admin')
			->willReturn(true);
		$targetGroup
			->expects($this->once())
			->method('removeUser')
			->with($targetUser);

		$this->assertEquals([], $this->api->removeFromGroup('AnotherUser', 'admin')->getData());
	}

	public function testAddSubAdminWithNotExistingTargetUser(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('User does not exist');
		$this->expectExceptionCode(101);

		$this->userManager
			->expects($this->once())
			->method('get')
			->with('NotExistingUser')
			->willReturn(null);

		$this->api->addSubAdmin('NotExistingUser', '');
	}

	public function testAddSubAdminWithNotExistingTargetGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Group does not exist');
		$this->expectExceptionCode(102);

		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('ExistingUser')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('NotExistingGroup')
			->willReturn(null);

		$this->api->addSubAdmin('ExistingUser', 'NotExistingGroup');
	}

	public function testAddSubAdminToAdminGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Cannot create sub-admins for admin group');
		$this->expectExceptionCode(103);

		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$targetGroup
			->expects($this->once())
			->method('getGID')
			->willReturn('admin');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('ExistingUser')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('ADmiN')
			->willReturn($targetGroup);

		$this->api->addSubAdmin('ExistingUser', 'ADmiN');
	}

	public function testAddSubAdminTwice(): void {
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('ExistingUser')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('TargetGroup')
			->willReturn($targetGroup);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($targetUser, $targetGroup)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->assertEquals([], $this->api->addSubAdmin('ExistingUser', 'TargetGroup')->getData());
	}

	public function testAddSubAdminSuccessful(): void {
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('ExistingUser')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('TargetGroup')
			->willReturn($targetGroup);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($targetUser, $targetGroup)
			->willReturn(false);
		$subAdminManager
			->expects($this->once())
			->method('createSubAdmin')
			->with($targetUser, $targetGroup);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->assertEquals([], $this->api->addSubAdmin('ExistingUser', 'TargetGroup')->getData());
	}

	public function testRemoveSubAdminNotExistingTargetUser(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('User does not exist');
		$this->expectExceptionCode(101);

		$this->userManager
			->expects($this->once())
			->method('get')
			->with('NotExistingUser')
			->willReturn(null);

		$this->api->removeSubAdmin('NotExistingUser', 'GroupToDeleteFrom');
	}

	public function testRemoveSubAdminNotExistingTargetGroup(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Group does not exist');
		$this->expectExceptionCode(101);

		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('ExistingUser')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('GroupToDeleteFrom')
			->willReturn(null);

		$this->api->removeSubAdmin('ExistingUser', 'GroupToDeleteFrom');
	}

	public function testRemoveSubAdminFromNotASubadmin(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('User is not a sub-admin of this group');
		$this->expectExceptionCode(102);

		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('ExistingUser')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('GroupToDeleteFrom')
			->willReturn($targetGroup);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($targetUser, $targetGroup)
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->api->removeSubAdmin('ExistingUser', 'GroupToDeleteFrom');
	}

	public function testRemoveSubAdminSuccessful(): void {
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('ExistingUser')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('get')
			->with('GroupToDeleteFrom')
			->willReturn($targetGroup);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isSubAdminOfGroup')
			->with($targetUser, $targetGroup)
			->willReturn(true);
		$subAdminManager
			->expects($this->once())
			->method('deleteSubAdmin')
			->with($targetUser, $targetGroup);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->assertEquals([], $this->api->removeSubAdmin('ExistingUser', 'GroupToDeleteFrom')->getData());
	}

	public function testGetUserSubAdminGroupsNotExistingTargetUser(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('User does not exist');
		$this->expectExceptionCode(404);

		$this->userManager
			->expects($this->once())
			->method('get')
			->with('RequestedUser')
			->willReturn(null);

		$this->api->getUserSubAdminGroups('RequestedUser');
	}

	public function testGetUserSubAdminGroupsWithGroups(): void {
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetGroup = $this->getMockBuilder('\OCP\IGroup')->disableOriginalConstructor()->getMock();
		$targetGroup
			->expects($this->once())
			->method('getGID')
			->willReturn('TargetGroup');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('RequestedUser')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()->getMock();
		$subAdminManager
			->expects($this->once())
			->method('getSubAdminsGroups')
			->with($targetUser)
			->willReturn([$targetGroup]);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->assertEquals(['TargetGroup'], $this->api->getUserSubAdminGroups('RequestedUser')->getData());
	}

	public function testEnableUser(): void {
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser->expects($this->once())
			->method('setEnabled')
			->with(true);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('RequestedUser')
			->willReturn($targetUser);
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->exactly(3))
			->method('getUID')
			->willReturn('admin');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->willReturn(true);

		$this->assertEquals([], $this->api->enableUser('RequestedUser')->getData());
	}

	public function testDisableUser(): void {
		$targetUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$targetUser->expects($this->once())
			->method('setEnabled')
			->with(false);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('RequestedUser')
			->willReturn($targetUser);
		$loggedInUser = $this->getMockBuilder(IUser::class)->disableOriginalConstructor()->getMock();
		$loggedInUser
			->expects($this->exactly(3))
			->method('getUID')
			->willReturn('admin');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->willReturn(true);

		$this->assertEquals([], $this->api->disableUser('RequestedUser')->getData());
	}

	public function testGetCurrentUserLoggedIn(): void {
		$user = $this->createMock(IUser::class);
		$user->expects($this->once())->method('getUID')->willReturn('UID');

		$this->userSession->expects($this->once())->method('getUser')
			->willReturn($user);

		/** @var UsersController | MockObject $api */
		$api = $this->getMockBuilder(UsersController::class)
			->setConstructorArgs([
				'provisioning_api',
				$this->request,
				$this->userManager,
				$this->config,
				$this->groupManager,
				$this->userSession,
				$this->accountManager,
				$this->subAdminManager,
				$this->l10nFactory,
				$this->rootFolder,
				$this->urlGenerator,
				$this->logger,
				$this->newUserMailHelper,
				$this->secureRandom,
				$this->remoteWipe,
				$this->knownUserService,
				$this->eventDispatcher,
				$this->phoneNumberUtil,
				$this->appManager,
				$this->appConfig,
				$this->groupDisplayNameCache,
				Server::get(ISetupManager::class),
			])
			->onlyMethods(['getUserData'])
			->getMock();

		$api->expects($this->once())->method('getUserData')->with('UID', true)
			->willReturn(
				[
					'id' => 'UID',
					'enabled' => 'true',
					'quota' => ['DummyValue'],
					'email' => 'demo@nextcloud.com',
					'displayname' => 'Demo User',
					'display-name' => 'Demo User',
					'phone' => 'phone',
					'address' => 'address',
					'website' => 'website',
					'twitter' => 'twitter',
					'bluesky' => 'bluesky',
					'fediverse' => 'fediverse',
					'organisation' => 'organisation',
					'role' => 'role',
					'headline' => 'headline',
					'biography' => 'biography',
					'profile_enabled' => '1',
					'pronouns' => 'they/them',
				]
			);

		$expected = [
			'id' => 'UID',
			'enabled' => 'true',
			'quota' => ['DummyValue'],
			'email' => 'demo@nextcloud.com',
			'displayname' => 'Demo User',
			'display-name' => 'Demo User',
			'phone' => 'phone',
			'address' => 'address',
			'website' => 'website',
			'twitter' => 'twitter',
			'bluesky' => 'bluesky',
			'fediverse' => 'fediverse',
			'organisation' => 'organisation',
			'role' => 'role',
			'headline' => 'headline',
			'biography' => 'biography',
			'profile_enabled' => '1',
			'pronouns' => 'they/them',
		];

		$this->assertSame($expected, $api->getCurrentUser()->getData());
	}

	public function testGetCurrentUserNotLoggedIn(): void {
		$this->expectException(OCSException::class);

		$this->userSession->expects($this->once())->method('getUser')
			->willReturn(null);

		$this->api->getCurrentUser();
	}

	public function testGetUser(): void {
		$loggedInUser = $this->createMock(IUser::class);
		$loggedInUser
			->method('getUID')
			->willReturn('currentuser');
		$this->userSession
			->method('getUser')
			->willReturn($loggedInUser);

		/** @var UsersController | MockObject $api */
		$api = $this->getMockBuilder(UsersController::class)
			->setConstructorArgs([
				'provisioning_api',
				$this->request,
				$this->userManager,
				$this->config,
				$this->groupManager,
				$this->userSession,
				$this->accountManager,
				$this->subAdminManager,
				$this->l10nFactory,
				$this->rootFolder,
				$this->urlGenerator,
				$this->logger,
				$this->newUserMailHelper,
				$this->secureRandom,
				$this->remoteWipe,
				$this->knownUserService,
				$this->eventDispatcher,
				$this->phoneNumberUtil,
				$this->appManager,
				$this->appConfig,
				$this->groupDisplayNameCache,
				Server::get(ISetupManager::class),
			])
			->onlyMethods(['getUserData'])
			->getMock();

		$expected = [
			'id' => 'UID',
			'enabled' => 'true',
			'quota' => ['DummyValue'],
			'email' => 'demo@nextcloud.com',
			'phone' => 'phone',
			'address' => 'address',
			'website' => 'website',
			'twitter' => 'twitter',
			'bluesky' => 'bluesky',
			'fediverse' => 'fediverse',
			'displayname' => 'Demo User',
			'display-name' => 'Demo User',
			'organisation' => 'organisation',
			'role' => 'role',
			'headline' => 'headline',
			'biography' => 'biography',
			'profile_enabled' => '1',
			'pronouns' => 'they/them',
		];

		$api->expects($this->exactly(2))
			->method('getUserData')
			->willReturnMap([
				['uid', false, $expected],
				['currentuser', true, $expected],
			]);

		$this->assertSame($expected, $api->getUser('uid')->getData());

		$this->assertSame($expected, $api->getUser('currentuser')->getData());
	}

	public function testResendWelcomeMessageWithNotExistingTargetUser(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$this->userManager
			->expects($this->once())
			->method('get')
			->with('NotExistingUser')
			->willReturn(null);

		$this->api->resendWelcomeMessage('NotExistingUser');
	}

	public function testResendWelcomeMessageAsSubAdminAndUserIsNotAccessible(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(998);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('subadmin');
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn($targetUser);
		$this->groupManager
			->expects($this->once())
			->method('isAdmin')
			->with('subadmin')
			->willReturn(false);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(false);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);

		$this->api->resendWelcomeMessage('UserToGet');
	}

	public function testResendWelcomeMessageNoEmail(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Email address not available');
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('logged-user-id');
		$targetUser
			->expects($this->once())
			->method('getEmailAddress')
			->willReturn('');

		$this->api->resendWelcomeMessage('UserToGet');
	}

	public function testResendWelcomeMessageNullEmail(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Email address not available');
		$this->expectExceptionCode(101);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('logged-user-id');
		$targetUser
			->expects($this->once())
			->method('getEmailAddress')
			->willReturn(null);

		$this->api->resendWelcomeMessage('UserToGet');
	}

	public function testResendWelcomeMessageSuccess(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->method('getUID')
			->willReturn('logged-user-id');
		$targetUser
			->method('getUID')
			->willReturn('user-id');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->once())
			->method('getEmailAddress')
			->willReturn('abc@example.org');
		$emailTemplate = $this->createMock(IEMailTemplate::class);
		$this->newUserMailHelper
			->expects($this->once())
			->method('generateTemplate')
			->willReturn($emailTemplate);
		$this->newUserMailHelper
			->expects($this->once())
			->method('sendMail')
			->with($targetUser, $emailTemplate);

		$this->expectAuditEvent('users.user.welcome_email_sent', ['userId' => 'user-id'], 'Welcome email was sent to user "%s"');

		$this->api->resendWelcomeMessage('UserToGet');
	}

	public function testResendWelcomeMessageSuccessWithFallbackLanguage(): void {
		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->method('getUID')
			->willReturn('logged-user-id');
		$targetUser
			->method('getUID')
			->willReturn('user-id');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->once())
			->method('getEmailAddress')
			->willReturn('abc@example.org');
		$emailTemplate = $this->createMock(IEMailTemplate::class);
		$this->newUserMailHelper
			->expects($this->once())
			->method('generateTemplate')
			->willReturn($emailTemplate);
		$this->newUserMailHelper
			->expects($this->once())
			->method('sendMail')
			->with($targetUser, $emailTemplate);

		$this->api->resendWelcomeMessage('UserToGet');
	}

	public function testResendWelcomeMessageFailed(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionMessage('Sending email failed');
		$this->expectExceptionCode(102);

		$loggedInUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$targetUser = $this->getMockBuilder(IUser::class)
			->disableOriginalConstructor()
			->getMock();
		$loggedInUser
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('logged-user-id');
		$targetUser
			->method('getUID')
			->willReturn('user-id');
		$this->userSession
			->expects($this->once())
			->method('getUser')
			->willReturn($loggedInUser);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('UserToGet')
			->willReturn($targetUser);
		$subAdminManager = $this->getMockBuilder('OC\SubAdmin')
			->disableOriginalConstructor()
			->getMock();
		$subAdminManager
			->expects($this->once())
			->method('isUserAccessible')
			->with($loggedInUser, $targetUser)
			->willReturn(true);
		$this->groupManager
			->expects($this->once())
			->method('getSubAdmin')
			->willReturn($subAdminManager);
		$targetUser
			->expects($this->once())
			->method('getEmailAddress')
			->willReturn('abc@example.org');
		$emailTemplate = $this->createMock(IEMailTemplate::class);
		$this->newUserMailHelper
			->expects($this->once())
			->method('generateTemplate')
			->willReturn($emailTemplate);
		$this->newUserMailHelper
			->expects($this->once())
			->method('sendMail')
			->with($targetUser, $emailTemplate)
			->willThrowException(new \Exception());

		$this->api->resendWelcomeMessage('UserToGet');
	}

	public static function dataGetEditableFields(): array {
		return [
			[false, true, [
				IAccountManager::PROPERTY_ADDRESS,
				IAccountManager::PROPERTY_BIOGRAPHY,
				IAccountManager::PROPERTY_BIRTHDATE,
				IAccountManager::PROPERTY_EMAIL,
				IAccountManager::PROPERTY_FEDIVERSE,
				IAccountManager::PROPERTY_HEADLINE,
				IAccountManager::PROPERTY_ORGANISATION,
				IAccountManager::PROPERTY_PHONE,
				IAccountManager::PROPERTY_PROFILE_ENABLED,
				IAccountManager::PROPERTY_PRONOUNS,
				IAccountManager::PROPERTY_ROLE,
				IAccountManager::PROPERTY_TWITTER,
				IAccountManager::PROPERTY_BLUESKY,
				IAccountManager::PROPERTY_WEBSITE,
				IAccountManager::COLLECTION_EMAIL,
			]],
			[true, false, [
				IAccountManager::PROPERTY_ADDRESS,
				IAccountManager::PROPERTY_BIOGRAPHY,
				IAccountManager::PROPERTY_BIRTHDATE,
				IAccountManager::PROPERTY_DISPLAYNAME,
				IAccountManager::PROPERTY_FEDIVERSE,
				IAccountManager::PROPERTY_HEADLINE,
				IAccountManager::PROPERTY_ORGANISATION,
				IAccountManager::PROPERTY_PHONE,
				IAccountManager::PROPERTY_PROFILE_ENABLED,
				IAccountManager::PROPERTY_PRONOUNS,
				IAccountManager::PROPERTY_ROLE,
				IAccountManager::PROPERTY_TWITTER,
				IAccountManager::PROPERTY_BLUESKY,
				IAccountManager::PROPERTY_WEBSITE,
				IAccountManager::COLLECTION_EMAIL,
			]],
			[true, true, [
				IAccountManager::PROPERTY_ADDRESS,
				IAccountManager::PROPERTY_BIOGRAPHY,
				IAccountManager::PROPERTY_BIRTHDATE,
				IAccountManager::PROPERTY_DISPLAYNAME,
				IAccountManager::PROPERTY_EMAIL,
				IAccountManager::PROPERTY_FEDIVERSE,
				IAccountManager::PROPERTY_HEADLINE,
				IAccountManager::PROPERTY_ORGANISATION,
				IAccountManager::PROPERTY_PHONE,
				IAccountManager::PROPERTY_PROFILE_ENABLED,
				IAccountManager::PROPERTY_PRONOUNS,
				IAccountManager::PROPERTY_ROLE,
				IAccountManager::PROPERTY_TWITTER,
				IAccountManager::PROPERTY_BLUESKY,
				IAccountManager::PROPERTY_WEBSITE,
				IAccountManager::COLLECTION_EMAIL,
			]],
			[false, false, [
				IAccountManager::PROPERTY_ADDRESS,
				IAccountManager::PROPERTY_BIOGRAPHY,
				IAccountManager::PROPERTY_BIRTHDATE,
				IAccountManager::PROPERTY_FEDIVERSE,
				IAccountManager::PROPERTY_HEADLINE,
				IAccountManager::PROPERTY_ORGANISATION,
				IAccountManager::PROPERTY_PHONE,
				IAccountManager::PROPERTY_PROFILE_ENABLED,
				IAccountManager::PROPERTY_PRONOUNS,
				IAccountManager::PROPERTY_ROLE,
				IAccountManager::PROPERTY_TWITTER,
				IAccountManager::PROPERTY_BLUESKY,
				IAccountManager::PROPERTY_WEBSITE,
				IAccountManager::COLLECTION_EMAIL,
			]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataGetEditableFields')]
	public function testGetEditableFields(bool $allowedToChangeDisplayName, bool $allowedToChangeEmail, array $expected): void {
		$this->config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default) => match ($key) {
			'allow_user_to_change_display_name' => $allowedToChangeDisplayName,
			'allow_user_to_change_email' => $allowedToChangeEmail,
			default => throw new RuntimeException('Unexpected system config key: ' . $key),
		});

		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')
			->willReturn($user);

		$user->method('getUID')
			->willReturn('userId');
		$user->method('canEditProperty')
			->willReturnCallback(
				fn (string $property): bool => match($property) {
					IAccountManager::PROPERTY_DISPLAYNAME => $allowedToChangeDisplayName,
					IAccountManager::PROPERTY_EMAIL => $allowedToChangeEmail,
					default => true,
				}
			);

		$expectedResp = new DataResponse($expected);
		$this->assertEquals($expectedResp, $this->api->getEditableFields('userId'));
	}

	/**
	 * @param array<string, string> $additionalMails email address => locally verified state
	 */
	private function mockAccount($targetUser, $accountProperties, array $additionalMails = []) {
		$mockedProperties = [];

		foreach ($accountProperties as $propertyName => $data) {
			$mockedProperty = $this->createMock(IAccountProperty::class);
			$mockedProperty->method('getValue')->willReturn($data['value'] ?? '');
			$mockedProperty->method('getScope')->willReturn($data['scope'] ?? '');
			$mockedProperties[] = [$propertyName, $mockedProperty];
		}

		$mailProperties = [];
		foreach ($additionalMails as $email => $verified) {
			$mailProperty = $this->createMock(IAccountProperty::class);
			$mailProperty->method('getValue')->willReturn($email);
			$mailProperty->method('getLocallyVerified')->willReturn($verified);
			$mailProperties[] = $mailProperty;
		}
		$mailCollection = $this->createMock(IAccountPropertyCollection::class);
		$mailCollection->method('getProperties')->willReturn($mailProperties);

		$account = $this->createMock(IAccount::class);
		$account->method('getProperty')
			->willReturnMap($mockedProperties);
		$account->method('getPropertyCollection')
			->with(IAccountManager::COLLECTION_EMAIL)
			->willReturn($mailCollection);

		$this->accountManager->expects($this->any())->method('getAccount')
			->with($targetUser)
			->willReturn($account);
	}

	public function testFillStorageInfoCountsOnlyUserFiles(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getQuota')->willReturn('10 MB');

		$rootEntry = $this->createMock(ICacheEntry::class);
		$rootEntry->method('getSize')->willReturn(10485760);
		$filesEntry = $this->createMock(ICacheEntry::class);
		$filesEntry->method('getSize')->willReturn(3145728);
		// On object store the home root also includes trashbin, versions and uploads
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnMap([
			['', $rootEntry],
			['files', $filesEntry],
		]);
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willReturn($cache);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$api = new UsersController(
			'provisioning_api',
			$this->request,
			$this->userManager,
			$this->config,
			$this->groupManager,
			$this->userSession,
			$this->accountManager,
			$this->subAdminManager,
			$this->l10nFactory,
			$this->rootFolder,
			$this->urlGenerator,
			$this->logger,
			$this->newUserMailHelper,
			$this->secureRandom,
			$this->remoteWipe,
			$this->knownUserService,
			$this->eventDispatcher,
			$this->phoneNumberUtil,
			$this->appManager,
			$this->appConfig,
			$this->groupDisplayNameCache,
			Server::get(ISetupManager::class),
		);

		$this->assertSame([
			'free' => 7340032,
			'used' => 3145728,
			'total' => 10485760,
			'relative' => 30.0,
			'quota' => 10485760,
		], self::invokePrivate($api, 'fillStorageInfo', [$user]));
	}
}
