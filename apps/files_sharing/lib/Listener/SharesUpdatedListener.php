<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Robin Appelman <robin@icewind.nl>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Listener;

use OCA\Files_Sharing\AppInfo\Application;
use OCA\Files_Sharing\Config\ConfigLexicon;
use OCA\Files_Sharing\Event\UserShareAccessUpdatedEvent;
use OCA\Files_Sharing\External\Manager as ExternalManager;
use OCA\Files_Sharing\ShareRecipientUpdater;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\Share\Events\BeforeShareDeletedEvent;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareMovedEvent;
use OCP\Share\Events\ShareTransferredEvent;
use OCP\Share\IManager;
use OCP\User\Events\UserDeletedEvent;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Listen to various events that can change what shares a user has access to
 *
 * @psalm-type GroupEvents = UserAddedEvent|UserRemovedEvent|GroupDeletedEvent|BeforeGroupDeletedEvent|UserDeletedEvent
 * @template-implements IEventListener<GroupEvents|ShareCreatedEvent|ShareTransferredEvent|BeforeShareDeletedEvent|UserShareAccessUpdatedEvent|ShareMovedEvent>
 */
class SharesUpdatedListener implements IEventListener {
	/**
	 * for how long do we update the share date immediately,
	 * before just marking the other users
	 */
	private float $cutOffMarkTime;

	/**
	 * Timestamp marking the first time this listener was triggered, used to
	 * determine if we should update the share date immediately or just mark the
	 * users for refresh.
	 */
	private ?float $firstRun = null;

	public function __construct(
		private readonly IManager $shareManager,
		private readonly ShareRecipientUpdater $shareUpdater,
		private readonly IUserConfig $userConfig,
		private readonly ClockInterface $clock,
		private readonly LoggerInterface $logger,
		IAppConfig $appConfig,
		private readonly UserHomeSetupListener $homeSetupListener,
		private readonly ExternalManager $externalManager,
	) {
		$this->cutOffMarkTime = $appConfig->getValueFloat(Application::APP_ID, ConfigLexicon::UPDATE_CUTOFF_TIME, 3.0);
	}

	#[\Override]
	public function handle(Event $event): void {
		// don't trigger the on-setup checks if this handler triggers an fs setup
		$oldState = $this->homeSetupListener->setDisabled(true);
		try {
			$this->handleEvent($event);
		} finally {
			$this->homeSetupListener->setDisabled($oldState);
		}
	}

	private function handleEvent(Event $event): void {
		if ($event instanceof UserShareAccessUpdatedEvent) {
			foreach ($event->getUsers() as $user) {
				$this->updateOrMarkUser($user);
			}
		}
		if ($event instanceof BeforeGroupDeletedEvent) {
			// ensure the group users are loaded before the group is deleted
			// `IGroup::getUsers` does internal caching, so we don't need to store this separately
			$event->getGroup()->getUsers();
		}
		if ($event instanceof GroupDeletedEvent) {
			// so we can iterate them after the group is deleted
			foreach ($event->getGroup()->getUsers() as $user) {
				$this->updateOrMarkUser($user);
			}
		}
		if ($event instanceof UserAddedEvent || $event instanceof UserRemovedEvent) {
			$this->updateOrMarkUser($event->getUser());
		}
		if ($event instanceof UserDeletedEvent) {
			$this->deleteUser($event);
		}

		if ($event instanceof ShareCreatedEvent || $event instanceof ShareTransferredEvent) {
			$share = $event->getShare();
			$shareTarget = $share->getTarget();
			foreach ($this->shareManager->getUsersForShare($share) as $user) {
				if ($share->getShareOwner() === $user->getUID() || $share->getSharedBy() === $user->getUID()) {
					continue;
				}

				if ($share->getSharedBy() !== $user->getUID()) {
					$this->markOrRun($user, function () use ($user, $share): void {
						$this->shareUpdater->updateForAddedShare($user, $share);
					});
					// Share target validation might have changed the target, restore it for the next user
					$share->setTarget($shareTarget);
				}
			}
		}
		if ($event instanceof ShareMovedEvent) {
			$share = $event->getShare();
			$user = $event->getUser();

			// don't trigger if the share is moved as part of the conflict resolution
			if (!$this->shareUpdater->isInUpdate($user)) {
				$this->markOrRun($user, function () use ($user, $share): void {
					$this->shareUpdater->updateForMovedShare($user, $share);
				});
			}
		}
		if ($event instanceof BeforeShareDeletedEvent) {
			$share = $event->getShare();
			foreach ($this->shareManager->getUsersForShare($share) as $user) {
				if ($share->getShareOwner() === $user->getUID() || $share->getSharedBy() === $user->getUID()) {
					continue;
				}

				$this->markOrRun($user, function () use ($user, $share): void {
					$this->shareUpdater->updateForDeletedShare($user, $share);
				});
			}
		}
	}

	private function markOrRun(IUser $user, callable $callback): void {
		$now = (float)$this->clock->now()->format('U.u');
		$this->firstRun ??= $now;
		$elapsed = $now - $this->firstRun;

		if ($this->cutOffMarkTime === -1.0 || $elapsed < $this->cutOffMarkTime) {
			try {
				$callback();
			} catch (UserNotFoundException $e) {
				// A share recipient may reference a user id that no backend can resolve anymore
				// (e.g. with LazyUser::getUID()) - like remnant / incorrectly removed user.
				// Skip this recipient instead of aborting the share operation.
				$this->logger->debug('Skipping share mount update for unresolvable user ' . $user->getUID(), ['exception' => $e]);
			}
		} else {
			$this->markUserForRefresh($user);
		}
	}

	private function updateOrMarkUser(IUser $user): void {
		$this->markOrRun($user, function () use ($user): void {
			$this->shareUpdater->updateForUser($user);
		});
	}

	private function markUserForRefresh(IUser $user): void {
		// log with exception to capture the trace
		$ex = new \Exception('Marking ' . $user->getUID() . ' as needing the share mounts refreshed');
		$this->logger->debug($ex->getMessage(), ['exception' => $ex]);
		$this->userConfig->setValueBool($user->getUID(), Application::APP_ID, ConfigLexicon::USER_NEEDS_SHARE_REFRESH, true);
	}

	public function setCutOffMarkTime(float|int $cutOffMarkTime): void {
		$this->cutOffMarkTime = (float)$cutOffMarkTime;
	}

	public function deleteUser(UserDeletedEvent $event): void {
		$this->externalManager->removeUserShares($event->getUser());
	}
}
