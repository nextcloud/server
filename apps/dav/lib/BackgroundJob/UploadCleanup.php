<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\BackgroundJob;

use Exception;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OCA\DAV\Upload\ChunkingV2Plugin;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\Server;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;

class UploadCleanup extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private IRootFolder $rootFolder,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);

		// Run once a day
		$this->setInterval(60 * 60 * 24);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument) {
		$uid = $argument['uid'];
		$folder = $argument['folder'];

		try {
			$userFolder = $this->rootFolder->getUserFolder($uid);
			$userRoot = $userFolder->getParent();
			/** @var Folder $uploads */
			$uploads = $userRoot->get('uploads');
			$uploadFolder = $uploads->get($folder);
		} catch (NotFoundException|UserNotFoundException $e) {
			$this->jobList->remove(self::class, $argument);
			return;
		}

		// Remove if all files have an mtime of more than a day or configured TTL
		$ttl = Server::get(IConfig::class)->getSystemValueInt('cache_chunk_gc_ttl', 60 * 60 * 24);
		$time = $this->time->getTime() - $ttl;

		if (!($uploadFolder instanceof Folder)) {
			$this->logger->error('Found a file inside the uploads folder. Uid: ' . $uid . ' folder: ' . $folder);
			if ($uploadFolder->getMTime() < $time) {
				$uploadFolder->delete();
			}
			$this->jobList->remove(self::class, $argument);
			return;
		}

		/** @var File[] $files */
		$files = $uploadFolder->getDirectoryListing();
		$initial = $uploadFolder->getMTime() < $time;

		$expire = array_reduce($files, function (bool $carry, File $file) use ($time) {
			return $carry && $file->getMTime() < $time;
		}, $initial);

		if ($expire) {
			$this->cancelDirectUpload($argument);
			$uploadFolder->delete();
			$this->jobList->remove(self::class, $argument);
		}
	}

	/**
	 * Abort the multipart upload of parts sent straight to another object store,
	 * and remove the part file that was created for them.
	 */
	private function cancelDirectUpload(array $argument): void {
		if (!isset($argument['directPath'], $argument['fileId'], $argument['uploadId'])) {
			return;
		}
		try {
			$node = $this->rootFolder->get($argument['directPath']);
		} catch (NotFoundException) {
			return;
		}
		$storage = $node->getStorage();
		// A different file at that path means the upload completed and the name was reused
		if ($node->getId() !== $argument['fileId'] || !$storage->instanceOfStorage(ObjectStoreStorage::class)) {
			return;
		}
		$objectStoreStorage = ChunkingV2Plugin::unwrapObjectStore($storage);
		$path = $objectStoreStorage->getCache()->getPathById($argument['fileId']);
		if ($path === null) {
			return;
		}
		try {
			$objectStoreStorage->cancelChunkedWrite($path, $argument['uploadId']);
		} catch (Exception $e) {
			$this->logger->warning('Could not abort the multipart upload of an abandoned chunked upload', ['exception' => $e]);
		}
		// Only a part file created for this upload; an existing file that received the parts stays
		if (($argument['createdPartFile'] ?? false) === true) {
			$objectStoreStorage->unlink($path);
		}
	}
}
