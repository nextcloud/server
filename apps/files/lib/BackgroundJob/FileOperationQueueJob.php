<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\BackgroundJob;

use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\FileOperationQueueRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Override;

class FileOperationQueueJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private FileOperationQueue $queue,
		private FileOperationQueueRunner $runner,
	) {
		parent::__construct($time);
		$this->setInterval(30);
		$this->setAllowParallelRuns(false);
	}

	#[Override]
	protected function run($argument): void {
		$this->queue->recoverAndPrune();
		$this->runner->process();
	}
}
