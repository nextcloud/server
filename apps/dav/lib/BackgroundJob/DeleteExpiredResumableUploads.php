<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\BackgroundJob;

use OCA\DAV\Upload\Resumable\ResumableUploadService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Override;

final class DeleteExpiredResumableUploads extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ResumableUploadService $resumableUploadService,
	) {
		parent::__construct($time);

		$this->setInterval(60 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[Override]
	protected function run(mixed $argument): void {
		$this->resumableUploadService->deleteExpired();
	}
}
