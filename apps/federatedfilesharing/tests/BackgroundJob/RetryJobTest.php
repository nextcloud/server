<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Tests\BackgroundJob;

use OCA\FederatedFileSharing\BackgroundJob\RetryJob;
use OCA\FederatedFileSharing\Notifications;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use Test\TestCase;

class RetryJobTest extends TestCase {
	public function testStartRetriesAFailedNotificationAfterADeliveredOne(): void {
		$notifications = $this->createMock(Notifications::class);
		$notifications->method('sendUpdateToRemote')
			->willReturnCallback(static fn (string $remote, string $remoteId): bool => $remoteId === 'delivered');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())
			->method('add')
			->with(RetryJob::class, [
				'remote' => 'https://remote.test',
				'remoteId' => 'failed',
				'token' => 'token',
				'data' => '[]',
				'action' => 'unshare',
				'try' => 1,
				'lastRun' => 1000,
			]);
		$argument = ['remote' => 'https://remote.test', 'token' => 'token', 'action' => 'unshare', 'data' => '[]', 'try' => 0, 'lastRun' => 0];

		$job = new RetryJob($notifications, $time);
		$job->setArgument(['remoteId' => 'delivered'] + $argument);
		$job->start($jobList);
		$job->setArgument(['remoteId' => 'failed'] + $argument);
		$job->start($jobList);
	}
}
