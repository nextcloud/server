<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use OCA\DAV\CalDAV\Team\TeamCalendarHelper;
use OCA\DAV\Tests\unit\CalDAV\AbstractCalDavBackend;
use PHPUnit\Framework\Attributes\Group;

#[Group(name: 'DB')]
class TeamCalendarBackendTest extends AbstractCalDavBackend {
	private const TEAM = 'caldav-unit-test-team';
	private const OTHER_TEAM = 'caldav-unit-test-team2';

	protected function setUp(): void {
		parent::setUp();
		$this->deleteTeamCalendars();
	}

	protected function tearDown(): void {
		$this->deleteTeamCalendars();
		parent::tearDown();
	}

	public function testMembersSeeTeamCalendars(): void {
		$this->principal->method('getCircleMembership')
			->willReturnCallback(fn (string $principal): array => $principal === self::UNIT_TEST_USER
				? ['principals/circles/' . self::TEAM]
				: []);
		$calendarId = $this->backend->createCalendar('principals/circles/' . self::TEAM, 'uuid-team', [
			'{DAV:}displayname' => 'Planning',
			'components' => 'VEVENT,VTODO',
		]);
		$this->backend->createCalendar('principals/circles/' . self::OTHER_TEAM, 'uuid-other', [
			'{DAV:}displayname' => 'Other',
		]);

		$calendars = $this->backend->getTeamCalendarsForUser(self::UNIT_TEST_USER);

		$this->assertCount(1, $calendars);
		$this->assertSame($calendarId, (int)$calendars[0]['id']);
		$this->assertSame('team--uuid-team', $calendars[0]['uri']);
		$this->assertSame(self::UNIT_TEST_USER, $calendars[0]['principaluri']);
		$this->assertSame('principals/circles/' . self::TEAM, $calendars[0]['{http://owncloud.org/ns}owner-principal']);
		$this->assertFalse($calendars[0]['{http://owncloud.org/ns}read-only']);
		$this->assertSame(self::TEAM, $calendars[0][TeamCalendarHelper::PROPERTY_TEAM_ID]);
		$this->assertSame('Planning', $calendars[0]['{DAV:}displayname']);

		$this->assertSame([], $this->backend->getTeamCalendarsForUser(self::UNIT_TEST_USER1));
		$this->assertSame([], array_values(array_filter(
			$this->backend->getCalendarsForUser(self::UNIT_TEST_USER),
			static fn (array $calendar): bool => TeamCalendarHelper::isTeamCalendar($calendar),
		)));
	}

	public function testGetTeamCalendarForMember(): void {
		$this->principal->method('getCircleMembership')
			->willReturnCallback(fn (string $principal): array => $principal === self::UNIT_TEST_USER
				? ['principals/circles/' . self::TEAM]
				: []);
		$calendarId = $this->backend->createCalendar('principals/circles/' . self::TEAM, 'uuid-team', []);

		$calendar = $this->backend->getTeamCalendarForMember(self::UNIT_TEST_USER, 'team--uuid-team');
		$this->assertNotNull($calendar);
		$this->assertSame($calendarId, (int)$calendar['id']);
		$this->assertSame('team--uuid-team', $calendar['uri']);

		$this->assertNull($this->backend->getTeamCalendarForMember(self::UNIT_TEST_USER1, 'team--uuid-team'));
		$this->assertNull($this->backend->getTeamCalendarForMember(self::UNIT_TEST_USER, 'team--unknown'));
		$this->assertNull($this->backend->getTeamCalendarForMember(self::UNIT_TEST_USER, 'uuid-team'));
	}

	public function testGetCalendarsOwnedByTeamAndTeamLookup(): void {
		$first = $this->backend->createCalendar('principals/circles/' . self::TEAM, 'uuid-a', ['{DAV:}displayname' => 'A']);
		$second = $this->backend->createCalendar('principals/circles/' . self::TEAM, 'uuid-b', ['{DAV:}displayname' => 'B']);
		$this->backend->createCalendar(self::UNIT_TEST_USER, 'uuid-user', []);

		$this->assertSame([
			['id' => $first, 'uri' => 'uuid-a', 'displayname' => 'A'],
			['id' => $second, 'uri' => 'uuid-b', 'displayname' => 'B'],
		], $this->backend->getCalendarsOwnedByTeam(self::TEAM));

		$this->assertSame(self::TEAM, $this->backend->getTeamIdForCalendarUri('uuid-a'));
		$this->assertNull($this->backend->getTeamIdForCalendarUri('uuid-user'));
		$this->assertNull($this->backend->getTeamIdForCalendarUri('unknown'));
	}

	public function testMembersFindAllEventsOfTeamCalendars(): void {
		$this->principal->method('getCircleMembership')
			->willReturnCallback(fn (string $principal): array => $principal === self::UNIT_TEST_USER
				? ['principals/circles/' . self::TEAM]
				: []);
		$calendarId = $this->backend->createCalendar('principals/circles/' . self::TEAM, 'uuid-team', []);
		$this->backend->createCalendarObject($calendarId, 'private.ics', <<<'ICS'
			BEGIN:VCALENDAR
			VERSION:2.0
			PRODID:-//Test//EN
			BEGIN:VEVENT
			UID:team-private-event
			DTSTAMP:20261201T100000Z
			DTSTART:20261210T100000Z
			DTEND:20261210T110000Z
			SUMMARY:Secret planning
			CLASS:PRIVATE
			END:VEVENT
			END:VCALENDAR
			ICS);

		$results = $this->backend->searchPrincipalUri(self::UNIT_TEST_USER, 'Secret', ['VEVENT'], ['SUMMARY'], []);
		$this->assertCount(1, $results);
		$this->assertSame('private.ics', $results[0]['uri']);
		$this->assertSame($calendarId, $results[0]['calendarid']);
		$this->assertSame([], $this->backend->searchPrincipalUri(self::UNIT_TEST_USER1, 'Secret', ['VEVENT'], ['SUMMARY'], []));

		$filters = ['comps' => ['VEVENT'], 'props' => ['SUMMARY'], 'search-term' => 'Secret'];
		$this->assertSame(['team--uuid-team/private.ics'], $this->backend->calendarSearch(self::UNIT_TEST_USER, $filters));
		$this->assertSame([], $this->backend->calendarSearch(self::UNIT_TEST_USER1, $filters));
	}

	private function deleteTeamCalendars(): void {
		foreach ([self::TEAM, self::OTHER_TEAM] as $team) {
			foreach ($this->backend->getCalendarsOwnedByTeam($team) as $calendar) {
				$this->backend->deleteCalendar($calendar['id'], true);
			}
		}
	}
}
