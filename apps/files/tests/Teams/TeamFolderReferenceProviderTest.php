<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Teams;

use OCA\Files\Teams\TeamFolderReferenceProvider;
use OCA\Files\Teams\TeamFolderResourceProvider;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TeamFolderReferenceProviderTest extends TestCase {
	private TeamFolderResourceProvider&MockObject $folders;
	private TeamFolderReferenceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		$this->folders = $this->createMock(TeamFolderResourceProvider::class);
		$session = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session->method('getUser')->willReturn($user);
		$root = $this->createMock(IRootFolder::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getRelativePath')->willReturn('/Engineering');
		$root->method('getUserFolder')->willReturn($userFolder);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example/apps/files/team-folder-reference/');
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/apps/files?dir=Engineering');
		$this->provider = new TeamFolderReferenceProvider($this->folders, $session, $root, $urls);
	}

	public function testResolvesOnlyCanonicalReferences(): void {
		$url = 'https://cloud.example/apps/files/team-folder-reference/team';
		$node = $this->createMock(Folder::class);
		$node->method('getId')->willReturn(42);
		$node->method('getPath')->willReturn('/alice/files/Engineering');
		$node->method('getName')->willReturn('Engineering');
		$this->folders->method('getAccessibleFolder')->with('team', 'alice')->willReturn($node);
		$reference = $this->provider->resolveReference($url);

		$this->assertNotNull($reference);
		$this->assertTrue($reference->getAccessible());
		$this->assertSame('team-folder', $reference->getRichObjectType());
		$this->assertSame('/Engineering', $reference->getRichObject()['path']);
		$this->assertFalse($this->provider->matchReference($url . '?other=1'));
	}

	public function testCacheKeyChangesWhenAccessIsRevoked(): void {
		$url = 'https://cloud.example/apps/files/team-folder-reference/team';
		$node = $this->createMock(Folder::class);
		$node->method('getId')->willReturn(42);
		$node->method('getPath')->willReturn('/alice/files/Engineering');
		$this->folders->method('getAccessibleFolder')->willReturnOnConsecutiveCalls($node, null, null);

		$this->assertNotSame($this->provider->getCacheKey($url), $this->provider->getCacheKey($url));
		$this->assertFalse($this->provider->resolveReference($url)->getAccessible());
	}
}
