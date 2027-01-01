<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Command\FilesMetadata;

use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\User\Exceptions\UserNotFoundException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Get extends Command {
	public function __construct(
		private IRootFolder $rootFolder,
		private IFilesMetadataManager $filesMetadataManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('metadata:get')
			->setDescription('get stored metadata about a file, by its id')
			->addArgument(
				'fileId',
				InputArgument::REQUIRED,
				'id of the file document'
			)
			->addArgument(
				'userId',
				InputArgument::OPTIONAL,
				'file owner, required to refresh metadata'
			)
			->addOption(
				'as-array',
				'',
				InputOption::VALUE_NONE,
				'display metadata as a simple key=>value array'
			)
			->addOption(
				'refresh',
				'',
				InputOption::VALUE_NONE,
				'refresh metadata'
			)
			->addOption(
				'reset',
				'',
				InputOption::VALUE_NONE,
				'refresh metadata from scratch'
			);
	}

	/**
	 * @throws NotPermittedException
	 * @throws FilesMetadataNotFoundException
	 * @throws UserNotFoundException
	 * @throws NotFoundException
	 */
	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$fileId = (int)$input->getArgument('fileId');
		$userId = $input->getArgument('userId');

		if ($input->getOption('refresh') && $userId === null) {
			throw new \InvalidArgumentException('The user id is required to refresh metadata');
		}

		if ($input->getOption('reset')) {
			$this->filesMetadataManager->deleteMetadata($fileId);
			if (!$input->getOption('refresh')) {
				return self::SUCCESS;
			}
		}

		if ($userId === null) {
			$metadata = $this->filesMetadataManager->getMetadata($fileId);
		} else {
			$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
			if (!$node) {
				throw new NotFoundException('File ' . $fileId . ' not found for user ' . $userId);
			}

			if ($input->getOption('refresh')) {
				$metadata = $this->filesMetadataManager->refreshMetadata(
					$node,
					IFilesMetadataManager::PROCESS_LIVE | IFilesMetadataManager::PROCESS_BACKGROUND
				);
			} else {
				$metadata = $this->filesMetadataManager->getMetadataForNode($node);
			}
		}

		if ($input->getOption('as-array')) {
			$output->writeln(json_encode($metadata->asArray(), JSON_PRETTY_PRINT));
		} else {
			$output->writeln(json_encode($metadata, JSON_PRETTY_PRINT));
		}

		return self::SUCCESS;
	}
}
