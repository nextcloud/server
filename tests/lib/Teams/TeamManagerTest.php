<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Teams;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\Teams\TeamManager;
use OCA\Circles\CirclesManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamResourceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class TeamManagerTest extends TestCase {
	public function testIsResourceInTeamNavigationWithoutTeamSupport(): void {
		$this->assertFalse($this->createTeamManager()->isResourceInTeamNavigation('team-a', 'deck', '7'));
	}

	public static function resourceInTeamNavigationProvider(): array {
		return [
			'pinned to this team' => ['team-a', true],
			'not pinned to this team' => ['team-b', false],
		];
	}

	#[DataProvider('resourceInTeamNavigationProvider')]
	public function testIsResourceInTeamNavigation(string $teamId, bool $expected): void {
		if (!class_exists(CirclesManager::class)) {
			$this->markTestSkipped('Circles app is not installed');
		}

		$circles = $this->createMock(CirclesManager::class);
		$circles->expects($this->once())->method('isResourceInTeamNavigation')
			->with($teamId, 'deck', '7')->willReturn($expected);
		$manager = new TeamManager($this->createMock(Coordinator::class), $this->createMock(IURLGenerator::class), $circles, $this->createMock(IUserManager::class));

		$this->assertSame($expected, $manager->isResourceInTeamNavigation($teamId, 'deck', '7'));
	}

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
