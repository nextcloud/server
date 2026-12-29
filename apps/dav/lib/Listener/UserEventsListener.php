<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Listener;

use OCA\DAV\BackgroundJob\UserStatusAutomation;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Proxy\ProxyMapper;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\SyncService;
use OCA\DAV\Db\AbsenceMapper;
use OCA\DAV\Db\PropertyMapper;
use OCA\DAV\Service\ExampleContactService;
use OCA\DAV\Service\ExampleEventService;
use OCP\Accounts\UserUpdatedEvent;
use OCP\BackgroundJob\IJobList;
use OCP\Defaults;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IUser;
use OCP\IUserManager;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\BeforeUserIdUnassignedEvent;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserConfigChangedEvent;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use OCP\User\Events\UserIdAssignedEvent;
use OCP\User\Events\UserIdUnassignedEvent;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<UserFirstTimeLoggedInEvent|UserIdAssignedEvent|BeforeUserIdUnassignedEvent|UserIdUnassignedEvent|BeforeUserDeletedEvent|UserDeletedEvent|UserCreatedEvent|UserChangedEvent|UserUpdatedEvent|UserConfigChangedEvent|BeforeGroupDeletedEvent|GroupDeletedEvent> */
class UserEventsListener implements IEventListener {

	/** @var IUser[] */
	private array $usersToDelete = [];

	private array $calendarsToDelete = [];
	private array $subscriptionsToDelete = [];
	private array $addressBooksToDelete = [];

