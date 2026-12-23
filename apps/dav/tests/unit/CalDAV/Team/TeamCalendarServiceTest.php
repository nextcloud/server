<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use InvalidArgumentException;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Team\TeamCalendarService;
use OCP\Common\Exception\NotPermittedException;
use OCP\Teams\ITeamManager;
use OCP\Teams\TeamMemberRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\PropPatch;
use Test\TestCase;

class TeamCalendarServiceTest extends TestCase {
	private CalDavBackend&MockObject $backend;
	private ITeamManager&MockObject $teamManager;
	private TeamCalendarService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CalDavBackend::class);
		$this->teamManager = $this->createMock(ITeamManager::class);
		$this->service = new TeamCalendarService($this->backend, $this->teamManager);
	}

	public static function dataCanManage(): array {
		return [
			'not a member' => [null, false],
			'member' => [TeamMemberRole::Member, false],
			'moderator' => [TeamMemberRole::Moderator, false],
			'admin' => [TeamMemberRole::Admin, true],
			'owner' => [TeamMemberRole::Owner, true],
		];
	}

	#[DataProvider('dataCanManage')]
	public function testCanManage(?TeamMemberRole $role, bool $expected): void {
		$this->teamManager->method('getMemberRole')->with('team1', 'alice')->willReturn($role);

		$this->assertSame($expected, $this->service->canManage('team1', 'alice'));
	}

	public function testCreateStoresCalendarUnderTeamPrincipal(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Admin);
		$this->backend->expects($this->once())
			->method('createCalendar')
			->with(
				'principals/circles/team1',
				$this->matchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/'),
				['{DAV:}displayname' => 'Planning', 'components' => 'VEVENT,VTODO'],
			);

		$uri = $this->service->create('team1', '  Planning ', 'alice');

		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $uri);
	}

	public function testCreateRequiresAdmin(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Moderator);
		$this->backend->expects($this->never())->method('createCalendar');

		$this->expectException(NotPermittedException::class);
		$this->service->create('team1', 'Planning', 'alice');
	}

	public function testCreateRejectsEmptyName(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Admin);
		$this->backend->expects($this->never())->method('createCalendar');

		$this->expectException(InvalidArgumentException::class);
		$this->service->create('team1', '   ', 'alice');
	}

	public function testCreateRejectsTooLongName(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Admin);
		$this->backend->expects($this->never())->method('createCalendar');

		$this->expectException(InvalidArgumentException::class);
		$this->service->create('team1', str_repeat('a', 256), 'alice');
	}

	public function testRenameUpdatesDisplayName(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Owner);
		$this->backend->method('getCalendarByUri')->with('principals/circles/team1', 'uuid-1')->willReturn(['id' => 7]);
		$this->backend->expects($this->once())
			->method('updateCalendar')
			->with(7, $this->callback(function (PropPatch $propPatch): bool {
				return $propPatch->getMutations() === ['{DAV:}displayname' => 'Renamed'];
			}));

		$this->assertSame('Renamed', $this->service->rename('team1', 'uuid-1', '  Renamed ', 'alice'));
	}

	public static function dataTeamIdForCalendarId(): array {
		return [
			'team calendar' => [['principaluri' => 'principals/circles/team1'], 'team1'],
			'user calendar' => [['principaluri' => 'principals/users/alice'], null],
			'missing calendar' => [null, null],
		];
	}

	#[DataProvider('dataTeamIdForCalendarId')]
	public function testGetTeamIdForCalendarId(?array $calendar, ?string $expected): void {
		$this->backend->method('getCalendarById')->with(7)->willReturn($calendar);

		$this->assertSame($expected, $this->service->getTeamIdForCalendarId(7));
	}

	public function testRenameRejectsCalendarOfOtherTeam(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Admin);
		$this->backend->method('getCalendarByUri')->willReturn(null);
		$this->backend->expects($this->never())->method('updateCalendar');

		$this->expectException(InvalidArgumentException::class);
		$this->service->rename('team1', 'uuid-of-team2', 'Renamed', 'alice');
	}

	public function testRenameRequiresAdmin(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Member);
		$this->backend->expects($this->never())->method('updateCalendar');

		$this->expectException(NotPermittedException::class);
		$this->service->rename('team1', 'uuid-1', 'Renamed', 'alice');
	}

	public function testDeleteIsPermanent(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Admin);
		$this->backend->method('getCalendarByUri')->with('principals/circles/team1', 'uuid-1')->willReturn(['id' => 7]);
		$this->backend->expects($this->once())->method('deleteCalendar')->with(7, true);

		$this->service->delete('team1', 'uuid-1', 'alice');
	}

	public function testDeleteRequiresAdmin(): void {
		$this->teamManager->method('getMemberRole')->willReturn(null);
		$this->backend->expects($this->never())->method('deleteCalendar');

		$this->expectException(NotPermittedException::class);
		$this->service->delete('team1', 'uuid-1', 'alice');
	}

	public function testDeleteRejectsCalendarOfOtherTeam(): void {
		$this->teamManager->method('getMemberRole')->willReturn(TeamMemberRole::Admin);
		$this->backend->method('getCalendarByUri')->willReturn(null);
		$this->backend->expects($this->never())->method('deleteCalendar');

		$this->expectException(InvalidArgumentException::class);
		$this->service->delete('team1', 'uuid-of-team2', 'alice');
	}

	public function testDeleteAllRemovesEveryTeamCalendarPermanently(): void {
		$this->backend->method('getCalendarsOwnedByTeam')->with('team1')->willReturn([
			['id' => 7, 'uri' => 'a', 'displayname' => 'A'],
			['id' => 8, 'uri' => 'b', 'displayname' => 'B'],
		]);
		$deleted = [];
		$this->backend->expects($this->exactly(2))
			->method('deleteCalendar')
			->willReturnCallback(function (int $id, bool $force) use (&$deleted): void {
				$deleted[] = [$id, $force];
			});

		$this->service->deleteAll('team1');

		$this->assertSame([[7, true], [8, true]], $deleted);
	}
}
