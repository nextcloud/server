<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Listener;

use OCA\Files\Service\FileOperationQueue;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Override;

/** @template-implements IEventListener<UserDeletedEvent> */
class CleanupFileOperationsListener implements IEventListener {
	public function __construct(
		private readonly FileOperationQueue $queue,
	) {
	}

	#[Override]
	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->queue->deleteForUser($event->getUid());
		}
	}
}
