<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\BackgroundJob;

use OCA\Files_Sharing\External\Manager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;

/**
 * Deletes the shares of files in the storage of a federated share that no longer exists.
 *
 * The job only removes itself after a complete run, so an interrupted run continues with the
 * shares that are left. Shares that can't be deleted are logged and skipped.
 */
class CleanupReSharesJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly Manager $manager,
		private readonly IJobList $jobList,
	) {
		parent::__construct($time);

		$this->setInterval(10 * 60);
	}

	/**
	 * @param array{storage: int} $argument
	 */
	#[\Override]
	protected function run($argument): void {
		$this->manager->removeReSharesInStorage($argument['storage']);
		$this->jobList->remove(self::class, $argument);
	}
}
