<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use OCA\DAV\CalDAV\Team\TeamCalendarService;
use OCA\DAV\CalDAV\Team\TeamDeletedListener;
use OCP\EventDispatcher\Event;
use OCP\Teams\Events\TeamDeletedEvent;
use Test\TestCase;

class TeamDeletedListenerTest extends TestCase {
	public function testDeletesCalendarsOfDeletedTeam(): void {
		$service = $this->createMock(TeamCalendarService::class);
		$service->expects($this->once())->method('deleteAll')->with('team1');

		(new TeamDeletedListener($service))->handle(new TeamDeletedEvent('team1'));
	}

	public function testIgnoresOtherEvents(): void {
		$service = $this->createMock(TeamCalendarService::class);
		$service->expects($this->never())->method('deleteAll');

		(new TeamDeletedListener($service))->handle(new Event());
	}
}
