<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\Bruteforce\Backend;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

class MemoryCacheBackend implements IBackend {
	private ICache $cache;

	public function __construct(
		ICacheFactory $cacheFactory,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed(self::class);
	}

	private function hash(
		?string $data,
	): ?string {
		if ($data === null) {
			return null;
		}
		return hash('sha1', $data);
	}

	private function decodeAttempt(string $entry): array {
		return explode('#', $entry, 4) + [3 => null];
	}

	private function getExistingAttempts(string $identifier): array {
		$cachedAttempts = $this->cache->get($identifier);
		if ($cachedAttempts === null) {
			return [];
		}

		$cachedAttempts = json_decode($cachedAttempts, true);
		if (\is_array($cachedAttempts)) {
			return $cachedAttempts;
		}

		return [];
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
		$identifier = $this->hash($ipSubnet);
		$actionHash = $this->hash($action);
		$filterMetadata = $action !== null && $metadata !== null;
		$metadataHash = $filterMetadata ? $this->hash(AttemptMetadata::encode($metadata)) : null;
		if ($filterMetadata && $metadataHash === null) {
			return 0;
		}
		$existingAttempts = $this->getExistingAttempts($identifier);

		$count = 0;
		foreach ($existingAttempts as $info) {
			[$occurredTime, $attemptAction, $attemptMetadata, $attemptUniqueHash] = $this->decodeAttempt($info);
			if ($occurredTime > $maxAgeTimestamp
				&& ($action === null || $attemptAction === $actionHash)
				&& (!$filterMetadata || $attemptMetadata === $metadataHash)
				&& ($uniqueHash === null || $attemptUniqueHash === $uniqueHash)) {
				$count++;
			}
		}

		return $count;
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
		$identifier = $this->hash($ipSubnet);
		if ($action === null) {
			$this->cache->remove($identifier);
		} else {
			$actionHash = $this->hash($action);
			$metadataHash = $metadata === null ? null : $this->hash(AttemptMetadata::encode($metadata));
			if ($metadata !== null && $metadataHash === null) {
				return;
			}
			$existingAttempts = $this->getExistingAttempts($identifier);
			$maxAgeTimestamp = $this->timeFactory->getTime() - self::RETENTION_SECONDS;

			foreach ($existingAttempts as $key => $info) {
				[$occurredTime, $attemptAction, $attemptMetadata] = $this->decodeAttempt($info);
				if ($occurredTime < $maxAgeTimestamp
					|| ($attemptAction === $actionHash && ($metadata === null || $attemptMetadata === $metadataHash))) {
					unset($existingAttempts[$key]);
				}
			}

			if (!empty($existingAttempts)) {
				$this->cache->set($identifier, json_encode(array_values($existingAttempts)), self::RETENTION_SECONDS);
			} else {
				$this->cache->remove($identifier);
			}
		}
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
		$identifier = $this->hash($ipSubnet);
		$existingAttempts = $this->getExistingAttempts($identifier);
		$maxAgeTimestamp = $this->timeFactory->getTime() - self::RETENTION_SECONDS;

		// Unset all attempts that are already expired
		foreach ($existingAttempts as $key => $info) {
			[$occurredTime,] = explode('#', $info, 3);
			if ($occurredTime < $maxAgeTimestamp) {
				unset($existingAttempts[$key]);
			}
		}
		$existingAttempts = array_values($existingAttempts);

		// Store the new attempt
		$encoded = AttemptMetadata::encode($metadata);
		if ($encoded === null) {
			$this->logger->warning('Recording brute-force attempt without matchable metadata: JSON encoding failed');
		}
		$entry = $timestamp . '#' . $this->hash($action) . '#' . $this->hash($encoded);
		$existingAttempts[] = $uniqueHash === null ? $entry : $entry . '#' . $uniqueHash;

		$this->cache->set($identifier, json_encode($existingAttempts), self::RETENTION_SECONDS);
	}
}
