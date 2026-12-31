<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Jobs;

use OCA\Theming\Jobs\MigrateBackgroundImages;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class MigrateBackgroundImagesTest extends TestCase {
	public function testFailedPreparationIsTriedAgainAfterAnHour(): void {
		$exception = new \RuntimeException();
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willThrowException($exception);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())
			->method('scheduleAfter')
			->with(MigrateBackgroundImages::class, 4600, ['stage' => MigrateBackgroundImages::STAGE_PREPARE]);
		$jobList->expects($this->never())->method('add');
		// Job::start() only logs failures of the job, rethrow them
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(static fn (string $message, array $context) => throw $context['exception']);
		$this->overwriteService(LoggerInterface::class, $logger);
		$job = new MigrateBackgroundImages(
			$time,
			$this->createMock(IAppDataFactory::class),
			$jobList,
			$connection,
			$this->createMock(IAppData::class),
			$this->createMock(LoggerInterface::class),
		);
		$job->setArgument(['stage' => MigrateBackgroundImages::STAGE_PREPARE]);
		$this->expectExceptionObject($exception);

		$job->start($jobList);
	}
}
