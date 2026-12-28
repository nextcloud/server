<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\SpeechToText;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IUserManager;
use OCP\PreConditionNotMetException;
use OCP\SpeechToText\Events\TranscriptionFailedEvent;
use OCP\SpeechToText\Events\TranscriptionSuccessfulEvent;
use OCP\SpeechToText\ISpeechToTextManager;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;

class TranscriptionJob extends QueuedJob {
	public function __construct(
		ITimeFactory $timeFactory,
		private ISpeechToTextManager $speechToTextManager,
		private IEventDispatcher $eventDispatcher,
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
		private ISetupManager $setupManager,
		private IUserManager $userManager,
	) {
		parent::__construct($timeFactory);
		$this->setAllowParallelRuns(false);
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	protected function run($argument) {
		$fileId = $argument['fileId'];
		$owner = $argument['owner'];
		$userId = $argument['userId'];
		$appId = $argument['appId'];
		$file = null;
		try {
			$ownerUser = $this->userManager->get($owner);
			if ($ownerUser !== null) {
				$this->setupManager->setupForUser($ownerUser);
			}
			$userFolder = $this->rootFolder->getUserFolder($owner);
			$file = $userFolder->getFirstNodeById($fileId);
			if (!($file instanceof File)) {
				$this->logger->warning('Transcription of file ' . $fileId . ' failed. The file could not be found');
				$this->eventDispatcher->dispatchTyped(
					new TranscriptionFailedEvent(
						$fileId,
						null,
						'File not found',
						$userId,
						$appId,
					)
				);
				return;
			}
			$result = $this->speechToTextManager->transcribeFile($file, $userId, $appId);
			$this->eventDispatcher->dispatchTyped(
				new TranscriptionSuccessfulEvent(
					$fileId,
					$file,
					$result,
					$userId,
					$appId,
				)
			);
		} catch (PreConditionNotMetException|\RuntimeException|\InvalidArgumentException|NotFoundException|NotPermittedException|UserNotFoundException $e) {
			$this->logger->warning('Transcription of file ' . $fileId . ' failed', ['exception' => $e]);
			$this->eventDispatcher->dispatchTyped(
				new TranscriptionFailedEvent(
					$fileId,
					$file,
					$e->getMessage(),
					$userId,
					$appId,
				)
			);
		}
	}
}
