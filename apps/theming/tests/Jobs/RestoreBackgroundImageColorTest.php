<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Jobs;

use OCA\Theming\AppInfo\Application;
use OCA\Theming\Jobs\RestoreBackgroundImageColor;
use OCA\Theming\Service\BackgroundService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class RestoreBackgroundImageColorTest extends TestCase {
	private const CUSTOM_IMAGE = 'theming-restore-custom-image';
	private const SHIPPED_IMAGE = 'theming-restore-shipped-image';
	private const IMAGE_AND_COLOR = 'theming-restore-image-and-color';
	private const DEFAULT_IMAGE = 'theming-restore-default-image';
	private const NO_IMAGE = 'theming-restore-no-image';
	private const COLOR_OF_OTHER_APP = 'theming-restore-color-of-other-app';
	private const IMAGE_OF_OTHER_APP = 'theming-restore-image-of-other-app';
	private const LONG_IMAGE = 'theming-restore-long-image';
	private const USERS = [
		self::CUSTOM_IMAGE,
		self::SHIPPED_IMAGE,
		self::IMAGE_AND_COLOR,
		self::DEFAULT_IMAGE,
		self::NO_IMAGE,
		self::COLOR_OF_OTHER_APP,
		self::IMAGE_OF_OTHER_APP,
		self::LONG_IMAGE,
	];

	private IConfig&MockObject $config;
	private IJobList&MockObject $jobList;
	private LoggerInterface&MockObject $logger;
	private BackgroundService&MockObject $service;
	private ISimpleFile&MockObject $stateFile;
	private ITimeFactory&MockObject $time;
	private IUserConfig $userConfig;
	private RestoreBackgroundImageColor $job;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = $this->createMock(BackgroundService::class);
		$this->stateFile = $this->createMock(ISimpleFile::class);
		$this->time = $this->createMock(ITimeFactory::class);
		$this->userConfig = Server::get(IUserConfig::class);
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturn(true);
		$folder->method('getFile')->willReturn($this->stateFile);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->with('global')->willReturn($folder);
		$this->job = new RestoreBackgroundImageColor(
			$this->time,
			$this->config,
			$appData,
			$this->jobList,
			Server::get(IDBConnection::class),
			$this->logger,
			$this->service,
		);
	}

	protected function tearDown(): void {
		foreach (self::USERS as $userId) {
			$this->userConfig->deleteAllUserConfig($userId);
		}

		parent::tearDown();
	}

	private function runStage(string $stage): void {
		// Job::start() only logs failures of the job, rethrow them so the test fails with the cause
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(static fn (string $message, array $context) => throw $context['exception'] ?? new \RuntimeException($message));
		$this->overwriteService(LoggerInterface::class, $logger);
		$this->job->setArgument(['stage' => $stage]);

		$this->job->start($this->jobList);
	}

	public function testPreparationStoresUsersWithAnImageButNoColor(): void {
		$this->userConfig->setValueString(self::CUSTOM_IMAGE, Application::APP_ID, 'background_image', BackgroundService::BACKGROUND_CUSTOM);
		$this->userConfig->setValueString(self::SHIPPED_IMAGE, Application::APP_ID, 'background_image', array_key_first(BackgroundService::SHIPPED_BACKGROUNDS));
		$this->userConfig->setValueString(self::IMAGE_AND_COLOR, Application::APP_ID, 'background_image', BackgroundService::BACKGROUND_CUSTOM);
		$this->userConfig->setValueString(self::IMAGE_AND_COLOR, Application::APP_ID, 'background_color', '#ff0000');
		$this->userConfig->setValueString(self::DEFAULT_IMAGE, Application::APP_ID, 'background_image', BackgroundService::BACKGROUND_DEFAULT);
		$this->userConfig->setValueString(self::NO_IMAGE, Application::APP_ID, 'primary_color', '#ff0000');
		$this->userConfig->setValueString(self::COLOR_OF_OTHER_APP, Application::APP_ID, 'background_image', BackgroundService::BACKGROUND_CUSTOM);
		$this->userConfig->setValueString(self::COLOR_OF_OTHER_APP, 'dashboard', 'background_color', '#ff0000');
		$this->userConfig->setValueString(self::IMAGE_OF_OTHER_APP, 'dashboard', 'background_image', BackgroundService::BACKGROUND_CUSTOM);
		// Longer than Oracle can convert from a CLOB to a string
		$this->userConfig->setValueString(self::LONG_IMAGE, Application::APP_ID, 'background_image', str_repeat('a', 4001));
		$storedUserIds = [];
		$this->stateFile->method('putContent')->willReturnCallback(static function (string $content) use (&$storedUserIds): void {
			$storedUserIds = json_decode($content, true);
		});
		$queuedArguments = [];
		$this->jobList->method('add')->willReturnCallback(static function (string $job, array $argument) use (&$queuedArguments): void {
			$queuedArguments[] = $argument;
		});

		$this->runStage(RestoreBackgroundImageColor::STAGE_PREPARE);

		$this->assertSame([['stage' => RestoreBackgroundImageColor::STAGE_EXECUTE]], $queuedArguments);
		$this->assertEqualsCanonicalizing(
			[self::CUSTOM_IMAGE, self::SHIPPED_IMAGE, self::COLOR_OF_OTHER_APP, self::LONG_IMAGE],
			array_intersect($storedUserIds, self::USERS),
		);
	}

	public function testFailedPreparationIsTriedAgainAfterAnHour(): void {
		$exception = new \RuntimeException();
		$this->stateFile->method('putContent')->willThrowException($exception);
		$this->time->method('getTime')->willReturn(1000);
		$this->jobList->expects($this->once())
			->method('scheduleAfter')
			->with(RestoreBackgroundImageColor::class, 4600, ['stage' => RestoreBackgroundImageColor::STAGE_PREPARE]);
		$this->jobList->expects($this->never())->method('add');
		$this->expectExceptionObject($exception);

		$this->runStage(RestoreBackgroundImageColor::STAGE_PREPARE);
	}

	public function testExecutionContinuesAfterAFailure(): void {
		$this->stateFile->method('getContent')->willReturn(json_encode(['alice', 'bob', 'carol']));
		$this->config->method('getUserValue')->willReturnMap([
			['alice', Application::APP_ID, 'background_image', '', BackgroundService::BACKGROUND_CUSTOM],
			['alice', Application::APP_ID, 'background_color', '', ''],
			['bob', Application::APP_ID, 'background_image', '', BackgroundService::BACKGROUND_CUSTOM],
			['bob', Application::APP_ID, 'background_color', '', '#ff0000'],
			['carol', Application::APP_ID, 'background_image', '', BackgroundService::BACKGROUND_CUSTOM],
			['carol', Application::APP_ID, 'background_color', '', ''],
		]);
		$exception = new \TypeError();
		$restoredUserIds = [];
		$this->service->method('recalculateMeanColor')->willReturnCallback(static function (string $userId) use ($exception, &$restoredUserIds): void {
			if ($userId === 'alice') {
				throw $exception;
			}
			$restoredUserIds[] = $userId;
		});
		$this->logger->expects($this->once())
			->method('warning')
			->with($this->anything(), ['app' => Application::APP_ID, 'user' => 'alice', 'exception' => $exception]);
		$this->stateFile->expects($this->once())->method('delete');
		$this->jobList->expects($this->never())->method('add');

		$this->runStage(RestoreBackgroundImageColor::STAGE_EXECUTE);

		$this->assertSame(['carol'], $restoredUserIds);
	}

	public function testExecutionOnlySetsTheBackgroundColorOfShippedBackgrounds(): void {
		$this->stateFile->method('getContent')->willReturn(json_encode(['alice']));
		$this->config->method('getUserValue')->willReturnMap([
			['alice', Application::APP_ID, 'background_image', '', 'hannah-maclean-soft-floral.jpg'],
			['alice', Application::APP_ID, 'background_color', '', ''],
		]);
		$this->config->expects($this->once())
			->method('setUserValue')
			->with('alice', Application::APP_ID, 'background_color', '#e4d2c1');
		$this->service->expects($this->never())->method($this->anything());

		$this->runStage(RestoreBackgroundImageColor::STAGE_EXECUTE);
	}
}
