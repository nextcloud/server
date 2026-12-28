<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Teams;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\Teams\TeamManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\ITeamResourceProvider;
use Test\TestCase;

class TeamManagerTest extends TestCase {
	public function testGetTeamFolderProviderReturnsNullWithoutTeamSupport(): void {
		$teamManager = $this->createTeamManager();

		$this->assertNull($teamManager->getTeamFolderProvider());
	}

	public function testGetTeamFolderProviderReturnsNullWithoutFolderProvider(): void {
		$teamManager = $this->createTeamManager(true);
		$this->setProviders($teamManager, [
			'other' => $this->createMock(ITeamResourceProvider::class),
		]);

		$this->assertNull($teamManager->getTeamFolderProvider());
	}

	public function testGetTeamFolderProviderReturnsRegisteredFolderProvider(): void {
		$teamManager = $this->createTeamManager(true);
		$folderProvider = $this->createMock(ITeamFolderProvider::class);
		$this->setProviders($teamManager, [
			'other' => $this->createMock(ITeamResourceProvider::class),
			'folder' => $folderProvider,
		]);

		$this->assertSame($folderProvider, $teamManager->getTeamFolderProvider());
	}

	public function testGetOwningTeamIdReturnsNullWithoutTeamSupport(): void {
		$teamManager = $this->createTeamManager();

		$this->assertNull($teamManager->getOwningTeamId('deck_board', '42'));
	}

	public function testGetOwningTeamIdReturnsFirstMatchOfOwnedResourceProviders(): void {
		$teamManager = $this->createTeamManager(true);

		$sharedOnlyProvider = $this->createMock(ITeamResourceProvider::class);

		$unrelatedProvider = $this->createMock(ITeamOwnedResourceProvider::class);
		$unrelatedProvider->expects($this->once())
			->method('getOwningTeamId')
			->with('deck_board', '42')
			->willReturn(null);

		$owningProvider = $this->createMock(ITeamOwnedResourceProvider::class);
		$owningProvider->expects($this->once())
			->method('getOwningTeamId')
			->with('deck_board', '42')
			->willReturn('team1');

		$laterProvider = $this->createMock(ITeamOwnedResourceProvider::class);
		$laterProvider->expects($this->never())
			->method('getOwningTeamId');

		$this->setProviders($teamManager, [
			'files' => $sharedOnlyProvider,
			'text' => $unrelatedProvider,
			'deck' => $owningProvider,
			'whiteboard' => $laterProvider,
		]);

		$this->assertSame('team1', $teamManager->getOwningTeamId('deck_board', '42'));
	}

	public function testGetOwningTeamIdReturnsNullWhenNoProviderOwnsObject(): void {
		$teamManager = $this->createTeamManager(true);
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$provider->method('getOwningTeamId')->willReturn(null);
		$this->setProviders($teamManager, [
			'other' => $this->createMock(ITeamResourceProvider::class),
			'deck' => $provider,
		]);

		$this->assertNull($teamManager->getOwningTeamId('files', '7'));
	}

	private function createTeamManager(bool $hasTeamSupport = false): TeamManager {
		return new class($this->createMock(Coordinator::class), $this->createMock(IURLGenerator::class), null, $this->createMock(IUserManager::class), $hasTeamSupport) extends TeamManager {
			public function __construct(
				Coordinator $bootContext,
				IURLGenerator $urlGenerator,
				null $circlesManager,
				IUserManager $userManager,
				private bool $hasTeamSupport,
			) {
				parent::__construct($bootContext, $urlGenerator, $circlesManager, $userManager);
			}

			#[\Override]
			public function hasTeamSupport(): bool {
				return $this->hasTeamSupport;
			}
		};
	}

	/**
	 * @param array<string, ITeamResourceProvider> $providers
	 */
	private function setProviders(TeamManager $teamManager, array $providers): void {
		(new \ReflectionProperty(TeamManager::class, 'providers'))->setValue($teamManager, $providers);
	}
}
