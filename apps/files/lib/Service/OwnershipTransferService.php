<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use Closure;
use Exception;
use OC\Console\NullOutput;
use OC\Files\Filesystem;
use OC\Files\View;
use OCA\Encryption\Util;
use OCA\Files\Exception\TransferOwnershipException;
use OCA\Files_External\Config\ConfigAdapter;
use OCA\GroupFolders\Mount\GroupMountPoint;
use OCP\Console\IOutput;
use OCP\Console\Verbosity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IHomeMountProvider;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\FileInfo;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IShareOwnerlessMount;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use OCP\Share\Events\ShareTransferredEvent;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;
use function array_merge;
use function basename;
use function count;
use function date;
use function is_dir;
use function rtrim;

class OwnershipTransferService {

	public function __construct(
		private IEncryptionManager $encryptionManager,
		private IShareManager $shareManager,
		private IMountManager $mountManager,
		private IUserMountCache $userMountCache,
		private IUserManager $userManager,
		private IFactory $l10nFactory,
		private IRootFolder $rootFolder,
		private IEventDispatcher $eventDispatcher,
		private IDBConnection $connection,
		private ISetupManager $setupManager,
	) {
	}

	/**
	 * @param IUser $sourceUser
	 * @param IUser $destinationUser
	 * @param string $path
	 *
	 * @param IOutput|null $output
	 * @param bool $move
	 * @param string|null $destinationPath folder of the destination user to put the files in,
	 *                                     instead of a new "Transferred from" folder
	 * @param string|null $incomingSharesPath folder in the home of the destination user to put the incoming shares in,
	 *                                        when the destination path is outside their home. Without it, the
	 *                                        incoming shares are not transferred in that case
	 * @param bool $createMissingFolders whether to create the destination path and the incoming shares path if they do not exist
	 * @throws TransferOwnershipException
	 * @throws UserNotFoundException
	 */
	public function transfer(
		IUser $sourceUser,
		IUser $destinationUser,
		string $path,
		?IOutput $output = null,
		bool $move = false,
		bool $firstLogin = false,
		bool $includeExternalStorage = false,
		bool $useUserId = false,
		?string $destinationPath = null,
		?string $incomingSharesPath = null,
		bool $createMissingFolders = false,
	): void {
		$output = $output ?? new NullOutput();
		$sourceUid = $sourceUser->getUID();
		$destinationUid = $destinationUser->getUID();
		$sourcePath = rtrim($sourceUid . '/files/' . $path, '/');

		// If encryption is on we have to ensure the user has logged in before and that all encryption modules are ready
		if (($this->encryptionManager->isEnabled() && $destinationUser->getLastLogin() === 0)
			|| !$this->encryptionManager->isReadyForUser($destinationUid)) {
			throw new TransferOwnershipException('The target user is not ready to accept files. The user has at least to have logged in once.', 2);
		}

		// setup filesystem
		// Requesting the user folder will set it up if the user hasn't logged in before
		// We need a full filesystem setup before as otherwise we will just return
		// a lazy root folder which does not create the destination users folder
		$this->setupManager->setupForUser($sourceUser);
		$this->setupManager->setupForUser($destinationUser);
		$this->rootFolder->getUserFolder($sourceUser->getUID());
		$this->rootFolder->getUserFolder($destinationUser->getUID());
		Filesystem::initMountPoints($sourceUid);
		Filesystem::initMountPoints($destinationUid);

		$view = new View();

		if ($destinationPath !== null) {
			if ($move) {
				throw new TransferOwnershipException('A destination path cannot be used when moving to the root of the destination user', 1);
			}
			$finalTarget = $this->getDestinationFolder($destinationUid, $destinationPath, $view);
		} elseif ($move) {
			$finalTarget = "$destinationUid/files/";
		} else {
			$l = $this->l10nFactory->get('files', $this->l10nFactory->getUserLanguage($destinationUser));
			$date = date('Y-m-d H-i-s');

			if ($useUserId) {
				$cleanUserName = $sourceUid;
			} else {
				$cleanUserName = $this->sanitizeFolderName($sourceUser->getDisplayName());
				if ($cleanUserName === '') {
					$cleanUserName = $sourceUid;
				}
			}

			$finalTarget = "$destinationUid/files/" . $this->sanitizeFolderName($l->t('Transferred from %1$s on %2$s', [$cleanUserName, $date]));
			try {
				$view->verifyPath(dirname($finalTarget), basename($finalTarget));
			} catch (InvalidPathException $e) {
				$finalTarget = "$destinationUid/files/" . $this->sanitizeFolderName($l->t('Transferred from %1$s on %2$s', [$sourceUid, $date]));
			}
		}

		if (!($view->is_dir($sourcePath) || $view->is_file($sourcePath))) {
			throw new TransferOwnershipException("Unknown path provided: $path", 1);
		}

		if ($move && !$view->is_dir($finalTarget)) {
			// Initialize storage
			$this->setupManager->setupForUser($destinationUser);
		}

		if ($move && !$firstLogin && count($view->getDirectoryContent($finalTarget)) > 0) {
			throw new TransferOwnershipException('Destination path does not exists or is not empty', 1);
		}

		if ($incomingSharesPath !== null && $destinationPath === null) {
			throw new TransferOwnershipException('An incoming shares path can only be used with a destination path', 1);
		}

		// share target of the folder to put the incoming shares in, null to keep their location relative to the transferred files
		$incomingSharesTarget = null;
		$incomingSharesFolder = null;
		$transferIncomingShares = true;
		if ($destinationPath !== null) {
			if (!$this->isHomeMount($view->getMount($finalTarget), $destinationUid)) {
				if ($incomingSharesPath === null) {
					$transferIncomingShares = false;
				} else {
					$incomingSharesFolder = $this->getIncomingSharesFolder($destinationUid, $incomingSharesPath, $view);
					$incomingSharesTarget = substr($incomingSharesFolder, strlen("$destinationUid/files"));
				}
			} elseif ($incomingSharesPath !== null) {
				throw new TransferOwnershipException('An incoming shares path can only be used when the destination path is outside the home folder of the destination user', 1);
			}

			if ($sourcePath === "$sourceUid/files") {
				$transferredNames = array_map(static fn (FileInfo $entry): string => $entry->getName(), $this->getHomeRootEntries($view, $sourceUid, $includeExternalStorage));
			} else {
				$transferredNames = [basename($sourcePath)];
			}

			foreach ($transferredNames as $name) {
				if ($view->file_exists("$finalTarget/$name")) {
					throw new TransferOwnershipException("Destination path already contains \"$name\"", 1);
				}
			}

			// create folders if needed and allowed
			if ($createMissingFolders) {
				$this->createFolder($view, $finalTarget);
				if ($incomingSharesFolder !== null) {
					$this->createFolder($view, $incomingSharesFolder);
				}
			} elseif (!$view->is_dir($finalTarget)) {
				throw new TransferOwnershipException("Destination path does not exist: $destinationPath", 1);
			} elseif ($incomingSharesFolder !== null && !$view->is_dir($incomingSharesFolder)) {
				throw new TransferOwnershipException("Incoming shares path does not exist: $incomingSharesPath", 1);
			}
		}

		// analyse source folder
		$this->analyse(
			$sourceUid,
			$destinationPath !== null ? $finalTarget : "$destinationUid/files/",
			$sourcePath,
			$view,
			$output
		);

		// collect all the shares
		$shares = $this->collectUsersShares(
			$sourceUid,
			$output,
			$view,
			$sourcePath
		);

		$sourceSize = $view->getFileInfo($sourcePath)->getSize();
		$targetInfoBefore = $view->getFileInfo($finalTarget);
		$targetSizeBefore = $targetInfoBefore !== false ? $targetInfoBefore->getSize() : 0;

		// transfer the files
		$this->transferFiles(
			$sourceUid,
			$sourcePath,
			$finalTarget,
			$view,
			$output,
			$includeExternalStorage,
			$destinationPath !== null,
		);
		$sizeDifference = $sourceSize - ($view->getFileInfo($finalTarget)->getSize() - $targetSizeBefore);

		// Files in Team folders are not transferred, so their size needs to be subtracted to avoid warnings about size differences
		$mounts = Server::get(IMountManager::class)->getAll();
		foreach ($mounts as $mount) {
			if (!$mount instanceof GroupMountPoint || !str_starts_with($mount->getMountPoint(), '/' . $sourcePath . '/')) {
				continue;
			}

			$storage = $mount->getStorage();
			if ($storage === null) {
				$output->writeln('Failed to get storage for mount: ' . $mount->getMountPoint());
				continue;
			}

			$rootCacheEntry = $storage->getCache()->get('');
			if ($rootCacheEntry === false) {
				$output->writeln('Failed to get root cache entry for storage: ' . $mount->getMountPoint());
				continue;
			}

			$sizeDifference -= $rootCacheEntry->getSize();
		}

		// transfer the incoming shares
		if ($transferIncomingShares) {
			$sourceShares = $this->collectIncomingShares(
				$sourceUid,
				$output,
				$sourcePath,
			);
			$destinationShares = $this->collectIncomingShares(
				$destinationUid,
				$output,
				null,
			);
			$this->transferIncomingShares(
				$sourceUid,
				$destinationUid,
				$sourceShares,
				$destinationShares,
				$output,
				$path,
				$finalTarget,
				$move,
				$incomingSharesTarget,
			);
		} else {
			$output->writeln("<comment>Incoming shares of $sourceUid are not transferred, as the destination path is outside the home folder of $destinationUid</comment>");
		}

		$targetLocation = $sourcePath === "$sourceUid/files" ? $finalTarget : $finalTarget . '/' . basename($sourcePath);
		// restore the shares
		$this->restoreShares(
			$sourceUid,
			$destinationUid,
			$targetLocation,
			$shares,
			$output
		);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Ownership of "%s" was transferred from user "%s" to user "%s" into "%s"',
			[
				'path' => $path,
				'sourceUser' => $sourceUid,
				'targetUser' => $destinationUid,
				'targetPath' => $finalTarget,
				'move' => $move,
			],
			false,
			'files.ownership.transferred',
		));
		if ($sizeDifference !== 0) {
			$output->writeln("Transferred folder have a size difference of: $sizeDifference Bytes which means the transfer may be incomplete. Please check the logs if there was any issue during the transfer operation.");
		}
	}

	private function sanitizeFolderName(string $name): string {
		// Remove some characters which are prone to cause errors
		$name = str_replace(['\\', '/', ':', '.', '?', '#', '\'', '"'], '-', $name);
		// Replace multiple dashes with one dash
		return preg_replace('/-{2,}/s', '-', $name);
	}

	/**
	 * Whether the destination path is - or will be - in the home folder of the destination user,
	 * rather than in a storage where files have no owner (ie Team Folders)
	 *
	 * @throws TransferOwnershipException if the destination path is not a valid destination folder
	 */
	public function isLocalDestination(IUser $destinationUser, string $destinationPath): bool {
		$this->setupManager->setupForUser($destinationUser);
		$view = new View();
		$folder = $this->getDestinationFolder($destinationUser->getUID(), $destinationPath, $view);
		return $this->isHomeMount($view->getMount($folder), $destinationUser->getUID());
	}

	/**
	 * Return the list of missing folders that needs to be created in
	 * case they are missing once both are validated.
	 *
	 * List can contain the destination path and the incoming shares path
	 *
	 * @return list<string>
	 * @throws TransferOwnershipException if one of the paths is not a valid folder, existing or to create
	 */
	public function getMissingFolders(IUser $destinationUser, string $destinationPath, ?string $incomingSharesPath = null): array {
		$this->setupManager->setupForUser($destinationUser);
		$view = new View();
		$missingFolders = [];
		if (!$view->is_dir($this->getDestinationFolder($destinationUser->getUID(), $destinationPath, $view))) {
			$missingFolders[] = $destinationPath;
		}
		if ($incomingSharesPath !== null
			&& !$view->is_dir($this->getIncomingSharesFolder($destinationUser->getUID(), $incomingSharesPath, $view))) {
			$missingFolders[] = $incomingSharesPath;
		}
		return $missingFolders;
	}

	/**
	 * Resolves and validates the folder to transfer the files into.
	 *
	 * The folder may not exist yet, in which case its closest existing parent is checked,
	 * as the folder is created there. The folder must:
	 * - be a valid path, and be or be created in a folder,
	 * - be in the home of the destination user, or in a storage where files have no owner, such as a team folder,
	 * - allow the destination user to create files in it.
	 *
	 * @param string $destinationUid uid of the destination user, whose filesystem must be set up
	 * @param string $destinationPath path of the folder, relative to the files of the destination user
	 * @param View $view view on the root of the filesystem
	 * @return string the destination folder, relative to the root of the filesystem: "<uid>/files/<path>"
	 * @throws TransferOwnershipException if the folder does not meet one of the conditions above
	 */
	private function getDestinationFolder(string $destinationUid, string $destinationPath, View $view): string {
		if (!Filesystem::isValidPath($destinationPath)) {
			throw new TransferOwnershipException("Invalid destination path: $destinationPath", 1);
		}
		$folder = rtrim("$destinationUid/files/" . trim($destinationPath, '/'), '/');
		$existingFolder = $this->getExistingAncestor($view, $folder);
		if (!$view->is_dir($existingFolder)) {
			throw new TransferOwnershipException("Destination path is not a folder: $destinationPath", 1);
		}

		$mount = $view->getMount($folder);
		if (!$mount instanceof IShareOwnerlessMount && !$this->isHomeMount($mount, $destinationUid)) {
			throw new TransferOwnershipException('Destination path must be in the home folder of the destination user, or in a storage where files have no owner, such as a team folder or an external storage configured by the admin', 1);
		}

		if (!$view->isCreatable($existingFolder)) {
			throw new TransferOwnershipException("Destination user cannot create files in the destination path: $destinationPath", 1);
		}

		return $folder;
	}

	/**
	 * Resolves and validates the folder to put the shares received by the source user in,
	 * used when the destination path is outside the home of the destination user.
	 *
	 * The folder may not exist yet, in which case its closest existing parent is checked,
	 * as the folder is created there. The folder must:
	 * - be a valid path, and be or be created in a folder,
	 * - be in the home of the destination user, as received shares are mounted there.
	 *
	 * @param string $destinationUid uid of the destination user, whose filesystem must be set up
	 * @param string $incomingSharesPath path of the folder, relative to the files of the destination user
	 * @param View $view view on the root of the filesystem
	 * @return string the folder for the incoming shares, relative to the root of the filesystem: "<uid>/files/<path>"
	 * @throws TransferOwnershipException if the folder does not meet one of the conditions above
	 */
	private function getIncomingSharesFolder(string $destinationUid, string $incomingSharesPath, View $view): string {
		if (!Filesystem::isValidPath($incomingSharesPath)) {
			throw new TransferOwnershipException("Invalid incoming shares path: $incomingSharesPath", 1);
		}
		$folder = rtrim("$destinationUid/files/" . trim($incomingSharesPath, '/'), '/');
		if (!$view->is_dir($this->getExistingAncestor($view, $folder))) {
			throw new TransferOwnershipException("Incoming shares path is not a folder: $incomingSharesPath", 1);
		}
		if (!$this->isHomeMount($view->getMount($folder), $destinationUid)) {
			throw new TransferOwnershipException("Incoming shares path must be in the home folder of the destination user: $incomingSharesPath", 1);
		}

		return $folder;
	}

	/**
	 * @return string the path if it exists, otherwise its closest existing parent
	 */
	private function getExistingAncestor(View $view, string $path): string {
		while (!$view->file_exists($path) && str_contains($path, '/')) {
			$path = dirname($path);
		}
		return $path;
	}

	/**
	 * Creates the folder and its missing parents
	 *
	 * @throws TransferOwnershipException
	 */
	private function createFolder(View $view, string $folder): void {
		if ($view->is_dir($folder)) {
			return;
		}
		$this->createFolder($view, dirname($folder));
		if ($view->mkdir($folder) === false) {
			throw new TransferOwnershipException("Could not create folder $folder", 1);
		}
	}

	/**
	 * return TRUE if mountpoint is user's home
	 */
	private function isHomeMount(IMountPoint $mount, string $uid): bool {
		return $mount->getMountPoint() === "/$uid/";
	}

	/**
	 * Lists the files and folders at the root of the user's files that a full transfer moves:
	 * the ones stored in their home, and the external storages when they are included.
	 * Other mounts, such as received shares and team folders, are left out.
	 *
	 * @return list<FileInfo>
	 */
	private function getHomeRootEntries(View $view, string $uid, bool $includeExternalStorage): array {
		$entries = [];
		foreach ($view->getDirectoryContent("$uid/files") as $entry) {
			$mount = $entry->getMountPoint();
			$isInHome = $this->isHomeMount($mount, $uid);
			$isExternalStorage = $mount->getMountProvider() === ConfigAdapter::class;
			if ($isInHome || ($includeExternalStorage && $isExternalStorage)) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	private function walkFiles(View $view, $path, Closure $callBack) {
		foreach ($view->getDirectoryContent($path) as $fileInfo) {
			if (!$callBack($fileInfo)) {
				return;
			}
			if ($fileInfo->getType() === FileInfo::TYPE_FOLDER) {
				$this->walkFiles($view, $fileInfo->getPath(), $callBack);
			}
		}
	}

	/**
	 * @param IOutput $output
	 *
	 * @throws TransferOwnershipException
	 */
	protected function analyse(
		string $sourceUid,
		string $destinationFolder,
		string $sourcePath,
		View $view,
		IOutput $output,
		bool $includeExternalStorage = false,
	): void {
		$output->writeln('Validating quota');
		$sourceFileInfo = $view->getFileInfo($sourcePath, false);
		if ($sourceFileInfo === false) {
			throw new TransferOwnershipException("Unknown path provided: $sourcePath", 1);
		}
		$size = $sourceFileInfo->getSize(false);
		$freeSpace = $view->free_space($destinationFolder);
		// negative values mean that the free space is unknown, not computed or unlimited
		if ($freeSpace >= 0 && $size > $freeSpace) {
			throw new TransferOwnershipException('Target user does not have enough free space available.', 1);
		}

		$output->writeln("Analysing files of $sourceUid ...");
		$output->progressStart();

		if ($this->encryptionManager->isEnabled()) {
			$masterKeyEnabled = Server::get(Util::class)->isMasterKeyEnabled();
		} else {
			$masterKeyEnabled = false;
		}
		$encryptedFiles = [];
		if ($sourceFileInfo->getType() === FileInfo::TYPE_FOLDER) {
			if ($sourceFileInfo->isEncrypted()) {
				/* Encrypted folder means e2ee encrypted */
				$encryptedFiles[] = $sourceFileInfo;
			} else {
				$this->walkFiles($view, $sourcePath,
					function (FileInfo $fileInfo) use ($output, $masterKeyEnabled, &$encryptedFiles, $includeExternalStorage) {
						if ($fileInfo->getType() === FileInfo::TYPE_FOLDER) {
							$mount = $fileInfo->getMountPoint();
							// only analyze into folders from main storage,
							if (
								$mount->getMountProvider() instanceof IHomeMountProvider
								|| ($includeExternalStorage && $mount->getMountProvider() instanceof ConfigAdapter)
							) {
								if ($fileInfo->isEncrypted()) {
									/* Encrypted folder means e2ee encrypted, we cannot transfer it */
									$encryptedFiles[] = $fileInfo;
								}
								return true;
							} else {
								return false;
							}
						}
						$output->progressAdvance();
						if ($fileInfo->isEncrypted() && !$masterKeyEnabled) {
							/* Encrypted file means SSE, we can only transfer it if master key is enabled */
							$encryptedFiles[] = $fileInfo;
						}
						return true;
					});
			}
		} elseif ($sourceFileInfo->isEncrypted() && !$masterKeyEnabled) {
			/* Encrypted file means SSE, we can only transfer it if master key is enabled */
			$encryptedFiles[] = $sourceFileInfo;
		}
		$output->progressFinish();
		$output->writeln('');

		// no file is allowed to be encrypted
		if (!empty($encryptedFiles)) {
			$output->writeln('<error>Some files are encrypted - please decrypt them first.</error>');
			foreach ($encryptedFiles as $encryptedFile) {
				/** @var FileInfo $encryptedFile */
				$output->writeln('  ' . $encryptedFile->getPath());
			}
			throw new TransferOwnershipException('Some files are encrypted - please decrypt them first.', 1);
		}
	}

	/**
	 * @return array<array{share: IShare, suffix: string}>
	 */
	private function collectUsersShares(
		string $sourceUid,
		IOutput $output,
		View $view,
		string $path,
	): array {
		$output->writeln("Collecting all share information for files and folders of $sourceUid ...");

		$shares = [];
		$output->progressStart();

		$normalizedPath = Filesystem::normalizePath($path);

		$supportedShareTypes = [
			IShare::TYPE_GROUP,
			IShare::TYPE_USER,
			IShare::TYPE_LINK,
			IShare::TYPE_REMOTE,
			IShare::TYPE_ROOM,
			IShare::TYPE_EMAIL,
			IShare::TYPE_CIRCLE,
			IShare::TYPE_DECK,
		];

		foreach ($supportedShareTypes as $shareType) {
			$offset = 0;
			while (true) {
				$sharePage = $this->shareManager->getSharesBy($sourceUid, $shareType, null, true, 50, $offset, onlyValid: false);
				$output->progressAdvance(count($sharePage));
				if (empty($sharePage)) {
					break;
				}
				if ($path !== "$sourceUid/files") {
					$sharePage = array_filter($sharePage, function (IShare $share) use ($view, $normalizedPath) {
						try {
							$sourceNode = $share->getNode();
							$relativePath = $view->getRelativePath($sourceNode->getPath());

							return str_starts_with($relativePath . '/', $normalizedPath . '/');
						} catch (Exception $e) {
							return false;
						}
					});
				}
				$shares = array_merge($shares, $sharePage);
				$offset += 50;
			}
		}

		$output->progressFinish();
		$output->writeln('');

		return array_values(array_filter(array_map(function (IShare $share) use ($view, $normalizedPath, $output, $sourceUid) {
			try {
				$nodePath = $view->getRelativePath($share->getNode()->getPath());
			} catch (NotFoundException $e) {
				$output->writeln("<error>Failed to find path for shared file {$share->getNodeId()} for user $sourceUid, skipping</error>");
				return null;
			}

			return [
				'share' => $share,
				'suffix' => substr(Filesystem::normalizePath($nodePath), strlen($normalizedPath)),
			];
		}, $shares)));
	}

	/**
	 * @return array<int, IShare> shares keyed by node ID
	 */
	private function collectIncomingShares(
		string $sourceUid,
		IOutput $output,
		?string $path,
	): array {
		$output->writeln("Collecting all incoming share information for files and folders of $sourceUid ...");

		$shares = [];
		$output->progressStart();
		$normalizedPath = Filesystem::normalizePath($path);

		$offset = 0;
		while (true) {
			$sharePage = $this->shareManager->getSharedWith($sourceUid, IShare::TYPE_USER, null, 50, $offset);
			$output->progressAdvance(count($sharePage));
			if (empty($sharePage)) {
				break;
			}

			if ($path !== null && $path !== "$sourceUid/files") {
				$sharePage = array_filter($sharePage, static function (IShare $share) use ($sourceUid, $normalizedPath) {
					try {
						return str_starts_with(Filesystem::normalizePath($sourceUid . '/files' . $share->getTarget() . '/', false), $normalizedPath . '/');
					} catch (Exception) {
						return false;
					}
				});
			}

			foreach ($sharePage as $share) {
				$shares[$share->getNodeId()] = $share;
			}

			$offset += 50;
		}

		$output->progressFinish();
		$output->writeln('');
		return $shares;
	}

	/**
	 * @throws TransferOwnershipException
	 */
	protected function transferFiles(
		string $sourceUid,
		string $sourcePath,
		string $finalTarget,
		View $view,
		IOutput $output,
		bool $includeExternalStorage,
		bool $intoExistingFolder = false,
	): void {
		$output->writeln("Transferring files to $finalTarget ...");

		// This change will help user to transfer the folder specified using --path option.
		// Else only the content inside folder is transferred which is not correct.
		if ($sourcePath !== "$sourceUid/files") {
			$view->mkdir($finalTarget);
			$finalTarget = $finalTarget . '/' . basename($sourcePath);
		}
		$sourceInfo = $view->getFileInfo($sourcePath);

		/// handle the external storages mounted at the root, or the admin specifying an external storage with --path
		if ($sourceInfo->getInternalPath() === '' && $includeExternalStorage) {
			$this->moveMountContents($view, $sourcePath, $finalTarget);
		} elseif ($intoExistingFolder && $sourcePath === "$sourceUid/files") {
			// the destination folder already exists and may be the root of a mount, so entries are moved one by one
			foreach ($this->getHomeRootEntries($view, $sourceUid, false) as $entry) {
				if ($view->rename($entry->getPath(), $finalTarget . '/' . $entry->getName(), ['checkSubMounts' => false]) === false) {
					throw new TransferOwnershipException('Could not transfer ' . $entry->getName(), 1);
				}
			}
		} else {
			if ($view->rename($sourcePath, $finalTarget, ['checkSubMounts' => false]) === false) {
				throw new TransferOwnershipException('Could not transfer files.', 1);
			}
		}

		if ($includeExternalStorage) {
			$nestedMounts = $this->mountManager->findIn($sourcePath);
			foreach ($nestedMounts as $mount) {
				if ($mount->getMountProvider() === ConfigAdapter::class) {
					$relativePath = substr(trim($mount->getMountPoint(), '/'), strlen($sourcePath));
					$this->moveMountContents($view, $mount->getMountPoint(), $finalTarget . $relativePath);
				}
			}
		}

		if (!is_dir("$sourceUid/files")) {
			// because the files folder is moved away we need to recreate it
			$view->mkdir("$sourceUid/files");
		}
	}

	private function moveMountContents(View $rootView, string $source, string $target) {
		if ($rootView->copy($source, $target)) {
			// just doing `rmdir` on the mountpoint would cause it to try and unmount the storage
			// we need to empty the contents instead
			$content = $rootView->getDirectoryContent($source);
			foreach ($content as $item) {
				if ($item->getType() === FileInfo::TYPE_FOLDER) {
					$rootView->rmdir($item->getPath());
				} else {
					$rootView->unlink($item->getPath());
				}
			}
		} else {
			throw new TransferOwnershipException("Could not transfer $source to $target");
		}
	}

	/**
	 * @param string $targetLocation New location of the transfered node
	 * @param array<array{share: IShare, suffix: string}> $shares previously collected share information
	 */
	private function restoreShares(
		string $sourceUid,
		string $destinationUid,
		string $targetLocation,
		array $shares,
		IOutput $output,
	):void {
		$output->writeln('Restoring shares ...');
		$output->progressStart(count($shares));

		foreach ($shares as ['share' => $share, 'suffix' => $suffix]) {
			try {
				$output->writeln('Transfering share ' . $share->getId() . ' of type ' . $share->getShareType(), Verbosity::Verbose);
				if ($share->getShareType() === IShare::TYPE_USER
					&& $share->getSharedWith() === $destinationUid) {
					// Unmount the shares before deleting, so we don't try to get the storage later on.
					$shareMountPoint = $this->mountManager->find('/' . $destinationUid . '/files' . $share->getTarget());
					if ($shareMountPoint) {
						$this->mountManager->removeMount($shareMountPoint->getMountPoint());
					}

					$this->promoteLinkShares($share);
					$this->shareManager->deleteShare($share);
				} else {
					if ($share->getShareOwner() === $sourceUid) {
						$share->setShareOwner($destinationUid);
					}
					if ($share->getSharedBy() === $sourceUid) {
						$share->setSharedBy($destinationUid);
					}

					if ($share->getShareType() === IShare::TYPE_USER
						&& !$this->userManager->userExists($share->getSharedWith())) {
						// stray share with deleted user
						$output->writeln('<error>Share with id ' . $share->getId() . ' points at deleted user "' . $share->getSharedWith() . '", deleting</error>');
						$this->shareManager->deleteShare($share);
						continue;
					} else {
						// trigger refetching of the node so that the new owner and mountpoint are taken into account
						// otherwise the checks on the share update will fail due to the original node not being available in the new user scope
						$this->userMountCache->clear();

						try {
							// Try to get the "old" id.
							// Normally the ID is preserved,
							// but for transferes between different storages the ID might change
							// resetting the id drops the node resolved before the transfer, so it is looked up for the new owner
							$share->setNodeId($share->getNodeId());
							$newNodeId = $share->getNode()->getId();
						} catch (NotFoundException) {
							// ID has changed due to transfer between different storages
							// Try to get the new ID from the target path and suffix of the share
							$node = $this->rootFolder->get(Filesystem::normalizePath($targetLocation . '/' . $suffix));
							$newNodeId = $node->getId();
							$output->writeln('Had to change node id to ' . $newNodeId, Verbosity::VeryVerbose);
						}
						$share->setNodeId($newNodeId);

						$this->shareManager->updateShare($share, onlyValid: false);
					}
				}
			} catch (NotFoundException $e) {
				$output->writeln('<error>Share with id ' . $share->getId() . ' points at deleted file, skipping</error>');
			} catch (\Throwable $e) {
				$output->writeln('<error>Could not restore share with id ' . $share->getId() . ':' . $e->getMessage() . ' : ' . $e->getTraceAsString() . '</error>');
			}
			$this->eventDispatcher->dispatchTyped(new ShareTransferredEvent($share));
			$output->progressAdvance();
		}
		$output->progressFinish();
		$output->writeln('');
	}

	/**
	 * @param array<int, IShare> $sourceShares shares of the source user, keyed by node ID
	 * @param array<int, IShare> $destinationShares shares of the destination user, keyed by node ID
	 * @param string|null $sharesTarget share target of the folder to put the shares in, instead of
	 *                                  keeping their location relative to the transferred files
	 */
	private function transferIncomingShares(
		string $sourceUid,
		string $destinationUid,
		array $sourceShares,
		array $destinationShares,
		IOutput $output,
		string $path,
		string $finalTarget,
		bool $move,
		?string $sharesTarget = null,
	): void {
		$output->writeln('Restoring incoming shares ...');
		$output->progressStart(count($sourceShares));
		$prefix = "$destinationUid/files";
		$finalShareTarget = '';
		if (str_starts_with($finalTarget, $prefix)) {
			$finalShareTarget = substr($finalTarget, strlen($prefix));
		}
		foreach ($sourceShares as $share) {
			try {
				// Only restore if share is in given path.
				$pathToCheck = '/';
				if (trim($path, '/') !== '') {
					$pathToCheck = '/' . trim($path) . '/';
				}
				if (!str_starts_with($share->getTarget(), $pathToCheck)) {
					continue;
				}
				$shareTarget = $sharesTarget !== null
					? $sharesTarget . '/' . basename($share->getTarget())
					: $finalShareTarget . $share->getTarget();
				if ($share->getShareType() === IShare::TYPE_USER
					&& $share->getSharedBy() === $destinationUid) {
					$this->promoteLinkShares($share);
					$this->shareManager->deleteShare($share);
				} elseif (isset($destinationShares[$share->getNodeId()])) {
					$destinationShare = $destinationShares[$share->getNodeId()];
					// Keep the share which has the most permissions and discard the other one.
					if ($destinationShare->getPermissions() < $share->getPermissions()) {
						$this->promoteLinkShares($destinationShare, $share->getId());
						$this->shareManager->deleteShare($destinationShare);
						$share->setSharedWith($destinationUid);
						// trigger refetching of the node so that the new owner and mountpoint are taken into account
						// otherwise the checks on the share update will fail due to the original node not being available in the new user scope
						$this->userMountCache->clear();
						$share->setNodeId($share->getNode()->getId());
						$this->shareManager->updateShare($share);
						// The share is already transferred.
						$output->progressAdvance();
						if ($move) {
							continue;
						}
						$oldMountPoint = $this->getShareMountPoint($destinationUid, $share->getTarget());
						$newMountPoint = $this->getShareMountPoint($destinationUid, $shareTarget);
						$share->setTarget($shareTarget);
						$this->shareManager->moveShare($share, $destinationUid);
						$this->moveLoadedMount($oldMountPoint, $newMountPoint);
						continue;
					}
					$this->promoteLinkShares($share, $destinationShare->getId());
					$this->shareManager->deleteShare($share);
				} elseif ($share->getShareOwner() === $destinationUid) {
					$this->promoteLinkShares($share);
					$this->shareManager->deleteShare($share);
				} else {
					$share->setSharedWith($destinationUid);
					$share->setNodeId($share->getNode()->getId());
					$this->shareManager->updateShare($share);
					// trigger refetching of the node so that the new owner and mountpoint are taken into account
					// otherwise the checks on the share update will fail due to the original node not being available in the new user scope
					$this->userMountCache->clear();
					// The share is already transferred.
					$output->progressAdvance();
					if ($move) {
						continue;
					}
					$oldMountPoint = $this->getShareMountPoint($destinationUid, $share->getTarget());
					$newMountPoint = $this->getShareMountPoint($destinationUid, $shareTarget);
					$share->setTarget($shareTarget);
					$this->shareManager->moveShare($share, $destinationUid);
					$this->moveLoadedMount($oldMountPoint, $newMountPoint);
					continue;
				}
			} catch (NotFoundException $e) {
				$output->writeln('<error>Share with id ' . $share->getId() . ' points at deleted file, skipping</error>');
			} catch (\Throwable $e) {
				$output->writeln('<error>Could not restore share with id ' . $share->getId() . ':' . $e->getTraceAsString() . '</error>');
			}
			$output->progressAdvance();
		}
		$output->progressFinish();
		$output->writeln('');
	}

	/**
	 * Sets the parent column of the link/email shares with $share as parent to
	 * `null` or, if provided, to $newParentId.
	 */
	private function promoteLinkShares(IShare $share, ?string $newParentId = null): void {
		$qb = $this->connection->getQueryBuilder();
		$parentParam = $newParentId === null ? $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL) : $qb->createNamedParameter($newParentId, IQueryBuilder::PARAM_STR);

		$qb->update('share')
			->set('parent', $parentParam)
			->where($qb->expr()->eq('parent', $qb->createNamedParameter($share->getId())))
			->andWhere($qb->expr()->in('share_type', $qb->createNamedParameter([IShare::TYPE_LINK, IShare::TYPE_EMAIL], IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
	}

	/**
	 * Moves a mount of the current process, if it is loaded: a share received by
	 * the source user is not mounted for the destination user yet
	 */
	private function moveLoadedMount(string $mountPoint, string $target): void {
		if ($this->mountManager->find($mountPoint)?->getMountPoint() === $mountPoint) {
			$this->mountManager->moveMount($mountPoint, $target);
		}
	}

	private function getShareMountPoint(string $uid, string $target): string {
		return '/' . $uid . '/files/' . trim($target, '/') . '/';
	}
}
