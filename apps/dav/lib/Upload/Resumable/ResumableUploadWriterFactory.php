<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OC\Files\Storage\Local;
use OCP\Encryption\IManager;
use OCP\Files\GenericFileException;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;

/**
 * @internal
 */
final readonly class ResumableUploadWriterFactory {
	public function __construct(
		private ISetupManager $setupManager,
		private IMountManager $mountManager,
		private IManager $encryptionManager,
	) {
	}

	/**
	 * Returns the backend that can store the data for the target, or null if no backend supports its storage.
	 */
	public function getBackend(string $targetPath, string $partPath): ?ResumableUploadBackend {
		$target = $this->resolve($targetPath);
		$part = $this->resolve($partPath);
		// The part file is renamed to the target, which is only cheap on the same storage
		if ($target === null || $part === null || $target[0]->getId() !== $part[0]->getId()) {
			return null;
		}

		// The encryption wrapper is also present while encryption is disabled, then it does not change the data
		if ($this->encryptionManager->isEnabled()) {
			return null;
		}

		$storage = $target[0];

		if ($storage->instanceOfStorage(Local::class)) {
			return ResumableUploadBackend::PartFile;
		}

		return null;
	}

	/**
	 * Path of the part file next to the target, which is ignored by the scanner.
	 */
	public function getPartPath(string $targetPath, string $token): string {
		return dirname($targetPath) . '/' . hash('xxh128', basename($targetPath)) . '.resumable-' . $token . '.part';
	}

	/**
	 * @throws GenericFileException
	 */
	public function get(ResumableUpload $upload): IResumableUploadWriter {
		$part = $this->resolve($upload->partPath);
		if ($part === null) {
			throw new GenericFileException('Storage of the upload is not available');
		}

		return match ($upload->backend) {
			ResumableUploadBackend::PartFile => new PartFileWriter($part[0], $part[1]),
			ResumableUploadBackend::Multipart => throw new GenericFileException('Multipart uploads are not supported yet'),
		};
	}

	/**
	 * @return ?array{IStorage, string}
	 */
	private function resolve(string $path): ?array {
		$this->setupManager->setupForPath($path);
		$mount = $this->mountManager->find($path);
		$storage = $mount?->getStorage();
		if (!$mount instanceof IMountPoint || $storage === null) {
			return null;
		}

		return [$storage, $mount->getInternalPath($path)];
	}
}
