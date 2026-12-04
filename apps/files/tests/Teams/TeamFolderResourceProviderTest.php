<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Teams;

use OCA\Circles\FileSharingTeamResourceProvider;
use OCA\Files\Teams\TeamFolderResourceProvider;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Teams\ITeamFolderNodeProvider;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamManager;
use OCP\Teams\Team;
use OCP\Teams\TeamFolder;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

interface FolderNodeProvider extends ITeamFolderProvider, ITeamFolderNodeProvider {
}

class TeamFolderResourceProviderTest extends TestCase {
	private ITeamManager&MockObject $teams;
	private IUserSession&MockObject $session;
	private IRootFolder&MockObject $root;
	private IURLGenerator&MockObject $urls;
	private TeamFolderResourceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		$this->teams = $this->createMock(ITeamManager::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->root = $this->createMock(IRootFolder::class);
		$this->urls = $this->createMock(IURLGenerator::class);
		$this->provider = new TeamFolderResourceProvider(
			$this->createMock(IL10N::class),
			$this->urls,
			$this->teams,
			$this->session,
			$this->root,
		);
	}

	public function testSharedFilesDelegateToCircles(): void {
		if (!class_exists(FileSharingTeamResourceProvider::class)) {
			$this->markTestSkipped('Circles is not installed');
		}
		$shares = $this->createMock(FileSharingTeamResourceProvider::class);
		$shares->expects(self::once())->method('isSharedWithTeam')->with('team', '42')->willReturn(true);
		$provider = new TeamFolderResourceProvider($this->createMock(IL10N::class), $this->urls, $this->teams, $this->session, $this->root, $shares);
		$this->assertTrue($provider->isSharedWithTeam('team', '42'));
	}

	public function testMissingSharingProviderIsNotSilentlyIgnored(): void {
		$this->expectException(\RuntimeException::class);
		$this->provider->getSharedWith('team');
	}

	public function testReturnsVerifiedFolderResource(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->session->method('getUser')->willReturn($user);
		$this->teams->method('getTeamsForUser')->with('alice')->willReturn([new Team('team', 'Team', null)]);
		$folderProvider = $this->createMock(FolderNodeProvider::class);
		$this->teams->method('getTeamFolderProvider')->willReturn($folderProvider);
		$node = $this->createMock(Folder::class);
		$node->method('getPath')->willReturn('/alice/files/Engineering');
		$folderProvider->method('getTeamFolderNode')->with('team', 'alice')->willReturn($node);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getRelativePath')->willReturn('/Engineering');
		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$this->urls->method('linkToRouteAbsolute')->with('files.view.index', ['dir' => '/Engineering'])->willReturn('https://cloud.example/files');
		$this->urls->method('getAbsoluteURL')->willReturn('https://cloud.example/team-reference');

		$resources = $this->provider->getOwnedByTeam('team', 'alice', false, new TeamFolder(42, 'Engineering'));
		$this->assertCount(1, $resources);
		$this->assertSame('team-folder', $resources[0]->getId());
		$this->assertSame('https://cloud.example/team-reference', $resources[0]->getReferenceUrl());
	}

	public function testDoesNotResolveFolderForNonMembersOrOtherUsers(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->session->method('getUser')->willReturn($user);
		$this->teams->method('getTeamsForUser')->willReturn([]);
		$this->teams->expects(self::never())->method('getTeamFolderProvider');

		$this->assertNull($this->provider->getAccessibleFolder('team', 'alice'));
		$this->assertNull($this->provider->getAccessibleFolder('team', 'bob'));
	}

	public function testDoesNotCreateTeamFolders(): void {
		$this->assertFalse($this->provider->canCreateResource('team', 'alice', true, null));
		$this->expectException(NotPermittedException::class);
		$this->provider->createResource('team', 'Team', 'alice', true, null);
	}
}
