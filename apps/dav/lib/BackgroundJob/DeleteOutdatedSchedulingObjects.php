<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\BackgroundJob;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class DeleteOutdatedSchedulingObjects extends TimedJob {
	/** Counter proposals are kept for the organizer to accept or decline them */
	public const COUNTER_RETENTION = 30 * 24 * 60 * 60;

	public function __construct(
		private CalDavBackend $calDavBackend,
		private LoggerInterface $logger,
		ITimeFactory $timeFactory,
	) {
		parent::__construct($timeFactory);
		$this->setInterval(23 * 60 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	/**
	 * @param array $argument
	 */
	#[\Override]
	protected function run($argument): void {
		$now = $this->time->getTime();
		$this->calDavBackend->deleteOutdatedSchedulingObjects($now - (60 * 60), 50000, $now - self::COUNTER_RETENTION);
		$this->logger->info('Removed outdated scheduling objects');
	}
}
