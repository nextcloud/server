<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use OC\TaskProcessing\Manager as TaskProcessingManager;
use OC\TextProcessing\Db\TaskMapper as TextProcessingTaskMapper;
use OC\TextToImage\Manager as TextToImageManager;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes the task processing, text processing and text to image tasks of
 * users that no longer exist, together with the files they generated.
 * Rows with allow_cleanup = 0 are never removed by the aging cleanup jobs,
 * so tasks of users deleted before the UserDeletedEvent listener shipped
 * can otherwise persist indefinitely.
 */
class Version36000Date20261209140000 extends SimpleMigrationStep {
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
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$cleanedUsers = 0;
		$processedUserIds = [];
		foreach (self::TASK_TABLES as $table) {
			$lastUserId = '';
			while (($userIds = $this->getUserIdsAfter($table, $lastUserId)) !== []) {
				$lastUserId = $userIds[count($userIds) - 1];
				foreach ($userIds as $userId) {
					if (isset($processedUserIds[$userId])) {
						continue;
					}
					$processedUserIds[$userId] = true;
					if ($this->userManager->userExists($userId)) {
						continue;
					}
					if ($this->deleteUserTasks($userId)) {
						$cleanedUsers++;
					}
				}
			}
		}
		if ($cleanedUsers > 0) {
			$output->info(sprintf('Cleaned up the AI tasks of %d deleted users.', $cleanedUsers));
		}
	}

	/**
	 * @return list<string> user ids greater than $afterUserId, sorted ascending
	 */
	private function getUserIdsAfter(string $table, string $afterUserId): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('user_id')
			->from($table)
			->where($qb->expr()->nonEmptyString('user_id'))
			->andWhere($qb->expr()->gt('user_id', $qb->createNamedParameter($afterUserId)))
			->groupBy('user_id')
			->orderBy('user_id', 'ASC')
			->setMaxResults(self::BATCH_SIZE);
		$result = $qb->executeQuery();

		$userIds = [];
		while ($row = $result->fetchAssociative()) {
			$userIds[] = $row['user_id'];
		}
		$result->closeCursor();
		return $userIds;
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
