<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Team;

use OCA\DAV\CalDAV\Team\TeamCalendarProvider;
use OCA\DAV\CalDAV\Team\TeamCalendarService;
use OCP\IL10N;
use OCP\IURLGenerator;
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

	public function testGetOwnedByTeamListsTeamCalendars(): void {
		$this->service->method('isMember')->with('team1', 'alice')->willReturn(true);
		$this->service->method('getCalendars')->with('team1')->willReturn([
			['id' => 7, 'uri' => 'uuid-1', 'displayname' => 'Planning'],
		]);

		$resources = $this->provider->getOwnedByTeam('team1', 'alice', false, null);

		$this->assertCount(1, $resources);
		$this->assertSame('uuid-1', $resources[0]->getId());
		$this->assertSame('Planning', $resources[0]->getLabel());
		$this->assertSame('https://nc/apps/calendar/', $resources[0]->getUrl());
		$this->assertSame($this->provider, $resources[0]->getProvider());
	}

	public function testGetOwnedByTeamLinksToWebrootWithoutCalendarApp(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('');
		$urlGenerator->method('getAbsoluteURL')->with('/')->willReturn('https://nc/');
		$provider = new TeamCalendarProvider($this->service, $urlGenerator, $this->createMock(IL10N::class));
		$this->service->method('isMember')->willReturn(true);
		$this->service->method('getCalendars')->willReturn([['id' => 7, 'uri' => 'uuid-1', 'displayname' => 'Planning']]);

		$this->assertSame('https://nc/', $provider->getOwnedByTeam('team1', 'alice', false, null)[0]->getUrl());
	}

	public function testGetOwnedByTeamIsEmptyForNonMembers(): void {
		$this->service->method('isMember')->willReturn(false);
		$this->service->expects($this->never())->method('getCalendars');

		$this->assertSame([], $this->provider->getOwnedByTeam('team1', 'mallory', true, null));
	}

	public function testCanCreateUsesTeamRoleNotPassedAdminFlag(): void {
		$this->service->method('canManage')->with('team1', 'alice')->willReturn(false);

		$this->assertFalse($this->provider->canCreateResource('team1', 'alice', true, null));
	}

	public function testCreateResourceUsesGivenName(): void {
		$this->service->expects($this->once())->method('create')->with('team1', 'Planning', 'alice')->willReturn('uuid-1');

		$this->assertSame('uuid-1', $this->provider->createResource('team1', 'Team One', 'alice', true, null, 'Planning'));
	}

	public function testCanRenameAndDeleteRequireCalendarOfThisTeam(): void {
		$this->service->method('getTeamId')->willReturnMap([
			['uuid-1', 'team1'],
			['uuid-2', 'team2'],
		]);
		$this->service->method('canManage')->willReturn(true);

		$this->assertTrue($this->provider->canRenameResource('team1', 'uuid-1', 'alice', true));
		$this->assertTrue($this->provider->canDeleteResource('team1', 'uuid-1', 'alice', true));
		$this->assertFalse($this->provider->canRenameResource('team1', 'uuid-2', 'alice', true));
		$this->assertFalse($this->provider->canDeleteResource('team1', 'uuid-2', 'alice', true));
	}

	public function testCanRenameAndDeleteRequireTeamAdmin(): void {
		$this->service->method('getTeamId')->willReturn('team1');
		$this->service->method('canManage')->willReturn(false);

		$this->assertFalse($this->provider->canRenameResource('team1', 'uuid-1', 'alice', true));
		$this->assertFalse($this->provider->canDeleteResource('team1', 'uuid-1', 'alice', true));
	}

	public function testRenameAndDeleteDelegateToService(): void {
		$this->service->expects($this->once())->method('rename')->with('team1', 'uuid-1', 'New', 'alice');
		$this->service->expects($this->once())->method('delete')->with('team1', 'uuid-1', 'alice');

		$this->provider->renameResource('team1', 'uuid-1', 'New', 'alice', true);
		$this->provider->deleteResource('team1', 'uuid-1', 'alice', true);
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
