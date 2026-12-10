<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Team;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Teams\Events\TeamDeletedEvent;

/**
 * @template-implements IEventListener<TeamDeletedEvent>
 */
class TeamDeletedListener implements IEventListener {
	public function __construct(
		private readonly TeamCalendarService $service,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof TeamDeletedEvent) {
			return;
		}
		$this->service->deleteAll($event->getTeamId());
	}
}
