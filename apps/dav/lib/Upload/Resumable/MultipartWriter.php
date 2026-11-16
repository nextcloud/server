<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Files\GenericFileException;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\NotFoundException;
use OCP\Files\ObjectStore\IObjectStoreMultiPartUpload;
use OCP\Files\Storage\IStorage;
use Override;

/**
 * Uploads the representation data as parts of an object store multipart upload.
 *
 * All parts except the last one need a minimum size, so data that does not fill a part yet is kept in a tail file.
 * The tail is removed before it is uploaded as part of a new part, so an interrupted request can lose data but never
 * counts data twice. Losing data is fine, as the client resumes from the offset that is reported afterwards.
 *
 * @internal
 */
final readonly class MultipartWriter implements IResumableUploadWriter {
	/** Minimum size of all parts except the last one */
	public const int MIN_PART_SIZE = 5 * 1024 * 1024;

	/** Part size while the length of the upload is unknown */
	public const int DEFAULT_PART_SIZE = 16 * 1024 * 1024;

	public const int MAX_PARTS = 10000;

	/**
	 * @param IStorage $storage Storage of the part file, which is the target itself when the target already exists
	 * @param IStorage $tailStorage Storage of the tail file
	 */
	public function __construct(
		private ResumableUpload $upload,
		private IStorage $storage,
		private string $internalPath,
		private IStorage $tailStorage,
		private string $tailInternalPath,
		private IMimeTypeDetector $mimeTypeDetector,
	) {
	}

	#[Override]
	public function start(): void {
		$this->ensureParentExists($this->storage, $this->internalPath);
		$this->ensureParentExists($this->tailStorage, $this->tailInternalPath);
		if (!$this->storage->file_exists($this->internalPath) && !$this->storage->touch($this->internalPath)) {
			throw new GenericFileException('Could not create the part file');
		}

		$this->upload->multipartId = $this->getMultipartStore()->initiateMultipartUpload($this->getUrn());
	}

	#[Override]
	public function getOffset(): int {
		$offset = $this->getTailSize();
		foreach ($this->getParts() as $part) {
			$offset += $part['Size'];
		}

		return max(0, $offset);
	}

	#[Override]
	public function append($data, ?int $maxBytes): int {
		$partSize = $this->getPartSize();
		$partNumber = count($this->getParts()) + 1;

		$buffer = $this->createBuffer();
		$bufferSize = $this->takeTail($buffer);

		$copied = 0;
		while (true) {
			$length = $partSize - $bufferSize;
			if ($maxBytes !== null) {
				$length = min($length, $maxBytes - $copied);
			}

			if ($length > 0) {
				$read = stream_copy_to_stream($data, $buffer, $length);
				if ($read === false) {
					throw new GenericFileException('Could not read the request content');
				}

				$copied += $read;
				$bufferSize += $read;
			}

			if ($bufferSize < $partSize) {
				break;
			}

			$this->uploadPart($partNumber, $buffer, $bufferSize);
			++$partNumber;
			$buffer = $this->createBuffer();
			$bufferSize = 0;
		}

		if ($bufferSize > 0) {
			$this->writeTail($buffer);
		}

		fclose($buffer);
		return max(0, $copied);
	}

	#[Override]
	public function complete(): void {
		$store = $this->getMultipartStore();
		$urn = $this->getUrn();
		$uploadId = $this->getUploadId();
		$parts = $this->getParts();

		$buffer = $this->createBuffer();
		$tailSize = $this->takeTail($buffer);
		if ($tailSize > 0) {
			$this->uploadPart(count($parts) + 1, $buffer, $tailSize);
			$parts = $this->getParts();
		}

		fclose($buffer);

		if ($parts === []) {
			// A multipart upload needs at least one part, so empty content is written directly
			$store->abortMultipartUpload($urn, $uploadId);
			if ($this->storage->file_put_contents($this->internalPath, '') === false) {
				throw new GenericFileException('Could not write the empty part file');
			}

			$size = 0;
		} else {
			usort($parts, fn (array $a, array $b): int => $a['PartNumber'] <=> $b['PartNumber']);
			$size = $store->completeMultipartUpload($urn, $uploadId, array_map(fn (array $part): array => [
				'PartNumber' => $part['PartNumber'],
				'ETag' => $part['ETag'],
			], $parts));
		}

		$this->upload->multipartId = null;

		// The object was written next to the storage, so the file cache is updated to match it
		$cacheEntry = $this->storage->getCache()->get($this->internalPath);
		if ($cacheEntry === false) {
			throw new GenericFileException('The part file does not exist anymore');
		}

		$this->storage->getCache()->update($cacheEntry->getId(), [
			'size' => $size,
			'mtime' => time(),
			'storage_mtime' => time(),
			'mimetype' => $this->mimeTypeDetector->detectPath(basename($this->upload->targetPath)),
		]);
	}

	#[Override]
	public function getPartFile(): array {
		return [$this->storage, $this->internalPath];
	}

	#[Override]
	public function cancel(): void {
		if ($this->upload->multipartId !== null) {
			try {
				$this->getMultipartStore()->abortMultipartUpload($this->getUrn(), $this->upload->multipartId);
			} catch (\Exception) {
				// The multipart upload expires in the object store as well
			}
		}

		if ($this->tailStorage->file_exists($this->tailInternalPath)) {
			$this->tailStorage->unlink($this->tailInternalPath);
		}

		// An existing target is written in place and must be kept
		if ($this->upload->partPath !== $this->upload->targetPath && $this->storage->file_exists($this->internalPath)) {
			$this->storage->unlink($this->internalPath);
		}
	}

	/**
	 * Parts must not exceed the maximum number of parts once the length of the upload is known.
	 *
	 * @return positive-int
	 */
	private function getPartSize(): int {
		if ($this->upload->size === null) {
			return self::DEFAULT_PART_SIZE;
		}

		return max(self::MIN_PART_SIZE, (int)ceil($this->upload->size / (self::MAX_PARTS - 1)));
	}

	/**
	 * @return list<array{PartNumber: int, ETag: string, Size: int}>
	 * @throws GenericFileException
	 */
	private function getParts(): array {
		$parts = [];
		/** @var mixed $part */
		foreach ($this->getMultipartStore()->getMultipartUploads($this->getUrn(), $this->getUploadId()) as $part) {
			$number = is_array($part) ? ($part['PartNumber'] ?? null) : null;
			$etag = is_array($part) ? ($part['ETag'] ?? null) : null;
			$size = is_array($part) ? ($part['Size'] ?? null) : null;
			if (!is_numeric($number) || !is_string($etag) || !is_numeric($size)) {
				throw new GenericFileException('Invalid part in multipart upload');
			}

			$parts[] = [
				'PartNumber' => (int)$number,
				'ETag' => $etag,
				'Size' => (int)$size,
			];
		}

		return $parts;
	}

	/**
	 * @param resource $buffer
	 * @throws GenericFileException
	 */
	private function uploadPart(int $partNumber, $buffer, int $size): void {
		if ($partNumber > self::MAX_PARTS) {
			throw new GenericFileException('Too many parts for multipart upload');
		}

		rewind($buffer);
		$this->getMultipartStore()->uploadMultipartPart($this->getUrn(), $this->getUploadId(), $partNumber, $buffer, $size);
	}

	/**
	 * Moves the content of the tail into the buffer.
	 *
	 * @param resource $buffer
	 * @return non-negative-int The size of the tail
	 * @throws GenericFileException
	 */
	private function takeTail($buffer): int {
		if (!$this->tailStorage->file_exists($this->tailInternalPath)) {
			return 0;
		}

		$tail = $this->tailStorage->fopen($this->tailInternalPath, 'rb');
		if ($tail === false) {
			throw new GenericFileException('Could not read the tail of the upload');
		}

		$size = stream_copy_to_stream($tail, $buffer);
		fclose($tail);
		if ($size === false) {
			throw new GenericFileException('Could not read the tail of the upload');
		}

		$this->tailStorage->unlink($this->tailInternalPath);
		return max(0, $size);
	}

	/**
	 * @param resource $buffer
	 * @throws GenericFileException
	 */
	private function writeTail($buffer): void {
		rewind($buffer);
		$tail = $this->tailStorage->fopen($this->tailInternalPath, 'wb');
		if ($tail === false) {
			throw new GenericFileException('Could not write the tail of the upload');
		}

		$written = stream_copy_to_stream($buffer, $tail);
		fclose($tail);
		if ($written === false) {
			throw new GenericFileException('Could not write the tail of the upload');
		}
	}

	/**
	 * @return non-negative-int
	 */
	private function getTailSize(): int {
		if (!$this->tailStorage->file_exists($this->tailInternalPath)) {
			return 0;
		}

		$size = $this->tailStorage->filesize($this->tailInternalPath);
		if ($size === false) {
			throw new GenericFileException('Could not read the size of the tail of the upload');
		}

		return max(0, (int)$size);
	}

	/**
	 * The object store SDK needs a seekable stream with a known size for each part.
	 *
	 * @return resource
	 */
	private function createBuffer() {
		$buffer = fopen('php://temp', 'w+b');
		if ($buffer === false) {
			throw new GenericFileException('Could not create a buffer for the upload');
		}

		return $buffer;
	}

	private function ensureParentExists(IStorage $storage, string $internalPath): void {
		$parent = dirname($internalPath);
		if ($parent !== '.' && !$storage->is_dir($parent) && !$storage->mkdir($parent)) {
			throw new GenericFileException('Could not create the folder of the upload');
		}
	}

	private function getObjectStoreStorage(): ObjectStoreStorage {
		$storage = $this->storage;
		if ($storage instanceof Wrapper) {
			$storage = $storage->getInstanceOfStorage(ObjectStoreStorage::class);
		}

		if (!$storage instanceof ObjectStoreStorage) {
			throw new GenericFileException('The storage of the upload is not an object store');
		}

		return $storage;
	}

	private function getMultipartStore(): IObjectStoreMultiPartUpload {
		$objectStore = $this->getObjectStoreStorage()->getObjectStore();
		if (!$objectStore instanceof IObjectStoreMultiPartUpload) {
			throw new GenericFileException('The object store does not support multipart uploads');
		}

		return $objectStore;
	}

	/**
	 * The URN is looked up by the file ID, so wrappers that change paths do not matter.
	 */
	/**
	 * @throws NotFoundException
	 */
	private function getUrn(): string {
		$cacheEntry = $this->storage->getCache()->get($this->internalPath);
		if ($cacheEntry === false) {
			throw new NotFoundException('The part file does not exist anymore');
		}

		return $this->getObjectStoreStorage()->getURN($cacheEntry->getId());
	}

	private function getUploadId(): string {
		if ($this->upload->multipartId === null) {
			throw new GenericFileException('The multipart upload was not started');
		}

		return $this->upload->multipartId;
	}
}
