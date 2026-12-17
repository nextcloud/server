<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Tests\BackgroundJob;

use OCA\Files_Sharing\BackgroundJob\CleanupReSharesJob;
use OCA\Files_Sharing\External\Manager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CleanupReSharesJobTest extends TestCase {
	private Manager&MockObject $manager;
	private IJobList&MockObject $jobList;
	private CleanupReSharesJob $job;

	protected function setUp(): void {
		parent::setUp();

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(999999999);
		$this->manager = $this->createMock(Manager::class);
		$this->jobList = $this->createMock(IJobList::class);

		$this->job = new CleanupReSharesJob($time, $this->manager, $this->jobList);
		$this->job->setArgument(['storage' => 42]);
	}

	public function testRemovesItselfAfterACompleteRun(): void {
		$this->manager->expects($this->once())
			->method('removeReSharesInStorage')
			->with(42);
		$this->jobList->expects($this->once())
			->method('remove')
			->with(CleanupReSharesJob::class, ['storage' => 42]);

		$this->job->start($this->jobList);
	}

	public function testStaysQueuedWhenTheRunFails(): void {
		$this->manager->method('removeReSharesInStorage')
			->willThrowException(new \RuntimeException('Database not reachable'));
		$this->jobList->expects($this->never())->method('remove');

		$this->job->start($this->jobList);
	}
}
