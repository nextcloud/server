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
use OCA\Circles\Exceptions\MembershipNotFoundException;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Membership;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\TeamMemberRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TeamManagerTest extends TestCase {

	public function testGetMembershipLevelWithoutTeamSupport(): void {
		$this->assertNull($this->createTeamManager()->getMembershipLevel('user', 'team'));
	}

	public static function membershipLevels(): array {
		return [
			[1, TeamMemberRole::Member],
			[4, TeamMemberRole::Moderator],
			[8, TeamMemberRole::Admin],
			[9, TeamMemberRole::Owner],
		];
	}

	#[DataProvider('membershipLevels')]
	public function testGetMembershipLevel(int $level, TeamMemberRole $expected): void {
		$circles = $this->createCirclesManager();
		$user = (new FederatedUser())->setSingleId('user-circle');
		$circles->expects($this->once())->method('getLocalFederatedUser')
			->with('user')->willReturn($user);
		$circles->expects($this->once())->method('getLink')
			->with('team', 'user-circle')->willReturn((new Membership())->setLevel($level));
		$manager = new TeamManager($this->createMock(Coordinator::class), $this->createMock(IURLGenerator::class), $circles, $this->createMock(IUserManager::class));

		$this->assertSame($expected, $manager->getMembershipLevel('user', 'team'));
	}

	public function testGetMembershipLevelRejectsUnknownLevel(): void {
		$circles = $this->createCirclesManager();
		$circles->method('getLocalFederatedUser')->willReturn((new FederatedUser())->setSingleId('user-circle'));
		$circles->method('getLink')->willReturn((new Membership())->setLevel(5));
		$manager = new TeamManager($this->createMock(Coordinator::class), $this->createMock(IURLGenerator::class), $circles, $this->createMock(IUserManager::class));

		$this->expectException(\ValueError::class);
		$manager->getMembershipLevel('user', 'team');
	}

	public function testRolePrivilegeOrdering(): void {
		$roles = [TeamMemberRole::Member, TeamMemberRole::Moderator, TeamMemberRole::Admin, TeamMemberRole::Owner];
		foreach ($roles as $index => $role) {
			foreach ($roles as $requiredIndex => $requiredRole) {
				$this->assertSame($index >= $requiredIndex, $role->isAtLeast($requiredRole));
			}
		}
	}

	public function testGetMembershipLevelWithoutMembership(): void {
		$circles = $this->createCirclesManager();
		$circles->method('getLocalFederatedUser')->willReturn((new FederatedUser())->setSingleId('user-circle'));
		$circles->method('getLink')->willThrowException(new MembershipNotFoundException());
		$manager = new TeamManager($this->createMock(Coordinator::class), $this->createMock(IURLGenerator::class), $circles, $this->createMock(IUserManager::class));

		$this->assertNull($manager->getMembershipLevel('user', 'team'));
	}

	public function testGetMembershipLevelPropagatesBackendErrors(): void {
		$circles = $this->createCirclesManager();
		$circles->method('getLocalFederatedUser')->willReturn((new FederatedUser())->setSingleId('user-circle'));
		$circles->method('getLink')->willThrowException(new \RuntimeException('Backend error'));
		$manager = new TeamManager($this->createMock(Coordinator::class), $this->createMock(IURLGenerator::class), $circles, $this->createMock(IUserManager::class));

		$this->expectException(\RuntimeException::class);
		$manager->getMembershipLevel('user', 'team');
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

	private function createCirclesManager(): CirclesManager&MockObject {
		if (!class_exists(CirclesManager::class)) {
			$this->markTestSkipped('Circles app is not installed');
		}

		return $this->createMock(CirclesManager::class);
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
