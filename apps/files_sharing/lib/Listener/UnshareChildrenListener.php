<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Listener;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\Mount\ISharedMountPoint;

/**
 * Unmount the received shares that were mounted inside a deleted folder.
 *
 * @template-implements IEventListener<NodeDeletedEvent>
 */
class UnshareChildrenListener implements IEventListener {
	public function __construct(
		private readonly IMountManager $mountManager,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof NodeDeletedEvent) {
			return;
		}

		foreach ($this->mountManager->findIn($event->getNode()->getPath()) as $mount) {
			if ($mount instanceof ISharedMountPoint && $mount instanceof IMovableMount) {
				$mount->removeMount();
			}
		}
	}
}
