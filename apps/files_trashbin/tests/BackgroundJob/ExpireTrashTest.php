<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Trashbin\Tests\BackgroundJob;

use OCA\Files_Trashbin\AppInfo\Application;
use OCA\Files_Trashbin\BackgroundJob\ExpireTrash;
use OCA\Files_Trashbin\Expiration;
use OCA\Files_Trashbin\Trashbin;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ExpireTrashTest extends TestCase {
	private IAppConfig&MockObject $appConfig;
	private IUserManager&MockObject $userManager;
	private Expiration&MockObject $expiration;
	private IJobList&MockObject $jobList;
	private LoggerInterface&MockObject $logger;
	private ITimeFactory&MockObject $time;
	private ISetupManager&MockObject $setupManager;
	private ILockingProvider&MockObject $lockingProvider;
	private IRootFolder&MockObject $rootFolder;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->expiration = $this->createMock(Expiration::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->setupManager = $this->createMock(ISetupManager::class);
		$this->lockingProvider = $this->createMock(ILockingProvider::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);

		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('getTime')
			->willReturn(999999999);

		$this->jobList->expects($this->once())
			->method('setLastRun');
		$this->jobList->expects($this->once())
			->method('setExecutionTime');
	}

	public function testConstructAndRun(): void {
		$this->appConfig->method('getValueBool')
			->with(Application::APP_ID, ExpireTrash::TOGGLE_CONFIG_KEY_NAME, true)
			->willReturn(true);
		$this->appConfig->method('getValueInt')
			->with(Application::APP_ID, ExpireTrash::OFFSET_CONFIG_KEY_NAME, 0)
			->willReturn(0);

		$job = new ExpireTrash(
			$this->appConfig,
			$this->userManager,
			$this->expiration,
			$this->logger,
			$this->setupManager,
			$this->lockingProvider,
			$this->rootFolder,
			$this->createMock(Trashbin::class),
			$this->time,
		);
		$job->start($this->jobList);
	}

	public function testRunContinuesPastBatchShortenedByUnknownUsers(): void {
		$this->appConfig->method('getValueBool')
			->with(Application::APP_ID, ExpireTrash::TOGGLE_CONFIG_KEY_NAME, true)
			->willReturn(true);
		$this->expiration->method('getMaxAgeAsTimestamp')
			->willReturn(1);

		$storedOffset = 0;
		$this->appConfig->method('getValueInt')
			->willReturnCallback(function () use (&$storedOffset): int {
				return $storedOffset;
			});
		$this->appConfig->method('setValueInt')
			->willReturnCallback(function (string $app, string $key, int $value) use (&$storedOffset): bool {
				$storedOffset = $value;
				return true;
			});

		// 30 seen ids, one of them unknown to all backends in the first batch
		$batches = [
			0 => array_map(fn (int $i) => $this->createUser('user' . $i), range(1, 9)),
			10 => array_map(fn (int $i) => $this->createUser('user' . $i), range(11, 20)),
			20 => array_map(fn (int $i) => $this->createUser('user' . $i), range(21, 30)),
			30 => [],
		];
		$requestedOffsets = [];
		$this->userManager->method('getSeenUsers')
			->willReturnCallback(function (int $offset, ?int $limit) use ($batches, &$requestedOffsets): \Iterator {
				$requestedOffsets[] = $offset;
				return new \ArrayIterator($batches[$offset]);
			});
		$this->userManager->method('countSeenUsers')
			->willReturn(30);

		$processed = [];
		$this->setupManager->method('setupForUser')
			->willReturnCallback(function (IUser $user) use (&$processed): void {
				$processed[] = $user->getUID();
			});
		$this->rootFolder->method('getUserFolder')
			->willThrowException(new \RuntimeException('no trash bin in this test'));

		$job = new ExpireTrash(
			$this->appConfig,
			$this->userManager,
			$this->expiration,
			$this->logger,
			$this->setupManager,
			$this->lockingProvider,
			$this->rootFolder,
			$this->time,
		);
		$job->start($this->jobList);

		$this->assertSame([0, 10, 20, 30], $requestedOffsets);
		$this->assertCount(29, $processed);
		$this->assertContains('user30', $processed);
		$this->assertSame(0, $storedOffset);
	}

	private function createUser(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	public function testBackgroundJobDeactivated(): void {
		$this->appConfig->method('getValueBool')
			->with(Application::APP_ID, ExpireTrash::TOGGLE_CONFIG_KEY_NAME, true)
			->willReturn(false);
		$this->expiration->expects($this->never())
			->method('getMaxAgeAsTimestamp');

		$job = new ExpireTrash(
			$this->appConfig,
			$this->userManager,
			$this->expiration,
			$this->logger,
			$this->setupManager,
			$this->lockingProvider,
			$this->rootFolder,
			$this->createMock(Trashbin::class),
			$this->time,
		);
		$job->start($this->jobList);
	}
}
