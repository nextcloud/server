<?php

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud GmbH.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Trashbin\Command;

use OC\Core\Command\Base;
use OC\Files\SetupManager;
use OCA\Files_Trashbin\Expiration;
use OCA\Files_Trashbin\Trashbin;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ExpireTrash extends Base {

	public function __construct(
		private readonly ?IUserManager $userManager,
		private readonly ?Expiration $expiration,
		private readonly SetupManager $setupManager,
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
		private readonly Trashbin $trashbin,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		parent::configure();
		$this
			->setName('trashbin:expire')
			->setDescription('Delete expired files from the trashbin')
			->setHelp('Deletes expired files from the trashbin according to the configured retention and space policy.')
			->addArgument(
				'user_id',
				InputArgument::OPTIONAL | InputArgument::IS_ARRAY,
				'Limit processing to the given user ID(s); if no user ID is given, all users are processed'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$minAge = $this->expiration->getMinAgeAsTimestamp();
		$maxAge = $this->expiration->getMaxAgeAsTimestamp();
		// Both minAge and maxAge resolve to `false` only when
		// Expiration::isEnabled() is false, i.e. the retention policy is "disabled".
		if ($minAge === false && $maxAge === false) {
			$output->writeln(
				'Trash bin expiration is disabled (trashbin_retention_obligation is set to "disabled"). '
				. 'No files or folders will be automatically expired by this command.'
			);
			return 0;
		}

		$userIds = $input->getArgument('user_id');
		if (!empty($userIds)) {
			foreach ($userIds as $userId) {
				$user = $this->userManager->get($userId);
				if ($user) {
					$output->writeln("Remove deleted files of <info>$userId</info>");
					$this->expireTrashForUser($user, $output);
				} else {
					$output->writeln("<error>Unknown user $userId</error>");
					return 1;
				}
			}
		} else {
			$p = new ProgressBar($output);
			$p->start();

			$users = $this->userManager->getSeenUsers();
			foreach ($users as $user) {
				$p->advance();
				$this->expireTrashForUser($user, $output);
			}
			$p->finish();
			$output->writeln('');
		}
		return 0;
	}

	private function expireTrashForUser(IUser $user, OutputInterface $output): void {
		try {
			$trashRoot = $this->getTrashRoot($user);
			if ($trashRoot === null) {
				$output->writeln('No trashbin found for user <info>' . $user->getUID() . '</info>, skipping', OutputInterface::VERBOSITY_VERBOSE);
				return;
			}
			$this->trashbin->expire($trashRoot, $user);
		} catch (\Throwable $e) {
			$output->writeln('<error>Error while expiring trashbin for user ' . $user->getUID() . '</error>');
			$this->logger->error('Error while expiring trashbin for user ' . $user->getUID(), ['exception' => $e]);
		} finally {
			$this->setupManager->tearDown();
		}
	}

	private function getTrashRoot(IUser $user): ?Folder {
		$this->setupManager->setupForUser($user);

		try {
			$folder = $this->rootFolder->getUserFolder($user->getUID())->getParent()->get('files_trashbin');
		} catch (NotFoundException) {
			return null;
		}
		if (!$folder instanceof Folder) {
			throw new \LogicException("Didn't expect files_trashbin to be a file instead of a folder");
		}
		return $folder;
	}
}
