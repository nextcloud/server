<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use OCA\Files\Db\ResumableUpload;
use OCA\Files\Db\ResumableUploadMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Snowflake\ISnowflakeDecoder;

final readonly class ResumableUploadService {
	/** Seconds an upload resource stays available after its creation */
	public const int LIFETIME = 24 * 60 * 60;

	private const int EXPIRY_BATCH_SIZE = 100;

	public function __construct(
		private ResumableUploadMapper $mapper,
		private ISnowflakeDecoder $snowflakeDecoder,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Expired uploads are deleted and treated as missing.
	 */
	public function find(string $userId, string $token): ?ResumableUpload {
		$upload = $this->mapper->findByToken($userId, $token);
		if ($upload instanceof ResumableUpload && $this->isExpired($upload)) {
			$this->delete($upload);
			return null;
		}

		return $upload;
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
	 */
	public function delete(ResumableUpload $upload): void {
		if (file_exists($upload->path)) {
			unlink($upload->path);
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
