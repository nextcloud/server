<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Team\TeamCalendar;
use OCA\DAV\CalDAV\Team\TeamCalendarObject;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Test\TestCase;

class TeamCalendarTest extends TestCase {
	private CalDavBackend&MockObject $backend;
	private TeamCalendar $calendar;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CalDavBackend::class);
		$this->calendar = new TeamCalendar($this->backend, [
			'id' => 42,
			'uri' => 'team--5f0c',
			'principaluri' => 'principals/users/alice',
			'{http://owncloud.org/ns}owner-principal' => 'principals/circles/team1',
			'{http://owncloud.org/ns}read-only' => false,
			'{DAV:}displayname' => 'Team events',
		]);
	}

	public function testGetTeamId(): void {
		$this->assertSame('team1', $this->calendar->getTeamId());
	}

	public function testAclGrantsReadAndWriteToMemberOnly(): void {
		$acl = $this->calendar->getACL();

		$grants = [];
		foreach ($acl as $rule) {
			$grants[$rule['principal']][] = $rule['privilege'];
		}

		$this->assertSame([
			'principals/users/alice' => ['{DAV:}read', '{DAV:}write'],
			'principals/users/alice/calendar-proxy-read' => ['{DAV:}read'],
			'principals/users/alice/calendar-proxy-write' => ['{DAV:}read', '{DAV:}write'],
		], $grants);
		$this->assertSame($acl, $this->calendar->getChildACL());
	}

	public function testDeleteIsForbidden(): void {
		$this->backend->expects($this->never())->method('deleteCalendar');
		$this->backend->expects($this->never())->method('unshare');

		$this->expectException(Forbidden::class);
		$this->calendar->delete();
	}

	public function testPrivateObjectsAreVisibleToMembers(): void {
		$object = ['uri' => 'event.ics', 'classification' => CalDavBackend::CLASSIFICATION_PRIVATE, 'calendardata' => ''];
		$this->backend->method('getCalendarObject')->willReturn($object);
		$this->backend->method('getCalendarObjects')->willReturn([$object]);
		$this->backend->method('getMultipleCalendarObjects')->willReturn([$object]);
		$this->backend->method('calendarQuery')->willReturn(['event.ics']);

		$this->assertInstanceOf(TeamCalendarObject::class, $this->calendar->getChild('event.ics'));
		$this->assertTrue($this->calendar->childExists('event.ics'));
		$this->assertContainsOnlyInstancesOf(TeamCalendarObject::class, $this->calendar->getChildren());
		$this->assertCount(1, $this->calendar->getChildren());
		$this->assertCount(1, $this->calendar->getMultipleChildren(['event.ics']));
		$this->assertSame(['event.ics'], $this->calendar->calendarQuery([]));
	}

	public function testTrashedObjectIsNotFound(): void {
		$this->backend->method('getCalendarObject')->willReturn(['uri' => 'event.ics', '{http://nextcloud.com/ns}deleted-at' => 1700000000]);

		$this->expectException(NotFound::class);
		$this->calendar->getChild('event.ics');
	}

	public function testOwnerIsTheTeam(): void {
		$this->assertSame('principals/circles/team1', $this->calendar->getOwner());
	}

	public function testPropPatchDoesNotUpdateCalendarRow(): void {
		$this->backend->expects($this->never())->method('updateCalendar');

		$this->calendar->propPatch(new \Sabre\DAV\PropPatch(['{DAV:}displayname' => 'Mine']));
	}
}
