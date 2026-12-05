<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Storage;

use OC\Files\Cache\FailedCache;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\Lock\ILockingProvider;

/**
 * Storage placeholder to represent a missing precondition, storage unavailable
 */
class FailedStorage extends Common {
	/** @var \Exception */
	protected $e;

	/**
	 * @param array $parameters ['exception' => \Exception]
	 */
	public function __construct(array $parameters) {
		$this->e = $parameters['exception'];
		if (!$this->e) {
			throw new \InvalidArgumentException('Missing "exception" argument in FailedStorage constructor');
		}
	}

	#[\Override]
	public function getId(): string {
		// we can't return anything sane here
		return 'failedstorage';
	}

	#[\Override]
	public function mkdir(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function rmdir(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function opendir(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function is_dir(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function is_file(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function stat(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function filetype(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function filesize(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function isCreatable(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function isReadable(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function isUpdatable(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function isDeletable(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function isSharable(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function getPermissions(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function file_exists(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function filemtime(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function file_get_contents(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function unlink(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function rename(string $source, string $target): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function copy(string $source, string $target): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function fopen(string $path, string $mode): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function getMimeType(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function hash(string $type, string $path, bool $raw = false): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function free_space(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function getLocalFile(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function hasUpdated(string $path, int $time): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function getETag(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function getDirectDownload(string $path): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function getDirectDownloadById(string $fileId): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function verifyPath(string $path, string $fileName): void {
	}

	#[\Override]
	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath, bool $preserveMtime = false): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function acquireLock(string $path, int $type, ILockingProvider $provider): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function releaseLock(string $path, int $type, ILockingProvider $provider): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function changeLock(string $path, int $type, ILockingProvider $provider): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function getAvailability(): never {
		$this->throwUnavailable();
	}

	#[\Override]
	public function setAvailability(bool $isAvailable): never {
		$this->throwUnavailable();
	}

	private function throwUnavailable(): never {
		throw new StorageNotAvailableException($this->e->getMessage(), (int)$this->e->getCode(), $this->e);
	}

	#[\Override]
	public function getCache(string $path = '', ?IStorage $storage = null): FailedCache {
		return new FailedCache();
	}
}
