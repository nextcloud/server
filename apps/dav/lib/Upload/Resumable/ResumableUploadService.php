<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\GenericFileException;
use OCP\Security\ISecureRandom;
use OCP\Snowflake\ISnowflakeDecoder;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
final readonly class ResumableUploadService {
	/** Seconds an upload resource stays available after its creation */
	public const int LIFETIME = 24 * 60 * 60;

	private const int TOKEN_LENGTH = 32;

	private const int EXPIRY_BATCH_SIZE = 100;

	public function __construct(
		private ResumableUploadMapper $mapper,
		private ResumableUploadWriterFactory $writerFactory,
		private ISecureRandom $secureRandom,
		private ISnowflakeDecoder $snowflakeDecoder,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Creates a new upload resource for the target.
	 *
	 * @param string $userId Owner of the files the upload is written to
	 * @param ?string $shareToken Token of the public share the upload is created through
	 * @param string $targetPath Absolute path of the target in the virtual filesystem
	 * @param string $davPath Path of the target in the DAV tree
	 * @return ?ResumableUpload Null if the storage of the target does not support resumable uploads
	 */
	public function create(string $userId, ?string $shareToken, string $targetPath, string $davPath): ?ResumableUpload {
		$upload = new ResumableUpload();
		$upload->userId = $userId;
		$upload->shareToken = $shareToken;
		$upload->token = $this->secureRandom->generate(self::TOKEN_LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);
		$upload->targetPath = $targetPath;
		$upload->davPath = $davPath;
		if (!$this->writerFactory->configure($upload)) {
			return null;
		}

		try {
			$writer = $this->writerFactory->get($upload);
			$writer->start();
		} catch (GenericFileException $genericFileException) {
			$this->logger->warning('Could not start resumable upload', ['exception' => $genericFileException]);
			return null;
		}

		try {
			$this->mapper->insert($upload);
		} catch (\Throwable $throwable) {
			$writer->cancel();
			throw $throwable;
		}

		return $upload;
	}

	/**
	 * Expired uploads are deleted and treated as missing.
	 */
	public function find(string $userId, ?string $shareToken, string $token): ?ResumableUpload {
		$upload = $this->mapper->findByToken($userId, $shareToken, $token);
		if ($upload instanceof ResumableUpload && $this->isExpired($upload)) {
			$this->delete($upload);
			return null;
		}

		return $upload;
	}

	/**
	 * @throws GenericFileException
	 */
	public function getWriter(ResumableUpload $upload): IResumableUploadWriter {
		return $this->writerFactory->get($upload);
	}

	public function update(ResumableUpload $upload): void {
		$this->mapper->update($upload);
	}

	/**
	 * @return non-negative-int
	 */
	public function getRemainingLifetime(ResumableUpload $upload): int {
		$createdAt = $this->snowflakeDecoder->decode($upload->id)->getCreatedAt()->getTimestamp();

		return max(0, $createdAt + self::LIFETIME - $this->timeFactory->getTime());
	}

	public function isExpired(ResumableUpload $upload): bool {
		return $this->getRemainingLifetime($upload) === 0;
	}

	/**
	 * Deletes the upload together with its representation data.
	 *
	 * The upload is deleted even if its data can not be removed, for example because the owner was deleted,
	 * so a broken upload can not block the deletion of expired uploads.
	 */
	public function delete(ResumableUpload $upload): void {
		try {
			$this->writerFactory->get($upload)->cancel();
		} catch (\Exception $exception) {
			$this->logger->warning('Could not remove the data of resumable upload ' . $upload->id, ['exception' => $exception]);
		}

		$this->mapper->delete($upload);
	}

	/**
	 * Uploads are iterated in order of their Snowflake IDs, which is the order of creation,
	 * so the iteration stops at the first upload that is not expired yet.
	 */
	public function deleteExpired(): void {
		$lastId = null;
		do {
			$count = 0;
			foreach ($this->mapper->findByAfterId([], $lastId, self::EXPIRY_BATCH_SIZE) as $upload) {
				if (!$this->isExpired($upload)) {
					return;
				}

				$this->delete($upload);
				$lastId = $upload->id;
				++$count;
			}
		} while ($count === self::EXPIRY_BATCH_SIZE);
	}
}
