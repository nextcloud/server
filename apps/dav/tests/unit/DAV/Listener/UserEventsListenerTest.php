<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\DAV\Listener;

use OCA\DAV\BackgroundJob\UserStatusAutomation;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Proxy\ProxyMapper;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\SyncService;
use OCA\DAV\Db\AbsenceMapper;
use OCA\DAV\Db\PropertyMapper;
use OCA\DAV\Listener\UserEventsListener;
use OCA\DAV\Service\ExampleContactService;
use OCA\DAV\Service\ExampleEventService;
use OCP\BackgroundJob\IJobList;
use OCP\Defaults;
use OCP\IUser;
use OCP\IUserManager;
use OCP\User\Events\UserConfigChangedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\User\Events\UserIdUnassignedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class UserEventsListenerTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private SyncService&MockObject $syncService;
	private CalDavBackend&MockObject $calDavBackend;
	private CardDavBackend&MockObject $cardDavBackend;
	private Defaults&MockObject $defaults;
	private ExampleContactService&MockObject $exampleContactService;
	private ExampleEventService&MockObject $exampleEventService;
	private LoggerInterface&MockObject $logger;
	private IJobList&MockObject $jobList;
	private ProxyMapper&MockObject $proxyMapper;
	private AbsenceMapper&MockObject $absenceMapper;
	private PropertyMapper&MockObject $propertyMapper;

	private UserEventsListener $userEventsListener;

	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->syncService = $this->createMock(SyncService::class);
		$this->calDavBackend = $this->createMock(CalDavBackend::class);
		$this->cardDavBackend = $this->createMock(CardDavBackend::class);
		$this->defaults = $this->createMock(Defaults::class);
		$this->exampleContactService = $this->createMock(ExampleContactService::class);
		$this->exampleEventService = $this->createMock(ExampleEventService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->proxyMapper = $this->createMock(ProxyMapper::class);
		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$this->propertyMapper = $this->createMock(PropertyMapper::class);

		$this->userEventsListener = new UserEventsListener(
			$this->userManager,
			$this->syncService,
			$this->calDavBackend,
			$this->cardDavBackend,
			$this->defaults,
			$this->exampleContactService,
			$this->exampleEventService,
			$this->logger,
			$this->jobList,
			$this->proxyMapper,
			$this->absenceMapper,
			$this->propertyMapper,
		);
	}

	public function test(): void {
		$user = $this->createMock(IUser::class);
		$user->expects($this->once())->method('getUID')->willReturn('newUser');

		$this->defaults->expects($this->once())->method('getColorPrimary')->willReturn('#745bca');

		$this->calDavBackend->expects($this->once())->method('getCalendarsForUserCount')->willReturn(0);
		$this->calDavBackend->expects($this->once())->method('createCalendar')->with(
			'principals/users/newUser',
			'personal', [
				'{DAV:}displayname' => 'Personal',
				'{http://apple.com/ns/ical/}calendar-color' => '#745bca',
				'components' => 'VEVENT'
			])
			->willReturn(1000);
		$this->calDavBackend->expects(self::never())
			->method('getCalendarsForUser');
		$this->exampleEventService->expects(self::once())
			->method('createExampleEvent')
			->with(1000);

		$this->cardDavBackend->expects($this->once())->method('getAddressBooksForUserCount')->willReturn(0);
		$this->cardDavBackend->expects($this->once())->method('createAddressBook')->with(
			'principals/users/newUser',
			'contacts', ['{DAV:}displayname' => 'Contacts']);

		$this->userEventsListener->firstLogin($user);
	}

	public function testWithExisting(): void {
		$user = $this->createMock(IUser::class);
		$user->expects($this->once())->method('getUID')->willReturn('newUser');

		$this->calDavBackend->expects($this->once())->method('getCalendarsForUserCount')->willReturn(1);
		$this->calDavBackend->expects($this->never())->method('createCalendar');
		$this->calDavBackend->expects(self::never())
			->method('createCalendar');
		$this->exampleEventService->expects(self::never())
			->method('createExampleEvent');

		$this->cardDavBackend->expects($this->once())->method('getAddressBooksForUserCount')->willReturn(1);
		$this->cardDavBackend->expects($this->never())->method('createAddressBook');

		$this->userEventsListener->firstLogin($user);
	}

	public function testWithBirthdayCalendar(): void {
		$user = $this->createMock(IUser::class);
		$user->expects($this->once())->method('getUID')->willReturn('newUser');

		$this->defaults->expects($this->once())->method('getColorPrimary')->willReturn('#745bca');

		$this->calDavBackend->expects($this->once())->method('getCalendarsForUserCount')->willReturn(0);
		$this->calDavBackend->expects($this->once())->method('createCalendar')->with(
			'principals/users/newUser',
			'personal', [
				'{DAV:}displayname' => 'Personal',
				'{http://apple.com/ns/ical/}calendar-color' => '#745bca',
				'components' => 'VEVENT'
			]);

		$this->cardDavBackend->expects($this->once())->method('getAddressBooksForUserCount')->willReturn(0);
		$this->cardDavBackend->expects($this->once())->method('createAddressBook')->with(
			'principals/users/newUser',
			'contacts', ['{DAV:}displayname' => 'Contacts']);

		$this->userEventsListener->firstLogin($user);
	}

	public function testDeleteUser(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('newUser');

		$this->syncService->expects($this->once())
			->method('deleteUser');

		$this->calDavBackend->expects($this->once())->method('getUsersOwnCalendars')->willReturn([
			['id' => 'personal']
		]);
		$this->calDavBackend->expects($this->once())->method('getSubscriptionsForUser')->willReturn([
			['id' => 'some-subscription']
		]);
		$this->calDavBackend->expects($this->once())->method('deleteCalendar')->with('personal');
		$this->calDavBackend->expects($this->once())->method('deleteSubscription')->with('some-subscription');
		$this->calDavBackend->expects($this->once())->method('deleteAllSharesByUser');
		$this->cardDavBackend->expects($this->once())->method('deleteAllSharesByUser');
		$this->proxyMapper->expects($this->once())->method('deleteAllByPrincipal')->with('principals/users/newUser');
		$this->calDavBackend->expects($this->once())->method('deleteAllFederatedCalendarsByUser')->with('principals/users/newUser');
		$this->calDavBackend->expects($this->once())->method('deleteAllSchedulingObjectsByUser')->with('principals/users/newUser');
		$this->absenceMapper->expects($this->once())->method('deleteByUserId')->with('newUser');
		$this->propertyMapper->expects($this->once())->method('deleteByUserId')->with('newUser');

		$this->cardDavBackend->expects($this->once())->method('getUsersOwnAddressBooks')->willReturn([
			['id' => 'personal']
		]);
		$this->cardDavBackend->expects($this->once())->method('deleteAddressBook');

		$this->userEventsListener->preDeleteUser($user);
		$this->userEventsListener->handle(new UserDeletedEvent($user));
	}

	public function testUnassignUserIdKeepsUserData(): void {
		$this->proxyMapper->expects($this->never())->method('deleteAllByPrincipal');
		$this->calDavBackend->expects($this->never())->method('deleteCalendar');
		$this->calDavBackend->expects($this->never())->method('deleteAllFederatedCalendarsByUser');
		$this->calDavBackend->expects($this->never())->method('deleteAllSchedulingObjectsByUser');
		$this->absenceMapper->expects($this->never())->method('deleteByUserId');
		$this->propertyMapper->expects($this->never())->method('deleteByUserId');

		$this->userEventsListener->handle(new UserIdUnassignedEvent('newUser'));
	}

	public function testDeleteUserAutomationEvent(): void {
		$user = $this->createMock(IUser::class);
		$user->expects($this->once())->method('getUID')->willReturn('newUser');

		$this->syncService->expects($this->once())
			->method('deleteUser');

		$this->calDavBackend->expects($this->once())->method('getUsersOwnCalendars')->willReturn([
			['id' => []]
		]);
		$this->calDavBackend->expects($this->once())->method('getSubscriptionsForUser')->willReturn([
			['id' => []]
		]);
		$this->cardDavBackend->expects($this->once())->method('getUsersOwnAddressBooks')->willReturn([
			['id' => []]
		]);

		$this->jobList->expects(self::once())->method('remove')->with(UserStatusAutomation::class, ['userId' => 'newUser']);

		$this->userEventsListener->preDeleteUser($user);
		$this->userEventsListener->postDeleteUser('newUser');
	}

	public function testDeleteGroup(): void {
		$this->calDavBackend->expects($this->once())
			->method('deleteAllSharesByUser')
			->with('principals/groups/testGroup');
		$this->cardDavBackend->expects($this->once())
			->method('deleteAllSharesByUser')
			->with('principals/groups/testGroup');

		$this->userEventsListener->postDeleteGroup('testGroup');
	}

	public static function providesUserConfigChanges(): array {
		return [
			'language' => ['core', 'lang', true],
			'timezone' => ['core', 'timezone', true],
			'other core key' => ['core', 'locale', false],
			'other app' => ['files', 'lang', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesUserConfigChanges')]
	public function testUserConfigChangeUpdatesTheSystemAddressBook(string $appId, string $key, bool $updates): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('alice')->willReturn($user);

		$this->syncService->expects($updates ? $this->once() : $this->never())
			->method('updateUser')
			->with($user);

		$this->userEventsListener->handle(new UserConfigChangedEvent('alice', $appId, $key, 'new', 'old'));
	}
}
