<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\Config;

use OC\Files\SetupManager;
use OCA\Circles\Events\AddingCircleMemberEvent;
use OCA\Circles\Events\CreatingCircleEvent;
use OCA\Circles\Events\DestroyingCircleEvent;
use OCA\Circles\Events\RemovingCircleMemberEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\Share\Events\ShareCreatedEvent;
use Override;

/**
 * Invalidates the cached mounts of users whose mounts are likely to have changed.
 *
 * This is intentionally pessimistic: clearing the cache too often is better than not enough.
 *
 * @template-implements IEventListener<Event>
 */
class MountCacheInvalidationListener implements IEventListener {
	public function __construct(
		private readonly SetupManager $setupManager,
	) {
	}

	public static function register(IEventDispatcher $eventDispatcher): void {
		$eventDispatcher->addServiceListener(UserAddedEvent::class, self::class);
		$eventDispatcher->addServiceListener(UserRemovedEvent::class, self::class);
		$eventDispatcher->addServiceListener(ShareCreatedEvent::class, self::class);
		$eventDispatcher->addServiceListener(InvalidateMountCacheEvent::class, self::class);

		// The circles app is optional, so its events are referenced by name
		$eventDispatcher->addServiceListener('OCA\Circles\Events\CreatingCircleEvent', self::class);
		$eventDispatcher->addServiceListener('OCA\Circles\Events\DestroyingCircleEvent', self::class);
		$eventDispatcher->addServiceListener('OCA\Circles\Events\AddingCircleMemberEvent', self::class);
		$eventDispatcher->addServiceListener('OCA\Circles\Events\RemovingCircleMemberEvent', self::class);
	}

	#[Override]
	public function handle(Event $event): void {
		if ($event instanceof UserAddedEvent || $event instanceof UserRemovedEvent) {
			$this->setupManager->invalidateMountCache($event->getUser()->getUID());
		} elseif ($event instanceof ShareCreatedEvent) {
			$sharedWith = $event->getShare()->getSharedWith();
			if ($sharedWith !== null) {
				$this->setupManager->invalidateMountCache($sharedWith);
			}
		} elseif ($event instanceof InvalidateMountCacheEvent) {
			$this->setupManager->invalidateMountCache($event->getUser()?->getUID());
		} elseif ($event instanceof CreatingCircleEvent
			|| $event instanceof DestroyingCircleEvent
			|| $event instanceof AddingCircleMemberEvent
			|| $event instanceof RemovingCircleMemberEvent) {
			$this->setupManager->invalidateMountCache();
		}
	}
}
