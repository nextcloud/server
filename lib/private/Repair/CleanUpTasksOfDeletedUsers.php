<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Repair;

use OC\TaskProcessing\Manager as TaskProcessingManager;
use OC\TextProcessing\Db\TaskMapper as TextProcessingTaskMapper;
use OC\TextToImage\Manager as TextToImageManager;
use OCP\DB\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes the task processing, text processing and text to image tasks of
 * users that no longer exist, together with the files they generated.
 * Rows with allow_cleanup = 0 are never removed by the aging cleanup jobs,
 * so tasks of users deleted before those jobs cleaned up on deletion can
 * otherwise persist indefinitely.
 */
class CleanUpTasksOfDeletedUsers implements IRepairStep {
	private const BATCH_SIZE = 50;

	private const TASK_TABLES = [
		'taskprocessing_tasks',
		'textprocessing_tasks',
		'text2image_tasks',
	];

	public function __construct(
		private IDBConnection $connection,
		private IUserManager $userManager,
		private TaskProcessingManager $taskProcessingManager,
		private TextProcessingTaskMapper $textProcessingTaskMapper,
		private TextToImageManager $textToImageManager,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Clean up AI tasks of deleted users';
	}

	#[\Override]
	public function run(IOutput $output): void {
		$cleanedUsers = 0;
		$processedUserIds = [];
		foreach (self::TASK_TABLES as $table) {
			$offset = 0;
			while (($orphanUserIds = $this->getOrphanUserIds($table, $offset)) !== []) {
				$offset += self::BATCH_SIZE;
				foreach ($orphanUserIds as $userId) {
					if (isset($processedUserIds[$userId])) {
						continue;
					}
					$processedUserIds[$userId] = true;
					$cleanedUsers += (int)$this->deleteUserTasks($userId);
				}
			}
		}
		if ($cleanedUsers > 0) {
			$output->info(sprintf('Cleaned up the AI tasks of %d deleted users.', $cleanedUsers));
		}
	}

	/**
	 * @return list<string> user ids of the current batch that no longer exist
	 */
	private function getOrphanUserIds(string $table, int $offset): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('user_id')
			->from($table)
			->where($qb->expr()->nonEmptyString('user_id'))
			->groupBy('user_id')
			->orderBy('user_id', 'ASC')
			->setMaxResults(self::BATCH_SIZE)
			->setFirstResult($offset);
		$result = $qb->executeQuery();

		$orphanUserIds = [];
		while ($row = $result->fetchAssociative()) {
			if (!$this->userManager->userExists($row['user_id'])) {
				$orphanUserIds[] = $row['user_id'];
			}
		}
		$result->closeCursor();
		return $orphanUserIds;
	}

	/**
	 * @return bool whether the tasks of the user were removed from at least one table
	 */
	private function deleteUserTasks(string $userId): bool {
		$deleted = false;
		try {
			$this->taskProcessingManager->deleteUserTasks($userId);
			$deleted = true;
		} catch (Throwable $e) {
			$this->logger->warning('Could not clean up task processing tasks of deleted user ' . $userId, ['exception' => $e]);
		}
		try {
			$this->textProcessingTaskMapper->deleteByUser($userId);
			$deleted = true;
		} catch (Throwable $e) {
			$this->logger->warning('Could not clean up text processing tasks of deleted user ' . $userId, ['exception' => $e]);
		}
		try {
			$this->textToImageManager->deleteUserTasks($userId);
			$deleted = true;
		} catch (Throwable $e) {
			$this->logger->warning('Could not clean up text to image tasks of deleted user ' . $userId, ['exception' => $e]);
		}
		return $deleted;
	}
}
