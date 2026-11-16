<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Local;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Encryption\IManager;
use OCP\Files\GenericFileException;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\ObjectStore\IObjectStoreMultiPartUpload;
use OCP\Files\Storage\IStorage;

/**
 * @internal
 */
final readonly class ResumableUploadWriterFactory {
	public function __construct(
		private ISetupManager $setupManager,
		private IMountManager $mountManager,
		private IManager $encryptionManager,
		private IMimeTypeDetector $mimeTypeDetector,
	) {
	}

	/**
	 * Picks the backend that can store the data for the target of the upload and sets the path of its part file.
	 *
	 * @return bool False if no backend supports the storage of the target
	 */
	public function configure(ResumableUpload $upload): bool {
		// The encryption wrapper is also present while encryption is disabled, then it does not change the data
		if ($this->encryptionManager->isEnabled()) {
			return false;
		}

		$target = $this->resolve($upload->targetPath);
		if ($target === null) {
			return false;
		}

		[$targetStorage, $targetInternalPath] = $target;
		if ($targetStorage->instanceOfStorage(Local::class)) {
			// The part file is renamed to the target, which is only cheap on the same storage
			$partPath = dirname($upload->targetPath) . '/' . hash('xxh128', basename($upload->targetPath)) . '.resumable-' . $upload->token . '.part';
			$part = $this->resolve($partPath);
			if ($part === null || $part[0]->getId() !== $targetStorage->getId()) {
				return false;
			}

			// Appending to the part file needs permission to edit files in the folder, which create-only folders like file drops do not have
			$partFolder = dirname($part[1]);
			if (!$part[0]->isUpdatable($partFolder === '.' ? '' : $partFolder)) {
				return false;
			}

			$upload->backend = ResumableUploadBackend::PartFile;
			$upload->partPath = $partPath;
			return true;
		}

		$objectStore = $this->getMultipartObjectStoreId($targetStorage);
		if ($objectStore !== null) {
			$upload->backend = ResumableUploadBackend::Multipart;

			// An existing target is overwritten in place to keep its file ID, the multipart upload is only visible once it is complete
			if ($targetStorage->is_file($targetInternalPath)) {
				$upload->partPath = $upload->targetPath;
				return true;
			}

			// A new target is collected outside of the files of the user, as object store files are visible as soon as they are in the file cache.
			// Moving it to the target only changes the file cache when both are in the same object store.
			$upload->partPath = $this->getUploadsPath($upload, 'part');
			$part = $this->resolve($upload->partPath);
			return $part !== null && $this->getMultipartObjectStoreId($part[0]) === $objectStore;
		}

		return false;
	}

	/**
	 * @throws GenericFileException
	 */
	public function get(ResumableUpload $upload): IResumableUploadWriter {
		[$storage, $internalPath] = $this->resolveOrFail($upload->partPath);

		if ($upload->backend === ResumableUploadBackend::PartFile) {
			return new PartFileWriter($storage, $internalPath);
		}

		[$tailStorage, $tailInternalPath] = $this->resolveOrFail($this->getUploadsPath($upload, 'tail'));
		return new MultipartWriter($upload, $storage, $internalPath, $tailStorage, $tailInternalPath, $this->mimeTypeDetector);
	}

	/**
	 * Path of a file of the upload in the uploads folder of the user, which is not visible to the user.
	 */
	private function getUploadsPath(ResumableUpload $upload, string $extension): string {
		return '/' . $upload->userId . '/uploads/resumable-' . $upload->token . '.' . $extension;
	}

	/**
	 * Returns the ID of the object store of the storage, if it supports multipart uploads.
	 */
	private function getMultipartObjectStoreId(IStorage $storage): ?string {
		if ($storage instanceof Wrapper) {
			$storage = $storage->getInstanceOfStorage(ObjectStoreStorage::class);
		}

		if (!$storage instanceof ObjectStoreStorage || !$storage->getObjectStore() instanceof IObjectStoreMultiPartUpload) {
			return null;
		}

		return $storage->getObjectStore()->getStorageId();
	}

	/**
	 * @return array{IStorage, string}
	 * @throws GenericFileException
	 */
	private function resolveOrFail(string $path): array {
		$resolved = $this->resolve($path);
		if ($resolved === null) {
			throw new GenericFileException('Storage of the upload is not available');
		}

		return $resolved;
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
