<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\BackgroundJob;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OCA\Files\AppInfo\Application;
use OCA\Files\ConfigLexicon;
use OCA\Files\Service\ObjectStoreStorageResolver;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Remove the cache entries of object store uploads that were interrupted before the object was written
 *
 * A new file on an object store gets its `.part` cache entry before its object is written, as the
 * object name needs the file id. If the PHP process ends during the upload, the entry stays behind.
 */
class CleanupStalePartFiles extends TimedJob {
	public const BATCH_SIZE = 1000;
	public const DEFAULT_AGE = 86400;

	public function __construct(
		ITimeFactory $time,
		private readonly IDBConnection $connection,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly IMimeTypeLoader $mimeTypeLoader,
		private readonly PrimaryObjectStoreConfig $objectStoreConfig,
		private readonly ObjectStoreStorageResolver $storageResolver,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 60 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		if (!$this->objectStoreConfig->hasObjectStore()) {
			return;
		}

		$lastFileId = $this->appConfig->getValueInt(Application::APP_ID, ConfigLexicon::STALE_PART_FILES_LAST_FILEID, lazy: true);
		$rows = $this->getCandidates($lastFileId);
		$storageIds = $this->getStorageIds(array_unique(array_column($rows, 'storage')));

		/** @var array<string, ?ObjectStoreStorage> $storages */
		$storages = [];
		$interrupted = false;
		foreach ($rows as $row) {
			$storageId = $storageIds[$row['storage']] ?? null;
			if ($storageId !== null && str_starts_with($storageId, 'object::')) {
				try {
					if (!array_key_exists($storageId, $storages)) {
						$storages[$storageId] = $this->storageResolver->getStorage($storageId);
					}
					$storage = $storages[$storageId];
					if ($storage !== null) {
						$this->cleanup($storage, (int)$row['fileid'], (string)$row['path']);
					}
				} catch (\Exception $e) {
					// Store unreachable or misconfigured: retry this entry on the next run
					$this->logger->warning('Could not check the object of stale part file {fileid} on {storage}, trying again on the next run', [
						'fileid' => $row['fileid'],
						'storage' => $storageId,
						'exception' => $e,
					]);
					$interrupted = true;
					break;
				}
			}
			$lastFileId = (int)$row['fileid'];
		}

		// Start over once we reached the end of the table
		if (!$interrupted && count($rows) < static::BATCH_SIZE) {
			$lastFileId = 0;
		}
		$this->appConfig->setValueInt(Application::APP_ID, ConfigLexicon::STALE_PART_FILES_LAST_FILEID, $lastFileId, lazy: true);
	}

	private function getCandidates(int $lastFileId): array {
		$maxAge = $this->config->getSystemValueInt('objectstore.stale_part_files_age', self::DEFAULT_AGE);
		$threshold = $this->time->getTime() - $maxAge;

		$qb = $this->connection->getQueryBuilder();
		$qb->select('fileid', 'storage', 'path')
			->from('filecache')
			->where($qb->expr()->gt('fileid', $qb->createNamedParameter($lastFileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->like('name', $qb->createNamedParameter('%' . $this->connection->escapeLikeParameter('.part'))))
			->andWhere($qb->expr()->neq('mimetype', $qb->createNamedParameter($this->mimeTypeLoader->getId('httpd/unix-directory'), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('storage_mtime', $qb->createNamedParameter($threshold, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('mtime', $qb->createNamedParameter($threshold, IQueryBuilder::PARAM_INT)))
			->orderBy('fileid')
			->setMaxResults(static::BATCH_SIZE)
			->runAcrossAllShards();

		$result = $qb->executeQuery();
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Look the storages up separately: a sharded file cache can't be joined
	 *
	 * @param array<int|string> $numericIds
	 * @return array<int|string, string>
	 */
	private function getStorageIds(array $numericIds): array {
		if ($numericIds === []) {
			return [];
		}

		$qb = $this->connection->getQueryBuilder();
		$qb->select('numeric_id', 'id')
			->from('storages')
			->where($qb->expr()->in('numeric_id', $qb->createNamedParameter($numericIds, IQueryBuilder::PARAM_INT_ARRAY)));

		$result = $qb->executeQuery();
		$storageIds = [];
		while ($row = $result->fetchAssociative()) {
			$storageIds[$row['numeric_id']] = $row['id'];
		}
		$result->closeCursor();
		return $storageIds;
	}

	private function cleanup(ObjectStoreStorage $storage, int $fileId, string $path): void {
		if ($storage->getObjectStore()->objectExists($storage->getURN($fileId))) {
			// The object was written but the entry never got its final name, someone needs to look at it
			$this->logger->warning('Stale part file {fileid} on {storage} has an object, keeping it: {path}', [
				'fileid' => $fileId,
				'storage' => $storage->getId(),
				'path' => $path,
			]);
			return;
		}

		$storage->getCache()->remove($path);
		$this->logger->info('Removed stale part file {fileid} without object from {storage}: {path}', [
			'fileid' => $fileId,
			'storage' => $storage->getId(),
			'path' => $path,
		]);
	}
}
