<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Sharing\Command;

use Exception;
use NCU\Sharing\Exception\AShareException;
use OC\Core\Command\Base;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class DeleteShare extends SharingBase {
	#[\Override]
	public function configure(): void {
		$this
			->setName('sharing:delete-share')
			->setDescription('Delete a share.')
			->addArgument('id', InputArgument::REQUIRED, 'Share ID');
		parent::configure();
	}

	#[\Override]
	public function execute(InputInterface $input, OutputInterface $output): int {
		/** @var non-empty-string $id */
		$id = $input->getArgument('id');
		$this->applyActor($input);

		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$this->manager->deleteShare($this->accessContext, $share);
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return Base::SUCCESS;
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (AShareException $aShareException) {
			if ($output instanceof ConsoleOutputInterface) {
				$output = $output->getErrorOutput();
			}

			$output->writeln($aShareException->getMessage());
			return Base::FAILURE;
		}
	}
}
