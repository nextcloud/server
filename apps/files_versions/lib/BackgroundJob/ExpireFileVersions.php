<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\BackgroundJob;

use OCA\Files_Versions\Service\ExpireVersionsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\StorageNotAvailableException;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Expires the versions of a file after they changed
 */
final class ExpireFileVersions extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly IUserManager $userManager,
		private readonly ExpireVersionsService $expireVersionsService,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{uid: string, path: string} $argument
	 */
	#[\Override]
	protected function run($argument): void {
		$uid = $argument['uid'];
		$path = $argument['path'];
		if (!$this->userManager->userExists($uid)) {
			return;
		}

		try {
			$this->expireVersionsService->expire($path, $uid);
		} catch (StorageNotAvailableException $storageNotAvailableException) {
			// external storages with session credentials can't be accessed from a background job
			$this->logger->warning($storageNotAvailableException->getMessage(), [
				'exception' => $storageNotAvailableException,
				'uid' => $uid,
				'path' => $path,
			]);
		}
	}
}
