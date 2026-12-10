<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use OCA\DAV\CalDAV\Team\TeamCalendarHelper;
use Test\TestCase;

class TeamCalendarHelperTest extends TestCase {
	public function testIsTeamCalendar(): void {
		$this->assertTrue(TeamCalendarHelper::isTeamCalendar(['{http://owncloud.org/ns}owner-principal' => 'principals/circles/team1']));
		$this->assertFalse(TeamCalendarHelper::isTeamCalendar(['{http://owncloud.org/ns}owner-principal' => 'principals/users/bob']));
		$this->assertFalse(TeamCalendarHelper::isTeamCalendar(['principaluri' => 'principals/circles/team1']));
	}

	public function testIsTeamCalendarUri(): void {
		$this->assertTrue(TeamCalendarHelper::isTeamCalendarUri('team--5f0c'));
		$this->assertFalse(TeamCalendarHelper::isTeamCalendarUri('personal'));
		$this->assertFalse(TeamCalendarHelper::isTeamCalendarUri('cal_shared_by_team--x'));
	}

	public function testTeamIdFromPrincipal(): void {
		$this->assertSame('team1', TeamCalendarHelper::teamIdFromPrincipal('principals/circles/team1'));
	}
}
