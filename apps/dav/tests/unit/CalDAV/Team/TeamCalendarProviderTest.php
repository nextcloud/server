<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use InvalidArgumentException;
use OCA\DAV\CalDAV\Team\TeamCalendarProvider;
use OCA\DAV\CalDAV\Team\TeamCalendarService;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TeamCalendarProviderTest extends TestCase {
	private TeamCalendarService&MockObject $service;
	private TeamCalendarProvider $provider;

	protected function setUp(): void {
		parent::setUp();

		$this->service = $this->createMock(TeamCalendarService::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->with('calendar.view.index')->willReturn('https://nc/apps/calendar/');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->provider = new TeamCalendarProvider($this->service, $urlGenerator, $l10n);
	}

	public function testGetOwnedByTeamReturnsOnlyRequestedCalendars(): void {
		$this->service->method('getCalendars')->with('team1')->willReturn([
			['id' => 7, 'uri' => 'uuid-1', 'displayname' => 'Planning'],
			['id' => 8, 'uri' => 'uuid-2', 'displayname' => 'Holidays'],
		]);

		$resources = $this->provider->getOwnedByTeam('team1', ['uuid-1', 'uuid-gone']);

		$this->assertCount(1, $resources);
		$this->assertSame('uuid-1', $resources[0]->getId());
		$this->assertSame('Planning', $resources[0]->getLabel());
		$this->assertSame('https://nc/apps/calendar/', $resources[0]->getUrl());
		$this->assertSame($this->provider, $resources[0]->getProvider());
		$this->assertTrue($resources[0]->canRename());
		$this->assertTrue($resources[0]->canDelete());
	}

	public function testResourcesLinkToWebrootWithoutCalendarApp(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('');
		$urlGenerator->method('getAbsoluteURL')->with('/')->willReturn('https://nc/');
		$provider = new TeamCalendarProvider($this->service, $urlGenerator, $this->createMock(IL10N::class));
		$this->service->method('getCalendars')->willReturn([['id' => 7, 'uri' => 'uuid-1', 'displayname' => 'Planning']]);

		$this->assertSame('https://nc/', $provider->getOwnedByTeam('team1', ['uuid-1'])[0]->getUrl());
	}

	public static function dataCreateActions(): array {
		return [
			'team admin' => [true, [['id' => 'calendar', 'label' => 'Add calendar']]],
			'other member' => [false, []],
		];
	}

	#[DataProvider('dataCreateActions')]
	public function testGetCreateActionsDependsOnTeamRole(bool $canManage, array $expected): void {
		$this->service->method('canManage')->with('team1', 'alice')->willReturn($canManage);

		$this->assertSame($expected, $this->provider->getCreateActions('team1', 'alice', null));
	}

	public function testCreateResourceNamesCalendarAfterTeam(): void {
		$this->service->expects($this->once())->method('create')->with('team1', 'Team One', 'alice')->willReturn('uuid-1');

		$resource = $this->provider->createResourceForAction('calendar', 'team1', 'Team One', 'alice', null);

		$this->assertSame('uuid-1', $resource->getId());
		$this->assertSame('Team One', $resource->getLabel());
	}

	public function testCreateResourceRejectsUnknownAction(): void {
		$this->service->expects($this->never())->method('create');

		$this->expectException(InvalidArgumentException::class);
		$this->provider->createResourceForAction('board', 'team1', 'Team One', 'alice', null);
	}

	public function testRenameReturnsRenamedResource(): void {
		$this->service->expects($this->once())->method('rename')->with('team1', 'uuid-1', ' New ', 'alice')->willReturn('New');

		$resource = $this->provider->renameResource('team1', 'uuid-1', 'alice', ' New ');

		$this->assertSame('uuid-1', $resource->getId());
		$this->assertSame('New', $resource->getLabel());
	}

	public function testDeleteDelegatesToService(): void {
		$this->service->expects($this->once())->method('delete')->with('team1', 'uuid-1', 'alice');

		$this->provider->deleteResource('team1', 'uuid-1', 'alice');
	}

	public function testGetOwningTeamIdOfCalendarActivity(): void {
		$this->service->method('getTeamIdForCalendarId')->with(7)->willReturn('team1');

		$this->assertSame('team1', $this->provider->getOwningTeamId('calendar', '7'));
	}

	public function testGetOwningTeamIdIgnoresOtherObjectTypes(): void {
		$this->service->expects($this->never())->method('getTeamIdForCalendarId');

		$this->assertNull($this->provider->getOwningTeamId('deck_board', '7'));
	}

	public function testGetTeamsForResource(): void {
		$this->service->method('getTeamId')->willReturnMap([
			['uuid-1', 'team1'],
			['unknown', null],
		]);

		$this->assertSame(['team1'], $this->provider->getTeamsForResource('uuid-1'));
		$this->assertSame([], $this->provider->getTeamsForResource('unknown'));
		$this->assertTrue($this->provider->isSharedWithTeam('team1', 'uuid-1'));
		$this->assertFalse($this->provider->isSharedWithTeam('team2', 'uuid-1'));
	}
}
