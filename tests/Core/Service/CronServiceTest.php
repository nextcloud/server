<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Core\Service;

use OC\Authentication\LoginCredentials\Store;
use OC\BackgroundJob\JobClassesRegistry;
use OC\BackgroundJob\JobRuns;
use OC\Core\Service\CronService;
use OC\DB\Connection;
use OC\Security\CSRF\TokenStorage\SessionStorage;
use OC\Session\CryptoWrapper;
use OC\User\Session;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\Files\ISetupManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ISession;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class CronServiceTest extends TestCase {
	private CronService $service;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->service = new CronService(
			$this->createMock(LoggerInterface::class),
			$this->createMock(IConfig::class),
			$this->createMock(IAppManager::class),
			$this->createMock(ISession::class),
			$this->createMock(Session::class),
			$this->createMock(Connection::class),
			$this->createMock(CryptoWrapper::class),
			$this->createMock(Store::class),
			$this->createMock(SessionStorage::class),
			$this->createMock(ITempManager::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IJobList::class),
			$this->createMock(JobRuns::class),
			$this->createMock(JobClassesRegistry::class),
			$this->createMock(ISetupManager::class),
			true,
		);
	}

	public static function maintenanceWindowProvider(): array {
		return [
			'start 1, hour before window' => [1, 0, true],
			'start 1, window opens' => [1, 1, false],
			'start 1, last hour of window' => [1, 4, false],
			'start 1, end hour excluded' => [1, 5, true],
			'start 1, hour after window' => [1, 23, true],
			'start 21, hour before window' => [21, 20, true],
			'start 21, window opens' => [21, 21, false],
			'start 21, midnight inside window' => [21, 0, false],
			'start 21, hour after window' => [21, 2, true],
			'start 21, end hour excluded' => [21, 1, true],
			'start 0, window opens at midnight' => [0, 0, false],
			'start 0, last hour of window' => [0, 3, false],
			'start 0, end hour excluded' => [0, 4, true],
			'start 20, window opens' => [20, 20, false],
			'start 20, last hour of window' => [20, 23, false],
			'start 20, midnight after window' => [20, 0, true],
			'start 23, window opens' => [23, 23, false],
			'start 23, last hour of window' => [23, 2, false],
			'start 23, end hour excluded' => [23, 3, true],
		];
	}

	#[DataProvider('maintenanceWindowProvider')]
	public function testIsOnlyTimeSensitive(int $startHour, int $currentHour, bool $expected): void {
		$this->assertSame($expected, self::invokePrivate($this->service, 'isOnlyTimeSensitive', [$startHour, $currentHour]));
	}
}
