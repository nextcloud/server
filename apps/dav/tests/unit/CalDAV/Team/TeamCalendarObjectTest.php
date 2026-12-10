<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Team\TeamCalendarObject;
use Test\TestCase;

class TeamCalendarObjectTest extends TestCase {
	public function testDeleteIsPermanent(): void {
		$backend = $this->createMock(CalDavBackend::class);
		$backend->expects($this->once())
			->method('deleteCalendarObject')
			->with(42, 'event.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);

		$object = new TeamCalendarObject($backend, [
			'id' => 42,
			'principaluri' => 'principals/users/alice',
			'{http://owncloud.org/ns}owner-principal' => 'principals/circles/team1',
		], ['uri' => 'event.ics', 'classification' => CalDavBackend::CLASSIFICATION_PUBLIC]);

		$object->delete();
	}
}
