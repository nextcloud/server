<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\BackgroundJob;

use OCA\Files_Trashbin\Db\TrashMetadata;
use OCA\Files_Trashbin\Db\TrashMetadataMapper;
use OCA\Files_Trashbin\Trashbin;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IUserMountCache;
use OCP\IDBConnection;
use OCP\IUserManager;
use Override;

/**
 * Stores the file id of trash bin items whose metadata predates it, one batch
 * per run.
 */
class BackfillFileIds extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly TrashMetadataMapper $metadataMapper,
		private readonly IUserManager $userManager,
		private readonly IUserMountCache $userMountCache,
		private readonly IDBConnection $connection,
		private readonly IJobList $jobList,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{lastId?: ?int} $argument
	 */
	#[Override]
	protected function run($argument): void {
		$lastId = $argument['lastId'] ?? null;
		$count = 0;
		$metadataByUser = [];
		foreach ($this->metadataMapper->findByAfterId(['fileId' => null], $lastId, $this->getBatchSize()) as $metadata) {
			$metadataByUser[$metadata->user][] = $metadata;
			$lastId = $metadata->id;
			$count++;
		}

		foreach ($metadataByUser as $metadataList) {
			$this->backfillForUser($metadataList[0]->user, $metadataList);
		}

		if ($count === $this->getBatchSize()) {
			$this->jobList->add(self::class, ['lastId' => $lastId]);
		}
	}

	protected function getBatchSize(): int {
		return 1000;
	}

	/**
	 * @param list<TrashMetadata> $metadataList
	 */
	private function backfillForUser(string $uid, array $metadataList): void {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return;
		}
		$homeMount = $this->userMountCache->getMountAtPath($user, '/' . $uid . '/');
		if ($homeMount === null) {
			return;
		}

		$metadataByPathHash = [];
		foreach ($metadataList as $metadata) {
			$path = 'files_trashbin/files/' . Trashbin::getTrashFilename($metadata->name, $metadata->getTimestamp());
			$metadataByPathHash[md5($path)] = $metadata;
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('fileid', 'path_hash')
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter($homeMount->getStorageId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->in('path_hash', $query->createNamedParameter(array_keys($metadataByPathHash), IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $query->executeQuery();
		while ($row = $result->fetchAssociative()) {
			$metadata = $metadataByPathHash[$row['path_hash']];
			$metadata->fileId = (int)$row['fileid'];
			$this->metadataMapper->update($metadata);
		}
		$result->closeCursor();
	}
}
