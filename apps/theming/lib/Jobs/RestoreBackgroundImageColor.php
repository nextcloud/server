<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Jobs;

use OCA\Theming\AppInfo\Application;
use OCA\Theming\Service\BackgroundService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class RestoreBackgroundImageColor extends QueuedJob {

	public const STAGE_PREPARE = 'prepare';
	public const STAGE_EXECUTE = 'execute';
	// seconds until a failed preparation is tried again
	private const RETRY_DELAY = 3600;
	// will be saved in appdata/theming/global/
	protected const STATE_FILE_NAME = '30_background_image_color_restoration.json';

	public function __construct(
		ITimeFactory $time,
		private IConfig $config,
		private IAppData $appData,
		private IJobList $jobList,
		private IDBConnection $dbc,
		private LoggerInterface $logger,
		private BackgroundService $service,
	) {
		parent::__construct($time);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		if (!is_array($argument) || !isset($argument['stage'])) {
			throw new \Exception('Job ' . self::class . ' called with wrong argument');
		}

		switch ($argument['stage']) {
			case self::STAGE_PREPARE:
				$this->runPreparation();
				break;
			case self::STAGE_EXECUTE:
				$this->runMigration();
				break;
			default:
				break;
		}
	}

	protected function runPreparation(): void {
		try {
			$qb = $this->dbc->getQueryBuilder();

			// Get those users, that have a background_image set, but no background_color.
			$result = $qb->select('a.userid', 'a.configvalue')
				->from('preferences', 'a')
				->leftJoin('a', 'preferences', 'b', $qb->expr()->andX(
					$qb->expr()->eq('a.userid', 'b.userid'),
					$qb->expr()->eq('b.appid', $qb->createNamedParameter(Application::APP_ID)),
					$qb->expr()->eq('b.configkey', $qb->createNamedParameter('background_color')),
				))
				->where($qb->expr()->eq('a.appid', $qb->createNamedParameter(Application::APP_ID)))
				->andWhere($qb->expr()->eq('a.configkey', $qb->createNamedParameter('background_image')))
				->andWhere($qb->expr()->isNull('b.userid'))
				->executeQuery();

			$userIds = [];
			while ($row = $result->fetchAssociative()) {
				// Filtered here instead of in the query, because Oracle can't convert a CLOB longer than 4000 bytes to a string
				if ($row['configvalue'] !== BackgroundService::BACKGROUND_DEFAULT) {
					$userIds[] = $row['userid'];
				}
			}
			$result->closeCursor();
			$this->logger->info('Prepare to restore background information for {users} users', ['users' => count($userIds)]);
			$this->storeUserIdsToProcess($userIds);
		} catch (\Throwable $t) {
			$this->jobList->scheduleAfter(self::class, $this->time->getTime() + self::RETRY_DELAY, ['stage' => self::STAGE_PREPARE]);
			throw $t;
		}
		$this->jobList->add(self::class, ['stage' => self::STAGE_EXECUTE]);
	}

	/**
	 * @throws NotPermittedException
	 * @throws NotFoundException
	 */
	protected function runMigration(): void {
		$allUserIds = $this->readUserIdsToProcess();
		$notSoFastMode = count($allUserIds) > 1000;

		$userIds = array_slice($allUserIds, 0, 1000);
		foreach ($userIds as $userId) {
			try {
				$this->restoreBackgroundColor($userId);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not restore the background color of {user}', [
					'app' => Application::APP_ID,
					'user' => $userId,
					'exception' => $e,
				]);
			}
		}

		if ($notSoFastMode) {
			$remainingUserIds = array_slice($allUserIds, 1000);
			$this->storeUserIdsToProcess($remainingUserIds);
			$this->jobList->add(self::class, ['stage' => self::STAGE_EXECUTE]);
		} else {
			$this->deleteStateFile();
		}
	}

	private function restoreBackgroundColor(string $userId): void {
		$backgroundColor = $this->config->getUserValue($userId, Application::APP_ID, 'background_color');
		if ($backgroundColor !== '') {
			return;
		}

		$background = $this->config->getUserValue($userId, Application::APP_ID, 'background_image');
		switch ($background) {
			case BackgroundService::BACKGROUND_DEFAULT:
				$this->service->setDefaultBackground($userId);
				break;
			case BackgroundService::BACKGROUND_COLOR:
				break;
			case BackgroundService::BACKGROUND_CUSTOM:
				$this->service->recalculateMeanColor($userId);
				break;
			default:
				// shipped backgrounds
				// do not alter primary color
				if (isset(BackgroundService::SHIPPED_BACKGROUNDS[$background])) {
					$this->config->setUserValue($userId, Application::APP_ID, 'background_color', BackgroundService::SHIPPED_BACKGROUNDS[$background]['background_color']);
				} else {
					$primary = $this->config->getUserValue($userId, Application::APP_ID, 'primary_color');
					$this->service->setDefaultBackground($userId);
					// Restore primary
					if ($primary !== '') {
						$this->config->setUserValue($userId, Application::APP_ID, 'primary_color', $primary);
					}
				}
		}
	}

	/**
	 * @throws NotPermittedException
	 * @throws NotFoundException
	 */
	protected function readUserIdsToProcess(): array {
		$globalFolder = $this->appData->getFolder('global');
		if ($globalFolder->fileExists(self::STATE_FILE_NAME)) {
			$file = $globalFolder->getFile(self::STATE_FILE_NAME);
			try {
				$userIds = \json_decode($file->getContent(), true);
			} catch (NotFoundException $e) {
				$userIds = [];
			}
			if ($userIds === null) {
				$userIds = [];
			}
		} else {
			$userIds = [];
		}
		return $userIds;
	}

	/**
	 * @throws NotFoundException
	 */
	protected function storeUserIdsToProcess(array $userIds): void {
		$storableUserIds = \json_encode($userIds);
		$globalFolder = $this->appData->getFolder('global');
		try {
			if ($globalFolder->fileExists(self::STATE_FILE_NAME)) {
				$file = $globalFolder->getFile(self::STATE_FILE_NAME);
			} else {
				$file = $globalFolder->newFile(self::STATE_FILE_NAME);
			}
			$file->putContent($storableUserIds);
		} catch (NotFoundException $e) {
		} catch (NotPermittedException $e) {
			$this->logger->warning('Lacking permissions to create {file}',
				[
					'app' => 'theming',
					'file' => self::STATE_FILE_NAME,
					'exception' => $e,
				]
			);
		}
	}

	/**
	 * @throws NotFoundException
	 */
	protected function deleteStateFile(): void {
		$globalFolder = $this->appData->getFolder('global');
		if ($globalFolder->fileExists(self::STATE_FILE_NAME)) {
			$file = $globalFolder->getFile(self::STATE_FILE_NAME);
			try {
				$file->delete();
			} catch (NotPermittedException $e) {
				$this->logger->info('Could not delete {file} due to permissions. It is safe to delete manually inside data -> appdata -> theming -> global.',
					[
						'app' => 'theming',
						'file' => $file->getName(),
						'exception' => $e,
					]
				);
			}
		}
	}
}
