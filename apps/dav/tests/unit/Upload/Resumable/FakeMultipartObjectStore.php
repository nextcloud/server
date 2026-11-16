<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload\Resumable;

use Aws\Result;
use OC\Files\ObjectStore\StorageObjectStore;
use OCA\DAV\Upload\Resumable\MultipartWriter;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\Files\ObjectStore\IObjectStoreMultiPartUpload;
use OCP\Files\Storage\IStorage;
use Override;

/**
 * Object store with multipart uploads kept in memory, enforcing the part rules of S3.
 */
final class FakeMultipartObjectStore implements IObjectStore, IObjectStoreMultiPartUpload {
	private readonly StorageObjectStore $objectStore;

	/** @var array<string, array{urn: string, parts: array<int, string>}> */
	public array $uploads = [];

	/** Number of part uploads that succeed before the next one fails, null to never fail */
	public ?int $failAfterParts = null;

	public function __construct(IStorage $storage) {
		$this->objectStore = new StorageObjectStore($storage);
	}

	#[Override]
	public function getStorageId(): string {
		return $this->objectStore->getStorageId();
	}

	#[Override]
	public function readObject($urn) {
		return $this->objectStore->readObject($urn);
	}

	#[Override]
	public function writeObject($urn, $stream, ?string $mimetype = null): void {
		$this->objectStore->writeObject($urn, $stream, $mimetype);
	}

	#[Override]
	public function deleteObject($urn): void {
		$this->objectStore->deleteObject($urn);
	}

	#[Override]
	public function objectExists($urn) {
		return $this->objectStore->objectExists($urn);
	}

	#[Override]
	public function copyObject($from, $to): void {
		$this->objectStore->copyObject($from, $to);
	}

	#[Override]
	public function preSignedUrl(string $urn, \DateTimeInterface $expiration, ?string $filename = null): ?string {
		return null;
	}

	#[Override]
	public function initiateMultipartUpload(string $urn): string {
		$uploadId = 'upload-' . count($this->uploads);
		$this->uploads[$uploadId] = ['urn' => $urn, 'parts' => []];
		return $uploadId;
	}

	/**
	 * @param resource $stream
	 * @param int $size
	 */
	#[Override]
	public function uploadMultipartPart(string $urn, string $uploadId, int $partId, $stream, $size): Result {
		if ($this->failAfterParts !== null) {
			if ($this->failAfterParts === 0) {
				throw new \RuntimeException('Part upload failed');
			}

			--$this->failAfterParts;
		}

		$this->getUpload($urn, $uploadId);
		if (!stream_get_meta_data($stream)['seekable']) {
			throw new \InvalidArgumentException('The body of a part must be seekable');
		}

		$content = stream_get_contents($stream);
		if ($content === false || strlen($content) !== $size) {
			throw new \InvalidArgumentException('The body of a part must match its size');
		}

		$this->uploads[$uploadId]['parts'][$partId] = $content;
		return new Result(['ETag' => '"' . md5($content) . '"']);
	}

	#[Override]
	public function completeMultipartUpload(string $urn, string $uploadId, array $result): int {
		$parts = $this->getUpload($urn, $uploadId)['parts'];
		ksort($parts);
		$numbers = array_keys($parts);
		/** @var list<array{PartNumber: int, ETag: string}> $result */
		if (array_column($result, 'PartNumber') !== $numbers) {
			throw new \InvalidArgumentException('Parts do not match');
		}

		$last = end($numbers);
		foreach ($parts as $number => $content) {
			if ($number !== $last && strlen($content) < MultipartWriter::MIN_PART_SIZE) {
				throw new \InvalidArgumentException('EntityTooSmall');
			}
		}

		$content = implode('', $parts);
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new \RuntimeException('Could not create stream');
		}

		fwrite($stream, $content);
		rewind($stream);
		$this->objectStore->writeObject($urn, $stream);
		unset($this->uploads[$uploadId]);
		return strlen($content);
	}

	#[Override]
	public function abortMultipartUpload(string $urn, string $uploadId): void {
		$this->getUpload($urn, $uploadId);
		unset($this->uploads[$uploadId]);
	}

	#[Override]
	public function getMultipartUploads(string $urn, string $uploadId): array {
		$parts = [];
		foreach ($this->getUpload($urn, $uploadId)['parts'] as $number => $content) {
			$parts[] = ['PartNumber' => $number, 'ETag' => '"' . md5($content) . '"', 'Size' => strlen($content)];
		}

		return $parts;
	}

	/**
	 * @return array{urn: string, parts: array<int, string>}
	 */
	private function getUpload(string $urn, string $uploadId): array {
		if (!isset($this->uploads[$uploadId]) || $this->uploads[$uploadId]['urn'] !== $urn) {
			throw new \InvalidArgumentException('NoSuchUpload');
		}

		return $this->uploads[$uploadId];
	}
}
