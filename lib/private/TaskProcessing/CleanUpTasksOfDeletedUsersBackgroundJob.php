<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\TaskProcessing;

use OC\TextProcessing\Db\TaskMapper as TextProcessingTaskMapper;
use OC\TextToImage\Manager as TextToImageManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\IDBConnection;
use OCP\IUserManager;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes the task processing, text processing and text to image tasks of
 * users that no longer exist, together with the files they generated.
 * Rows with allow_cleanup = 0 are never removed by the aging cleanup jobs,
 * so tasks of users deleted before the UserDeletedEvent listener shipped
 * can otherwise persist indefinitely.
 *
 * Queued by a migration but run in a regular background job context, so the
 * user backends are loaded when checking whether a user still exists.
 */
class CleanUpTasksOfDeletedUsersBackgroundJob extends QueuedJob {
	private const BATCH_SIZE = 50;

	private const TASK_TABLES = [
		'taskprocessing_tasks',
		'textprocessing_tasks',
		'text2image_tasks',
	];

	public function __construct(
		ITimeFactory $timeFactory,
		private IDBConnection $connection,
		private IUserManager $userManager,
		private Manager $taskProcessingManager,
		private TextProcessingTaskMapper $textProcessingTaskMapper,
		private TextToImageManager $textToImageManager,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($timeFactory);
	}

	#[Override]
	protected function run($argument): void {
		try {
			$this->cleanUpOrphanUsers();
		} catch (Throwable $e) {
			// An unreliable existence check must never lead to deletion: the
			// user backends can be unavailable, e.g. when an LDAP server is
			// down. Queued jobs are removed from the job list before they run,
			// so the job is re-added explicitly to retry later.
			$this->logger->warning('Failed to clean up the tasks of deleted users, the job will be run again', ['exception' => $e]);
			$this->jobList->add(self::class);
		}
	}

	private function cleanUpOrphanUsers(): void {
		$processedUserIds = [];
		foreach (self::TASK_TABLES as $table) {
			$lastUserId = null;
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
					$this->deleteUserTasks($userId);
				}
			}
		}
	}

	/**
	 * @return list<string> user ids greater than $afterUserId, sorted ascending,
	 *                      or all user ids when $afterUserId is null
	 */
	private function getUserIdsAfter(string $table, ?string $afterUserId): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('user_id')
			->from($table)
			->where($qb->expr()->nonEmptyString('user_id'));
		if ($afterUserId !== null) {
			// No empty string lower bound: an empty string is NULL on Oracle
			$qb->andWhere($qb->expr()->gt('user_id', $qb->createNamedParameter($afterUserId)));
		}
		$qb->groupBy('user_id')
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

	private function deleteUserTasks(string $userId): void {
		try {
			$this->taskProcessingManager->deleteUserTasks($userId);
		} catch (Throwable $e) {
			$this->logger->warning('Could not clean up task processing tasks of deleted user ' . $userId, ['exception' => $e]);
		}
		try {
			$this->textProcessingTaskMapper->deleteByUser($userId);
		} catch (Throwable $e) {
			$this->logger->warning('Could not clean up text processing tasks of deleted user ' . $userId, ['exception' => $e]);
		}
		try {
			$this->textToImageManager->deleteUserTasks($userId);
		} catch (Throwable $e) {
			$this->logger->warning('Could not clean up text to image tasks of deleted user ' . $userId, ['exception' => $e]);
		}
	}
}
