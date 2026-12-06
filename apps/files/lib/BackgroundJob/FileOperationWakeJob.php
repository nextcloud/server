<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\BackgroundJob;

use OCA\Files\Service\FileOperationQueueRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Override;

class FileOperationWakeJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private FileOperationQueueRunner $runner,
		private IJobList $jobs,
	) {
		parent::__construct($time);
	}

	#[Override]
	protected function run($argument): void {
		if (is_array($argument) && isset($argument['id']) && is_string($argument['id'])
			&& $this->runner->process($argument['id'])) {
			$this->jobs->add(self::class, $argument);
		}
	}
}
