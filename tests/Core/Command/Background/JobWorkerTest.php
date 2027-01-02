<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\Background;

use OC\BackgroundJob\JobClassesRegistry;
use OC\BackgroundJob\JobRuns;
use OC\Config\ConfigManager;
use OC\Config\PresetManager;
use OC\Config\UserConfig;
use OC\Core\Command\Background\JobWorker;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\ISetupManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\Security\ICrypto;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Test\BackgroundJob\TestJob;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class JobWorkerTest extends TestCase {
	private const USER_ID = 'job-worker-user';

	#[\Override]
	protected function tearDown(): void {
		$this->createUserConfig()->deleteAllUserConfig(self::USER_ID);
		parent::tearDown();
	}

	private function createUserConfig(): UserConfig {
		return new UserConfig(
			Server::get(IDBConnection::class),
			Server::get(IConfig::class),
			Server::get(ConfigManager::class),
			Server::get(PresetManager::class),
			Server::get(LoggerInterface::class),
			Server::get(ICrypto::class),
			Server::get(IEventDispatcher::class),
		);
	}

	/**
	 * Called by the test job on every run.
	 */
	public function markRun(): void {
	}

	public function testJobReadsUserConfigChangedSinceThePreviousJob(): void {
		$workerConfig = $this->createUserConfig();
		$values = [];
		$readValue = static function () use ($workerConfig, &$values): void {
			$values[] = $workerConfig->getValueString(self::USER_ID, 'settings', 'email');
		};

		$jobs = [new TestJob(null, $this, $readValue), new TestJob(null, $this, $readValue)];
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('getNext')->willReturnCallback(function () use (&$jobs, &$values): ?TestJob {
			if (count($values) === 1) {
				$this->createUserConfig()->setValueString(self::USER_ID, 'settings', 'email', 'user@example.com');
			}
			return array_shift($jobs);
		});

		$worker = new JobWorker(
			$jobList,
			Server::get(LoggerInterface::class),
			$this->createMock(ITempManager::class),
			$this->createMock(ISetupManager::class),
			Server::get(JobRuns::class),
			Server::get(JobClassesRegistry::class),
			$workerConfig,
		);

		$this->assertSame(0, (new CommandTester($worker))->execute(['--interval' => 0]));
		$this->assertSame(['', 'user@example.com'], $values);
	}
}
