<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload;

use OCA\DAV\BackgroundJob\UploadCleanup;
use OCP\BackgroundJob\IJobList;

class CleanupService {
	public function __construct(
		private IJobList $jobList,
	) {
	}

	public function addJob(string $uid, string $folder) {
		$this->jobList->add(UploadCleanup::class, ['uid' => $uid, 'folder' => $folder]);
	}

	/**
	 * Replace the folder's job with one that also knows the file receiving the parts directly,
	 * so an abandoned upload does not leave its multipart upload and part file behind.
	 * Once the folder is gone, the job removes itself.
	 */
	public function addDirectUploadJob(string $uid, string $folder, string $path, int $fileId, string $uploadId, bool $createdPartFile): void {
		$this->removeJob($uid, $folder);
		$this->jobList->add(UploadCleanup::class, [
			'uid' => $uid,
			'folder' => $folder,
			'directPath' => $path,
			'fileId' => $fileId,
			'uploadId' => $uploadId,
			'createdPartFile' => $createdPartFile,
		]);
	}

	public function removeJob(string $uid, string $folder) {
		$this->jobList->remove(UploadCleanup::class, ['uid' => $uid, 'folder' => $folder]);
	}
}
