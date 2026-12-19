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
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\Probes\CircleProbe;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\TeamResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TeamManagerTest extends TestCase {
	public function testIsMemberOfTeamWithoutTeamSupport(): void {
		$this->assertFalse($this->createTeamManager()->isMemberOfTeam('team', 'user'));
	}

	public function testIsMemberOfTeamUsesMemberOnlyProbe(): void {
		$circlesManager = $this->createCirclesManager();
		$federatedUser = $this->createMock(FederatedUser::class);
		$probe = new CircleProbe();
		$probe->mustBeMember();
		$circlesManager->expects($this->once())->method('getLocalFederatedUser')
			->with('user')->willReturn($federatedUser);
		$circlesManager->expects($this->once())->method('startSession')->with($federatedUser);
		$circlesManager->expects($this->once())->method('getCircle')
			->with('team', $this->equalTo($probe))->willReturn($this->createMock(Circle::class));

		$this->assertTrue($this->createTeamManagerWithCircles($circlesManager)->isMemberOfTeam('team', 'user'));
	}

	public function testIsMemberOfTeamReturnsFalseForMissingTeamOrNonMember(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->expects($this->once())->method('getCircle')->willThrowException(new CircleNotFoundException());

		$this->assertFalse($this->createTeamManagerWithCircles($circlesManager)->isMemberOfTeam('team', 'user'));
	}

	public function testGetSharedWithWithoutTeamSupport(): void {
		$this->assertSame([], $this->createTeamManager()->getSharedWith('team', 'user'));
	}

	public function testGetSharedWithRejectsNonMembers(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willThrowException(new CircleNotFoundException());
		$provider = $this->createMock(ITeamResourceProvider::class);
		$provider->expects($this->never())->method('getSharedWith');
		$teamManager = $this->createTeamManagerWithCircles($circlesManager);
		$this->setProviders($teamManager, ['provider' => $provider]);

		$this->assertSame([], $teamManager->getSharedWith('team', 'user'));
	}

	public function testGetSharedWithReturnsResourcesForMembers(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willReturn($this->createMock(Circle::class));
		$resource = $this->createMock(TeamResource::class);
		$provider = $this->createMock(ITeamResourceProvider::class);
		$provider->expects($this->once())->method('getSharedWith')->with('team')->willReturn([$resource]);
		$teamManager = $this->createTeamManagerWithCircles($circlesManager);
		$this->setProviders($teamManager, ['provider' => $provider]);

		$this->assertSame([$resource], $teamManager->getSharedWith('team', 'user'));
	}

	public function testTeamDashboardWithoutTeamSupport(): void {
		$teamManager = $this->createTeamManager();

		$this->assertFalse($teamManager->isAdminOfTeam('team', 'user'));
		$this->assertNull($teamManager->getDashboardWidgetIds('team', 'user'));
		$this->expectException(\RuntimeException::class);
		$teamManager->setDashboardWidgetIds('team', 'user', ['a']);
	}

	public static function adminLevels(): array {
		return [
			'member' => [static fn (): int => Member::LEVEL_MEMBER, false],
			'moderator' => [static fn (): int => Member::LEVEL_MODERATOR, false],
			'admin' => [static fn (): int => Member::LEVEL_ADMIN, true],
			'owner' => [static fn (): int => Member::LEVEL_OWNER, true],
		];
	}

	#[DataProvider('adminLevels')]
	public function testIsAdminOfTeamUsesInitiatorLevel(\Closure $level, bool $expected): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willReturn($this->createCircle($level()));

		$this->assertSame($expected, $this->createTeamManagerWithCircles($circlesManager)->isAdminOfTeam('team', 'user'));
	}

	public function testIsAdminOfTeamReturnsFalseForNonMember(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willThrowException(new CircleNotFoundException());

		$this->assertFalse($this->createTeamManagerWithCircles($circlesManager)->isAdminOfTeam('team', 'user'));
	}

	public static function dashboardSettings(): array {
		return [
			'unset' => [[], null],
			'null' => [['dashboardWidgetIds' => 'null'], null],
			'broken' => [['dashboardWidgetIds' => 'broken'], null],
			'object' => [['dashboardWidgetIds' => '{"a":"b"}'], null],
			'empty selection' => [['dashboardWidgetIds' => '[]'], []],
			'selection' => [['dashboardWidgetIds' => '["a","b"]'], ['a', 'b']],
		];
	}

	#[DataProvider('dashboardSettings')]
	public function testGetDashboardWidgetIds(array $settings, ?array $expected): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willReturn($this->createCircle(Member::LEVEL_MEMBER, $settings));

		$this->assertSame($expected, $this->createTeamManagerWithCircles($circlesManager)->getDashboardWidgetIds('team', 'user'));
	}

	public function testGetDashboardWidgetIdsForNonMember(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willThrowException(new CircleNotFoundException());

		$this->assertNull($this->createTeamManagerWithCircles($circlesManager)->getDashboardWidgetIds('team', 'user'));
	}

	public function testSetDashboardWidgetIdsStoresJsonAndUnsetsOnNull(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willReturn($this->createCircle(Member::LEVEL_ADMIN));
		$stored = [];
		$circlesManager->expects($this->exactly(2))->method('updateSetting')
			->willReturnCallback(function (string $teamId, string $setting, ?string $value) use (&$stored): void {
				$stored[] = [$teamId, $setting, $value];
			});
		$teamManager = $this->createTeamManagerWithCircles($circlesManager);

		$teamManager->setDashboardWidgetIds('team', 'user', ['a', 'b']);
		$teamManager->setDashboardWidgetIds('team', 'user', null);

		$this->assertSame([['team', 'dashboardWidgetIds', '["a","b"]'], ['team', 'dashboardWidgetIds', null]], $stored);
	}

	public function testSetDashboardWidgetIdsRequiresAdmin(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willReturn($this->createCircle(Member::LEVEL_MODERATOR));
		$circlesManager->expects($this->never())->method('updateSetting');

		$this->expectException(\RuntimeException::class);
		$this->createTeamManagerWithCircles($circlesManager)->setDashboardWidgetIds('team', 'user', ['a']);
	}

	public function testSetDashboardWidgetIdsWrapsBackendFailures(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willReturn($this->createCircle(Member::LEVEL_ADMIN));
		$circlesManager->method('updateSetting')->willThrowException(new \Exception('boom'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('boom');
		$this->createTeamManagerWithCircles($circlesManager)->setDashboardWidgetIds('team', 'user', ['a']);
	}

	private function createCircle(int $initiatorLevel, array $settings = []): Circle&MockObject {
		$initiator = $this->createMock(Member::class);
		$initiator->method('getLevel')->willReturn($initiatorLevel);
		$circle = $this->createMock(Circle::class);
		$circle->method('getInitiator')->willReturn($initiator);
		$circle->method('getSettings')->willReturn($settings);

		return $circle;
	}

	private function createCirclesManager(): CirclesManager&MockObject {
		if (!class_exists(CirclesManager::class)) {
			$this->markTestSkipped('Circles is not installed');
		}

		return $this->createMock(CirclesManager::class);
	}

	private function createTeamManagerWithCircles(CirclesManager $circlesManager): TeamManager {
		return new TeamManager($this->createMock(Coordinator::class), $this->createMock(IURLGenerator::class), $circlesManager, $this->createMock(IUserManager::class));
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
