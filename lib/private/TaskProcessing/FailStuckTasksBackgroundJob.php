<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\TaskProcessing;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\TaskProcessing\Exception\Exception;
use Override;
use Psr\Log\LoggerInterface;

class FailStuckTasksBackgroundJob extends TimedJob {
	public function __construct(
		ITimeFactory $timeFactory,
		private readonly Manager $taskProcessingManager,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($timeFactory);
		$this->setInterval(60 * 15);
	}

	#[Override]
	protected function run($argument): void {
		try {
			$this->taskProcessingManager->failStuckTasks();
		} catch (Exception $e) {
			$this->logger->warning('Failed to fail stuck task processing tasks', ['exception' => $e]);
		}
	}
}
