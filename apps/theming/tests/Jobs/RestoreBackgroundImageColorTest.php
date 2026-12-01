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
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class RestoreBackgroundImageColorTest extends TestCase {
	private IConfig&MockObject $config;
	private IJobList&MockObject $jobList;
	private LoggerInterface&MockObject $logger;
	private BackgroundService&MockObject $service;
	private ISimpleFile&MockObject $stateFile;
	private RestoreBackgroundImageColor $job;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = $this->createMock(BackgroundService::class);
		$this->stateFile = $this->createMock(ISimpleFile::class);
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturn(true);
		$folder->method('getFile')->willReturn($this->stateFile);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->with('global')->willReturn($folder);
		$this->job = new RestoreBackgroundImageColor(
			$this->createMock(ITimeFactory::class),
			$this->config,
			$appData,
			$this->jobList,
			$this->createMock(IDBConnection::class),
			$this->logger,
			$this->service,
		);
	}

	private function runStage(string $stage): void {
		// Job::start() only logs failures of the job, rethrow them so the test fails with the cause
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(static fn (string $message, array $context) => throw $context['exception'] ?? new \RuntimeException($message));
		$this->overwriteService(LoggerInterface::class, $logger);
		$this->job->setArgument(['stage' => $stage]);

		$this->job->start($this->jobList);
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
