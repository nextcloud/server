<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\Bruteforce\Backend;

use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class DatabaseBackend implements IBackend {
	private const string TABLE_NAME = 'bruteforce_attempts';

	public function __construct(
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * {@inheritDoc}
	 */
	#[\Override]
	public function getAttempts(
		string $ipSubnet,
		int $maxAgeTimestamp,
		?string $action = null,
		?array $metadata = null,
		?string $uniqueHash = null,
	): int {
		$query = $this->db->getQueryBuilder();
		$query->select($query->func()->count('*', 'attempts'))
			->from(self::TABLE_NAME)
			->where($query->expr()->gt('occurred', $query->createNamedParameter($maxAgeTimestamp)))
			->andWhere($query->expr()->eq('subnet', $query->createNamedParameter($ipSubnet)));

		if ($action !== null) {
			$query->andWhere($query->expr()->eq('action', $query->createNamedParameter($action)));

			if ($metadata !== null) {
				$encoded = AttemptMetadata::encode($metadata);
				if ($encoded === null) {
					return 0;
				}
				$query->andWhere($query->expr()->eq('metadata', $query->createNamedParameter($encoded)));
			}
		}
		if ($uniqueHash !== null) {
			$query->andWhere($query->expr()->eq('unique_hash', $query->createNamedParameter($uniqueHash)));
		}

		$result = $query->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();

		return (int)$row['attempts'];
	}

	/**
	 * {@inheritDoc}
	 */
	#[\Override]
	public function resetAttempts(
		string $ipSubnet,
		?string $action = null,
		?array $metadata = null,
	): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE_NAME)
			->where($query->expr()->eq('subnet', $query->createNamedParameter($ipSubnet)));

		if ($action !== null) {
			$query->andWhere($query->expr()->eq('action', $query->createNamedParameter($action)));

			if ($metadata !== null) {
				$encoded = AttemptMetadata::encode($metadata);
				if ($encoded === null) {
					return;
				}
				$query->andWhere($query->expr()->eq('metadata', $query->createNamedParameter($encoded)));
			}
		}

		$query->executeStatement();
	}

	/**
	 * {@inheritDoc}
	 */
	#[\Override]
	public function registerAttempt(
		string $ip,
		string $ipSubnet,
		int $timestamp,
		string $action,
		array $metadata = [],
		?string $uniqueHash = null,
	): void {
		$encoded = AttemptMetadata::encode($metadata);
		if ($encoded === null) {
			$this->logger->warning('Recording brute-force attempt without matchable metadata: JSON encoding failed');
		}
		$values = [
			'ip' => $ip,
			'subnet' => $ipSubnet,
			'action' => $action,
			'metadata' => $encoded ?? 'INVALID',
			'unique_hash' => $uniqueHash,
			'occurred' => $timestamp,
		];

		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE_NAME);
		foreach ($values as $column => $value) {
			$qb->setValue($column, $qb->createNamedParameter($value));
		}
		$qb->executeStatement();
	}
}
