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
use OCA\Circles\Exceptions\MemberLevelException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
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
	public function testIsMemberOfTeamUsesMemberOnlyProbe(): void {
		$circlesManager = $this->createCirclesManager();
		$federatedUser = $this->createMock(FederatedUser::class);
		$probe = new CircleProbe();
		$probe->mustBeMember();
		$circlesManager->expects($this->once())->method('getLocalFederatedUser')
			->with('user')->willReturn($federatedUser);
		$circlesManager->expects($this->once())->method('startSession')->with($federatedUser);
		$circlesManager->expects($this->once())->method('getCircle')
			->with('team', $this->equalTo($probe))->willReturn($this->createCircle());

		$this->assertTrue($this->createTeamManagerWithCircles($circlesManager)->isMemberOfTeam('team', 'user'));
	}

	public function testIsMemberOfTeamForMissingTeamOrNonMember(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->expects($this->once())->method('getCircle')->willThrowException(new CircleNotFoundException());

		$this->assertFalse($this->createTeamManagerWithCircles($circlesManager)->isMemberOfTeam('team', 'user'));
	}

	public static function managePermissions(): array {
		return [
			'app data allowed' => [null, true],
			'app data denied' => [null, false],
			'resource allowed' => ['42', true],
			'resource denied' => ['42', false],
		];
	}

	#[DataProvider('managePermissions')]
	public function testCanManageTeamResourceAsksCirclesForTheUser(?string $resourceId, bool $allowed): void {
		$circlesManager = $this->createCirclesManager();
		$federatedUser = $this->createMock(FederatedUser::class);
		$calls = [];
		$circlesManager->method('getLocalFederatedUser')->with('user')->willReturn($federatedUser);
		$circlesManager->expects($this->once())->method('startSession')->with($federatedUser)
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'startSession';
			});
		$circlesManager->expects($this->once())->method('canManageTeamResource')->with('team', 'dashboard', $resourceId)
			->willReturnCallback(function () use (&$calls, $allowed): bool {
				$calls[] = 'canManageTeamResource';
				return $allowed;
			});

		$this->assertSame($allowed, $this->createTeamManagerWithCircles($circlesManager)->canManageTeamResource('team', 'user', 'dashboard', $resourceId));
		$this->assertSame(['startSession', 'canManageTeamResource'], $calls);
	}

	public function testCanManageTeamResourceIsFalseOnBackendFailure(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willThrowException(new \Exception('unknown user'));
		$circlesManager->expects($this->never())->method('canManageTeamResource');

		$this->assertFalse($this->createTeamManagerWithCircles($circlesManager)->canManageTeamResource('team', 'user', 'dashboard'));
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

	public function testTeamWithoutTeamSupport(): void {
		$teamManager = $this->createTeamManager();

		$this->assertFalse($teamManager->isMemberOfTeam('team', 'user'));
		$this->assertFalse($teamManager->canManageTeamResource('team', 'user', 'app'));
		$this->assertNull($teamManager->getTeamAppConfig('team', 'user', 'app', 'key'));
		$this->expectException(\RuntimeException::class);
		$teamManager->setTeamAppConfig('team', 'user', 'app', 'key', 'value');
	}

	public function testGetTeamAppConfigIsScopedByApp(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willReturn($this->createCircle([
			'key' => 'raw',
			'app:dashboard:layout' => '["a"]',
		]));
		$teamManager = $this->createTeamManagerWithCircles($circlesManager);

		$this->assertSame('["a"]', $teamManager->getTeamAppConfig('team', 'user', 'dashboard', 'layout'));
		$this->assertNull($teamManager->getTeamAppConfig('team', 'user', 'other', 'layout'));
	}

	public function testGetTeamAppConfigForNonMember(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('getCircle')->willThrowException(new CircleNotFoundException());

		$this->assertNull($this->createTeamManagerWithCircles($circlesManager)->getTeamAppConfig('team', 'user', 'dashboard', 'layout'));
	}

	public function testSetTeamAppConfigStoresScopedValueAsTheUser(): void {
		$circlesManager = $this->createCirclesManager();
		$federatedUser = $this->createMock(FederatedUser::class);
		$calls = [];
		$circlesManager->method('getLocalFederatedUser')->with('user')->willReturn($federatedUser);
		$circlesManager->expects($this->exactly(2))->method('startSession')->with($federatedUser)
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = ['startSession'];
			});
		$circlesManager->expects($this->exactly(2))->method('updateSetting')
			->willReturnCallback(function (string $teamId, string $setting, ?string $value) use (&$calls): void {
				$calls[] = [$teamId, $setting, $value];
			});
		$teamManager = $this->createTeamManagerWithCircles($circlesManager);

		$teamManager->setTeamAppConfig('team', 'user', 'dashboard', 'layout', '["a"]');
		$teamManager->setTeamAppConfig('team', 'user', 'dashboard', 'layout', null);

		$this->assertSame([
			['startSession'], ['team', 'app:dashboard:layout', '["a"]'],
			['startSession'], ['team', 'app:dashboard:layout', null],
		], $calls);
	}

	public function testSetTeamAppConfigWrapsPermissionDenial(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('updateSetting')->willThrowException(new MemberLevelException('Insufficient rights'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Insufficient rights');
		$this->createTeamManagerWithCircles($circlesManager)->setTeamAppConfig('team', 'user', 'dashboard', 'layout', 'value');
	}

	public function testSetTeamAppConfigWrapsBackendFailures(): void {
		$circlesManager = $this->createCirclesManager();
		$circlesManager->method('getLocalFederatedUser')->willReturn($this->createMock(FederatedUser::class));
		$circlesManager->method('updateSetting')->willThrowException(new \Exception('boom'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('boom');
		$this->createTeamManagerWithCircles($circlesManager)->setTeamAppConfig('team', 'user', 'dashboard', 'layout', 'value');
	}

	public static function invalidConfigNames(): array {
		return [
			'empty app' => ['', 'key'],
			'empty key' => ['app', ''],
			'colon in app' => ['app:other', 'key'],
		];
	}

	#[DataProvider('invalidConfigNames')]
	public function testTeamAppConfigRejectsInvalidNames(string $appId, string $key): void {
		$teamManager = $this->createTeamManager();

		try {
			$teamManager->getTeamAppConfig('team', 'user', $appId, $key);
			$this->fail('getTeamAppConfig accepted an invalid name');
		} catch (\InvalidArgumentException) {
		}
		$this->expectException(\InvalidArgumentException::class);
		$teamManager->setTeamAppConfig('team', 'user', $appId, $key, 'value');
	}

	public static function invalidResources(): array {
		return [
			'empty app' => ['', null],
			'colon in app' => ['app:other', null],
			'empty resource' => ['app', ''],
		];
	}

	#[DataProvider('invalidResources')]
	public function testCanManageTeamResourceRejectsInvalidIds(string $appId, ?string $resourceId): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->createTeamManager()->canManageTeamResource('team', 'user', $appId, $resourceId);
	}

	private function createCircle(array $settings = []): Circle&MockObject {
		$circle = $this->createMock(Circle::class);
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
