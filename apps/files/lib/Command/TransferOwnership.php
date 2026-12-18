<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files\Command;

use OCA\Files\Exception\TransferOwnershipException;
use OCA\Files\Service\OwnershipTransferService;
use OCA\Files_External\Config\ConfigAdapter;
use OCP\Console\Attribute\Argument;
use OCP\Console\Attribute\AsCommand;
use OCP\Console\Attribute\Option;
use OCP\Console\ExitCode;
use OCP\Console\IInput;
use OCP\Console\IOutput;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;

#[AsCommand(
	name: 'files:transfer-ownership',
	description: 'All files and folders are moved to another user - outgoing shares and incoming user file shares (optionally) are moved as well.',
)]
class TransferOwnership {
	public function __construct(
		private IUserManager $userManager,
		private OwnershipTransferService $transferService,
		private IConfig $config,
		private IMountManager $mountManager,
	) {
	}

	public function __invoke(
		IOutput $output,
		IInput $input,
		#[Argument(name: 'source-user', description: 'owner of files which shall be moved')]
		string $sourceUser,
		#[Argument(name: 'destination-user', description: 'user who will be the new owner of the files')]
		string $destinationUser,
		#[Option(description: 'selectively provide the path to transfer. For example --path="folder_name"')]
		string $path = '',
		#[Option(description: 'move data from source user to root directory of destination user, which must be empty')]
		bool $move = false,
		#[Option(name: 'transfer-incoming-shares', description: 'Incoming shares are always transferred now, so this option does not affect the ownership transfer anymore')]
		string|bool $transferIncomingShares = false,
		#[Option(name: 'include-external-storage', description: 'include files on external storages, this will _not_ setup an external storage for the target user, but instead moves all the files from the external storages into the target users home directory')]
		bool $includeExternalStorage = false,
		#[Option(name: 'force-include-external-storage', description: "don't ask for confirmation for transferring external storages")]
		bool $forceIncludeExternalStorage = false,
		#[Option(name: 'use-user-id', description: 'use user ID instead of display name in the transferred folder name')]
		bool $useUserId = false,
		#[Option(name: 'destination-path', description: 'folder of the destination user to put the files in, instead of a new "Transferred from" folder')]
		string $destinationPath = '',
		#[Option(name: 'destination-path-shares', description: 'folder in the home of the destination user to put the shares received by the source user in in case they do not fit in the directory set with --destination-path')]
		string $destinationPathShares = '',
		#[Option(name: 'force-destination-path', description: "don't ask for confirmation when the destination path is outside the home folder of the destination user (ie Team Folders), or before creating the destination folders that do not exist")]
		bool $forceDestinationPath = false,
	): ExitCode {
		/**
		 * Check if source and destination users are same. If they are same then just ignore the transfer.
		 */
		if ($sourceUser === $destinationUser) {
			$output->writeln("<error>Ownership can't be transferred when Source and Destination users are the same user. Please check your input.</error>");
			return ExitCode::Failure;
		}

		$sourceUserObject = $this->userManager->get($sourceUser);
		$destinationUserObject = $this->userManager->get($destinationUser);

		if (!$sourceUserObject instanceof IUser) {
			$output->writeln('<error>Unknown source user ' . $sourceUser . '</error>');
			return ExitCode::Failure;
		}

		if (!$destinationUserObject instanceof IUser) {
			$output->writeln('<error>Unknown destination user ' . $destinationUser . '</error>');
			return ExitCode::Failure;
		}

		if ($destinationPathShares !== '' && $destinationPath === '') {
			$output->writeln('<error>--destination-path-shares can only be used with --destination-path</error>');
			return ExitCode::Failure;
		}

		$createMissingFolders = false;
		if ($destinationPath !== '') {
			if ($move) {
				$output->writeln('<error>--destination-path and --move cannot be used together</error>');
				return ExitCode::Failure;
			}

			try {
				$inHome = $this->transferService->isLocalDestination($destinationUserObject, $destinationPath);
			} catch (TransferOwnershipException $e) {
				$output->writeln('<error>' . $e->getMessage() . '</error>');
				return ExitCode::Failure;
			}
			if ($inHome && $destinationPathShares !== '') {
				$output->writeln('<error>--destination-path-shares can only be used when the destination path is outside the home folder of ' . $destinationUser . '</error>');
				return ExitCode::Failure;
			}

			try {
				$missingFolders = $this->transferService->getMissingFolders($destinationUserObject, $destinationPath, $destinationPathShares !== '' ? $destinationPathShares : null);
			} catch (TransferOwnershipException $e) {
				$output->writeln('<error>' . $e->getMessage() . '</error>');
				return ExitCode::Failure;
			}

			// in case of team folders, we display a notice. ask for confirmation if needed
			if (!$inHome) {
				$output->writeln('<info>' . $destinationPath . '</info> is not in the home folder of ' . $destinationUser . ':');
				$output->writeln('  - shares created by ' . $sourceUser . ' on the transferred files will be owned by ' . $destinationUser . ', and are only kept if ' . $destinationUser . ' is allowed to share there');
				if ($destinationPathShares === '') {
					$output->writeln('  - <comment>shares received by ' . $sourceUser . ' will not be transferred and stay with ' . $sourceUser . '. Use --destination-path-shares to put them in a folder of the home of ' . $destinationUser . '</comment>');
				} else {
					$output->writeln('  - shares received by ' . $sourceUser . ' will be put in <info>' . $destinationPathShares . '</info> in the home folder of ' . $destinationUser);
				}
				$output->writeln('');
				if (!$forceDestinationPath
					&& !$input->confirm('Are you sure you want to transfer the files outside the home folder of ' . $destinationUser . '? (y/N) ', false)) {
					return ExitCode::Failure;
				}
			}

			if ($missingFolders !== []) {
				$output->writeln('These folders do not exist and will be created for ' . $destinationUser . ':');
				foreach ($missingFolders as $folder) {
					$output->writeln('  - <info>' . $folder . '</info>');
				}
				$output->writeln('');
				if (!$forceDestinationPath
					&& !$input->confirm('Are you sure you want to create them? (y/N) ', false)) {
					return ExitCode::Failure;
				}
				$createMissingFolders = true;
			}
		}

		$normalizedPath = ltrim($path, '/');
		if ($includeExternalStorage) {
			$mounts = $this->mountManager->findIn('/' . rtrim($sourceUserObject->getUID() . '/files/' . $normalizedPath, '/'));
			/** @var IMountPoint[] $mounts */
			$mounts = array_filter($mounts, fn ($mount) => $mount->getMountProvider() === ConfigAdapter::class);
			if (count($mounts) > 0) {
				$output->writeln(count($mounts) . ' external storages will be transferred:');
				foreach ($mounts as $mount) {
					$output->writeln('  - <info>' . $mount->getMountPoint() . '</info>');
				}
				$output->writeln('');
				$output->writeln('<comment>Any other users with access to these external storages will lose access to the files.</comment>');
				$output->writeln('');
				if (!$forceIncludeExternalStorage) {
					if (!$input->confirm('Are you sure you want to transfer external storages? (y/N) ', false)) {
						return ExitCode::Failure;
					}
				}
			}
		}

		try {
			$this->transferService->transfer(
				$sourceUserObject,
				$destinationUserObject,
				$normalizedPath,
				$output,
				$move,
				false,
				$includeExternalStorage,
				$useUserId,
				$destinationPath !== '' ? $destinationPath : null,
				$destinationPathShares !== '' ? $destinationPathShares : null,
				$createMissingFolders,
			);
		} catch (TransferOwnershipException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			$exitCode = $e->getCode() !== 0 ? ExitCode::tryFrom($e->getCode()) : null;
			return $exitCode ?? ExitCode::Failure;
		}

		return ExitCode::Success;
	}
}
