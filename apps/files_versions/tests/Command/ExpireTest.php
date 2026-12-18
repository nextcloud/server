<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Versions\Tests\Command;

use OCA\Files_Versions\BackgroundJob\ExpireFileVersions;
use OCA\Files_Versions\Command\Expire;
use OCP\BackgroundJob\IJobList;
use Test\TestCase;

class ExpireTest extends TestCase {
	public function testQueuedCommandsMoveToTheBackgroundJob(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())
			->method('add')
			->with(ExpireFileVersions::class, ['uid' => 'alice', 'path' => '/file.txt']);
		$this->overwriteService(IJobList::class, $jobList);

		try {
			$command = unserialize(serialize(new Expire('alice', '/file.txt')));
			$command->handle();
		} finally {
			$this->restoreService(IJobList::class);
		}
	}
}
