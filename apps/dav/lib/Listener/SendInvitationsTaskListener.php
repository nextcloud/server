<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Listener;

use OCA\DAV\TaskProcessing\SendInvitationsTaskType;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\IManager;

/**
 * Deletes finished tasks, as they contain the invitations and would be kept for months
 *
 * @template-implements IEventListener<TaskSuccessfulEvent>
 */
class SendInvitationsTaskListener implements IEventListener {
	public function __construct(
		private readonly IManager $taskProcessingManager,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof TaskSuccessfulEvent && $event->getTask()->getTaskTypeId() === SendInvitationsTaskType::ID) {
			$this->taskProcessingManager->deleteTask($event->getTask());
		}
	}
}