	public function __construct(
		private IUserManager $userManager,
		private SyncService $syncService,
		private CalDavBackend $calDav,
		private CardDavBackend $cardDav,
		private Defaults $themingDefaults,
		private ExampleContactService $exampleContactService,
		private ExampleEventService $exampleEventService,
		private LoggerInterface $logger,
		private IJobList $jobList,
		private ProxyMapper $proxyMapper,
		private AbsenceMapper $absenceMapper,
		private PropertyMapper $propertyMapper,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof UserCreatedEvent) {
			$this->postCreateUser($event->getUser());
		} elseif ($event instanceof UserIdAssignedEvent) {
			$user = $this->userManager->get($event->getUserId());
			if ($user !== null) {
				$this->postCreateUser($user);
			}
		} elseif ($event instanceof BeforeUserDeletedEvent) {
			$this->preDeleteUser($event->getUser());
		} elseif ($event instanceof BeforeUserIdUnassignedEvent) {
			$this->preUnassignedUserId($event->getUserId());
		} elseif ($event instanceof UserDeletedEvent) {
			$this->postDeleteUser($event->getUid());
			$this->deleteUserData($event->getUid());
		} elseif ($event instanceof UserIdUnassignedEvent) {
			$this->postDeleteUser($event->getUserId());
		} elseif ($event instanceof UserChangedEvent) {
			$this->changeUser($event->getUser(), $event->getFeature());
		} elseif ($event instanceof UserFirstTimeLoggedInEvent) {
			$this->firstLogin($event->getUser());
		} elseif ($event instanceof UserUpdatedEvent) {
			$this->updateUser($event->getUser());
		} elseif ($event instanceof UserConfigChangedEvent) {
			$this->changeUserConfig($event->getUserId(), $event->getAppId(), $event->getKey());
		} elseif ($event instanceof GroupDeletedEvent) {
			$this->postDeleteGroup($event->getGroup()->getGID());
		}
	}

	public function postCreateUser(IUser $user): void {
		$this->syncService->updateUser($user);
	}

	public function updateUser(IUser $user): void {
		$this->syncService->updateUser($user);
	}

	/**
	 * The system address book card carries the language (LANG) and the timezone (TZ)
	 */
	public function changeUserConfig(string $userId, string $appId, string $key): void {
		if ($appId !== 'core' || !in_array($key, ['lang', 'timezone'], true)) {
			return;
		}

		$user = $this->userManager->get($userId);
		if ($user !== null) {
			$this->syncService->updateUser($user);
		}
	}

	public function preDeleteUser(IUser $user): void {
		$uid = $user->getUID();
		$userPrincipalUri = 'principals/users/' . $uid;
		$this->usersToDelete[$uid] = $user;
		$this->calendarsToDelete[$uid] = $this->calDav->getUsersOwnCalendars($userPrincipalUri);
		$this->subscriptionsToDelete[$uid] = $this->calDav->getSubscriptionsForUser($userPrincipalUri);
		$this->addressBooksToDelete[$uid] = $this->cardDav->getUsersOwnAddressBooks($userPrincipalUri);
	}

	public function preUnassignedUserId(string $uid): void {
		$user = $this->userManager->get($uid);
		if ($user !== null) {
			$this->usersToDelete[$uid] = $user;
		}
	}

	public function postDeleteUser(string $uid): void {
		if (isset($this->usersToDelete[$uid])) {
			$this->syncService->deleteUser($this->usersToDelete[$uid]);
		}

		foreach ($this->calendarsToDelete[$uid] ?? [] as $calendar) {
			$this->calDav->deleteCalendar(
				$calendar['id'],
				true // Make sure the data doesn't go into the trashbin, a new user with the same UID would later see it otherwise
			);
		}

		foreach ($this->subscriptionsToDelete[$uid] ?? [] as $subscription) {
			$this->calDav->deleteSubscription(
				$subscription['id'],
			);
		}
		$this->calDav->deleteAllSharesByUser('principals/users/' . $uid);
		$this->cardDav->deleteAllSharesByUser('principals/users/' . $uid);

		foreach ($this->addressBooksToDelete[$uid] ?? [] as $addressBook) {
			$this->cardDav->deleteAddressBook($addressBook['id']);
		}

		$this->jobList->remove(UserStatusAutomation::class, ['userId' => $uid]);

		unset($this->calendarsToDelete[$uid]);
		unset($this->subscriptionsToDelete[$uid]);
		unset($this->addressBooksToDelete[$uid]);
	}

	/**
	 * Delete the remaining data of a user that is not part of their own calendars and address books.
	 *
	 * Not done when only the UID is unassigned: the user still exists and keeps their calendars then.
	 */
	private function deleteUserData(string $uid): void {
		$this->proxyMapper->deleteAllByPrincipal('principals/users/' . $uid);
		$this->calDav->deleteAllFederatedCalendarsByUser('principals/users/' . $uid);
		$this->calDav->deleteAllSchedulingObjectsByUser('principals/users/' . $uid);
		$this->absenceMapper->deleteByUserId($uid);
		$this->propertyMapper->deleteByUserId($uid);
	}

	public function postDeleteGroup(string $gid): void {
		$encodedGid = urlencode($gid);
		$this->calDav->deleteAllSharesByUser('principals/groups/' . $encodedGid);
		$this->cardDav->deleteAllSharesByUser('principals/groups/' . $encodedGid);
	}

	public function changeUser(IUser $user, string $feature): void {
		// This case is already covered by the account manager firing up a signal
		// later on
		if ($feature !== 'eMailAddress' && $feature !== 'displayName') {
			$this->syncService->updateUser($user);
		}
	}

	public function firstLogin(IUser $user): void {
		$principal = 'principals/users/' . $user->getUID();

		$calendarId = null;
		if ($this->calDav->getCalendarsForUserCount($principal) === 0) {
			try {
				$calendarId = $this->calDav->createCalendar($principal, CalDavBackend::PERSONAL_CALENDAR_URI, [
					'{DAV:}displayname' => CalDavBackend::PERSONAL_CALENDAR_NAME,
					'{http://apple.com/ns/ical/}calendar-color' => $this->themingDefaults->getColorPrimary(),
					'components' => 'VEVENT'
				]);
			} catch (\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
		}
		if ($calendarId !== null) {
			try {
				$this->exampleEventService->createExampleEvent($calendarId);
			} catch (\Exception $e) {
				$this->logger->error('Failed to create example event: ' . $e->getMessage(), [
					'exception' => $e,
					'userId' => $user->getUID(),
					'calendarId' => $calendarId,
				]);
			}
		}

		$addressBookId = null;
		if ($this->cardDav->getAddressBooksForUserCount($principal) === 0) {
			try {
				$addressBookId = $this->cardDav->createAddressBook($principal, CardDavBackend::PERSONAL_ADDRESSBOOK_URI, [
					'{DAV:}displayname' => CardDavBackend::PERSONAL_ADDRESSBOOK_NAME,
				]);
			} catch (\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
		}
		if ($addressBookId) {
			$this->exampleContactService->createDefaultContact($addressBookId);
		}
	}
}
