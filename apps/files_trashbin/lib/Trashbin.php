<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Trashbin;

use OC\Files\Node\NonExistingFile;
use OC\Files\Node\NonExistingFolder;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\View;
use OC\Share20\Exception\ProviderException;
use OCA\Files_Trashbin\Command\Expire;
use OCA\Files_Trashbin\Db\TrashMetadata;
use OCA\Files_Trashbin\Db\TrashMetadataMapper;
use OCA\Files_Trashbin\Events\BeforeNodeRestoredEvent;
use OCA\Files_Trashbin\Events\NodeDeletedEvent;
use OCA\Files_Trashbin\Events\NodeMovedToTrashEvent;
use OCA\Files_Trashbin\Events\NodeRestoredEvent;
use OCA\Files_Trashbin\Trash\TrashListing;
use OCA\Files_Versions\Storage;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Command\IBus;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\Exceptions\AbortedEventException;
use OCP\Files\Cache\IPropagator;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use OCP\Util;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<BeforeNodeDeletedEvent> */
class Trashbin implements IEventListener {
	// unit: percentage; 50% of available disk space/quota
	public const DEFAULTMAXSIZE = 50;

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IDBConnection $connection,
		private readonly View $view,
		private readonly IProviderFactory $shareProviderFactory,
		private readonly TrashMetadataMapper $metadataMapper,
		private readonly TrashListing $trashListing,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly IUserConfig $userConfig,
		private readonly IAppConfig $appConfig,
		private readonly IAppManager $appManager,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly ITimeFactory $timeFactory,
		private readonly ILockingProvider $lockingProvider,
		private readonly IRequest $request,
		private readonly IBus $bus,
		private readonly Expiration $expiration,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}

	private function getUser(): ?string {
		return $this->userSession->getUser()?->getUID();
	}

	/**
	 * Ensure we don't need to scan the file during the move to trash
	 * by triggering the scan in the pre-hook
	 */
	private function ensureFileScannedHook(Node $node): void {
		try {
			$this->getOwnerNode($node);
		} catch (NotFoundException $e) {
			// Nothing to scan for non existing files
		}
	}

	private function setUpTrash(string $user): void {
		$userRoot = $this->rootFolder->getUserFolder($user)->getParent();
		foreach (['files_trashbin', 'files_trashbin/files', 'files_trashbin/versions', 'files_trashbin/keys'] as $path) {
			if (!$userRoot->nodeExists($path)) {
				$userRoot->newFolder($path);
			}
		}
	}

	/**
	 * Copy a file that was moved to the owner's trash bin into the trash bin of the user who deleted it
	 *
	 * @param Node $source the file in the owner's trash bin
	 * @param string $targetPath path of the deleted file relative to the user's files folder
	 */
	private function copyFilesToUser(Node $source, string $targetPath, string $user, int $timestamp): void {
		$targetFilename = basename($targetPath);
		$targetLocation = dirname($targetPath);

		/** @var Folder $userTrash */
		$userTrash = $this->rootFolder->getUserFolder($user)->getParent()->get('files_trashbin/files');
		$trashFilename = self::getTrashFilename($targetFilename, $timestamp);
		$free = $userTrash->getFreeSpace();
		if ($free < 0 || $source->getSize() < $free) {
			$this->copyNode($source, $userTrash, $trashFilename);
		}

		try {
			$copy = $userTrash->get($trashFilename);
		} catch (NotFoundException) {
			return;
		}

		try {
			$this->metadataMapper->insert(TrashMetadata::create($user, $targetFilename, $timestamp, $targetLocation, $user, $copy->getId()));
		} catch (\Throwable $e) {
			$this->logger->error('trash bin database couldn\'t be updated for the files owner', ['app' => 'files_trashbin', 'exception' => $e]);
		}
	}

	/**
	 * Move a node to the trash bin of its owner, and to the trash bin of the user who deleted it
	 *
	 * @param Node $node the node to move to the trash bin
	 * @param string $user the user who deleted the node
	 */
	public function moveToTrash(Node $node, string $user): bool {
		$userFolder = $this->rootFolder->getUserFolder($user);
		$file_path = ltrim($userFolder->getRelativePath($node->getPath()) ?? '', '/');

		// if no owner found (ex: ext storage + share link), will use the current user's trashbin then
		$ownerNode = $this->getOwnerNode($node) ?? [$user, $node, $file_path];
		[$owner, $sourceNode, $ownerPath] = $ownerNode;

		// file has been deleted in between
		if ($ownerPath === '') {
			return true;
		}

		$this->setUpTrash($user);
		if ($owner !== $user) {
			// also setup for owner
			$this->setUpTrash($owner);
		}

		$path_parts = pathinfo($ownerPath);

		$filename = $path_parts['basename'];
		$location = $path_parts['dirname'];
		$timestamp = $this->timeFactory->getTime();

		/** @var Folder $ownerTrash */
		$ownerTrash = $this->rootFolder->getUserFolder($owner)->getParent()->get('files_trashbin/files');
		/** @var ILockingStorage&IStorage $trashStorage */
		$trashStorage = $ownerTrash->getStorage();
		$gotLock = false;

		do {
			$trashInternalPath = ltrim($ownerTrash->getInternalPath() . '/' . self::getTrashFilename($filename, $timestamp), '/');
			try {
				$trashStorage->acquireLock($trashInternalPath, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
				$gotLock = true;
			} catch (LockedException $e) {
				// a file with the same name is being deleted concurrently
				// nudge the timestamp a bit to resolve the conflict
				$timestamp = $timestamp + 1;
			}
		} while (!$gotLock);

		$sourceStorage = $sourceNode->getStorage();
		$sourceInternalPath = $sourceNode->getInternalPath();

		try {
			if ($trashStorage->file_exists($trashInternalPath)) {
				$trashStorage->unlink($trashInternalPath);
			}

			$configuredTrashbinSize = $this->getConfiguredTrashbinSize($owner);
			if ($configuredTrashbinSize >= 0 && $sourceNode->getSize() >= $configuredTrashbinSize) {
				return false;
			}

			// there is still a possibility that the file has been deleted by a remote user
			$deletedBy = $this->overwriteDeletedBy($user);
			$logContext = ['app' => 'files_trashbin', 'user' => $owner, 'filename' => $filename, 'timestamp' => $timestamp];

			try {
				$metadata = $this->metadataMapper->insert(TrashMetadata::create($owner, $filename, $timestamp, $location, $deletedBy, $sourceNode->getId()));
			} catch (\Throwable $e) {
				$this->logger->error('trash bin database couldn\'t be updated, skipping trash move', $logContext + ['exception' => $e]);
				return false;
			}

			$moveSuccessful = true;
			try {
				$inCache = $sourceStorage->getCache()->inCache($sourceInternalPath);
				$trashStorage->moveFromStorage($sourceStorage, $sourceInternalPath, $trashInternalPath);
				if ($inCache) {
					$trashStorage->getUpdater()->renameFromStorage($sourceStorage, $sourceInternalPath, $trashInternalPath);
				} else {
					$size = $sourceNode->getSize();
					$trashStorage->getUpdater()->update($trashInternalPath, null, $size < 0 ? null : (int)$size);
				}
			} catch (\Exception $e) {
				$moveSuccessful = false;
				$this->logger->error('Couldn\'t move ' . $file_path . ' to the trash bin', $logContext + ['exception' => $e]);
			}

			if ($sourceStorage->file_exists($sourceInternalPath)) { // failed to delete the original file, abort
				if ($sourceStorage->is_dir($sourceInternalPath)) {
					$sourceStorage->rmdir($sourceInternalPath);
				} else {
					$sourceStorage->unlink($sourceInternalPath);
				}

				if ($sourceStorage->file_exists($sourceInternalPath)) {
					// undo the cache move
					$sourceStorage->getUpdater()->renameFromStorage($trashStorage, $trashInternalPath, $sourceInternalPath);
				} else {
					$trashStorage->getUpdater()->remove($trashInternalPath);
				}
				$moveSuccessful = false;
			}

			if (!$moveSuccessful) {
				$this->logger->error('trash move failed, removing trash metadata and payload', $logContext);
				$this->metadataMapper->delete($metadata);
				if ($trashStorage->file_exists($trashInternalPath)) {
					if ($trashStorage->is_dir($trashInternalPath)) {
						$trashStorage->rmdir($trashInternalPath);
					} else {
						$trashStorage->unlink($trashInternalPath);
					}
				}
				$trashStorage->getUpdater()->remove($trashInternalPath);
				return false;
			}

			// The node is in the trash bin at this point, so failures below must not fail the deletion
			try {
				$trashNode = $ownerTrash->get(self::getTrashFilename($filename, $timestamp));

				// Moving across storages can give the trashed node a new file id
				if ($trashNode->getId() !== $metadata->fileId) {
					$metadata->fileId = $trashNode->getId();
					$this->metadataMapper->update($metadata);
				}

				try {
					$this->eventDispatcher->dispatchTyped(new NodeMovedToTrashEvent(
						$this->getNonExistingNode($sourceNode, $sourceNode->getPath()),
						$trashNode,
					));
				} catch (\Throwable $e) {
					$this->logger->error('A listener failed while moving ' . $file_path . ' to the trash bin', $logContext + ['exception' => $e]);
				}

				$this->retainVersions($user, $filename, $owner, $ownerPath, $timestamp);

				// if owner !== user we need to also add a copy to the users trash
				if ($user !== $owner) {
					$this->copyFilesToUser($trashNode, $file_path, $user, $timestamp);
				}
			} catch (\Throwable $e) {
				$this->logger->error('Couldn\'t finish moving ' . $file_path . ' to the trash bin', $logContext + ['exception' => $e]);
			}
		} finally {
			$trashStorage->releaseLock($trashInternalPath, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
		}

		$this->scheduleExpire($user);
		// if owner !== user we also need to update the owners trash size
		if ($owner !== $user) {
			$this->scheduleExpire($owner);
		}

		return true;
	}

	private function getConfiguredTrashbinSize(string $user): int|float {
		$userTrashbinSize = $this->userConfig->getValueString($user, 'files_trashbin', 'trashbin_size', '-1');
		if (is_numeric($userTrashbinSize) && ($userTrashbinSize > -1)) {
			return Util::numericToNumber($userTrashbinSize);
		}

		$systemTrashbinSize = $this->appConfig->getValueString('files_trashbin', 'trashbin_size', '-1');
		if (is_numeric($systemTrashbinSize)) {
			return Util::numericToNumber($systemTrashbinSize);
		}
		return -1;
	}

	/**
	 * Move file versions to trash so that they can be restored later
	 *
	 * @param string $user user whose trash bin receives the versions
	 * @param string $filename of deleted file
	 * @param string $owner owner user id
	 * @param string $ownerPath path relative to the owner's files folder
	 * @param int $timestamp when the file was deleted
	 */
	private function retainVersions(string $user, string $filename, string $owner, string $ownerPath, int $timestamp): void {
		if (!$this->appManager->isEnabledForUser('files_versions')) {
			return;
		}

		$ownerRoot = $this->rootFolder->getUserFolder($owner)->getParent();
		/** @var Folder $ownerTrashVersions */
		$ownerTrashVersions = $ownerRoot->get('files_trashbin/versions');
		/** @var Folder $userTrashVersions */
		$userTrashVersions = $this->rootFolder->getUserFolder($user)->getParent()->get('files_trashbin/versions');

		try {
			$versionsNode = $ownerRoot->get('files_versions/' . ltrim($ownerPath, '/'));
		} catch (NotFoundException) {
			$versionsNode = null;
		}

		if ($versionsNode instanceof Folder) {
			if ($owner !== $user) {
				$this->copyNode($versionsNode, $ownerTrashVersions, self::getTrashFilename(basename($ownerPath), $timestamp));
			}
			$this->moveVersion($versionsNode, $userTrashVersions, self::getTrashFilename($filename, $timestamp));
		} elseif ($versions = Storage::getVersions($owner, $ownerPath)) {
			foreach ($versions as $v) {
				try {
					$versionNode = $ownerRoot->get('files_versions' . $v['path'] . '.v' . $v['version']);
				} catch (NotFoundException) {
					continue;
				}
				if ($owner !== $user) {
					$this->copyNode($versionNode, $ownerTrashVersions, self::getTrashFilename($v['name'] . '.v' . $v['version'], $timestamp));
				}
				$this->moveVersion($versionNode, $userTrashVersions, self::getTrashFilename($filename . '.v' . $v['version'], $timestamp));
			}
		}
	}

	/**
	 * Copy a node outside of the files of the users with its modification times, skipping it if it can't be copied
	 */
	private function copyNode(Node $source, Folder $targetParent, string $targetName): void {
		try {
			$copy = $source->copy($targetParent->getPath() . '/' . $targetName);
		} catch (NotFoundException|NotPermittedException) {
			return;
		}
		$this->copyMTimes($source, $copy);
	}

	/**
	 * Move a node outside of the files of the users, skipping it if it can't be moved
	 */
	private function moveVersion(Node $source, Folder $targetParent, string $targetName): void {
		try {
			$source->move($targetParent->getPath() . '/' . $targetName);
		} catch (NotFoundException|NotPermittedException) {
		}
	}

	/**
	 * Not every storage keeps the modification times when copying
	 */
	private function copyMTimes(Node $source, Node $target): void {
		if ($source instanceof Folder && $target instanceof Folder) {
			foreach ($source->getDirectoryListing() as $child) {
				try {
					$this->copyMTimes($child, $target->get($child->getName()));
				} catch (NotFoundException) {
				}
			}
		}
		$target->touch($source->getMTime());
	}

	/**
	 * Restore a file or folder from the trash bin of the logged in user
	 *
	 * @param Node $sourceNode the file or folder inside "files_trashbin/files"
	 * @param ?int $timestamp deletion time for items in the root of the trash bin,
	 *                        null for items inside a deleted folder
	 * @return bool true on success, false otherwise
	 * @throws NotPermittedException if the node is not in the trash bin of the logged in user
	 */
	public function restore(Node $sourceNode, ?int $timestamp): bool {
		$user = $this->getUser();
		if (!$user) {
			throw new \Exception('Tried to restore a file while not logged in');
		}
		$userFolder = $this->rootFolder->getUserFolder($user);

		$file = $this->getTrashPath($sourceNode, $user);
		$filename = $this->getOriginalName($sourceNode, $timestamp);

		$targetParent = $userFolder;
		$metadata = null;
		if ($timestamp) {
			$metadata = $this->metadataMapper->findForItem($user, $sourceNode->getId(), $filename, $timestamp);
			if ($metadata === null) {
				$this->logger->error('trash bin database inconsistent! ($user: ' . $user . ' $filename: ' . $filename . ', $timestamp: ' . $timestamp . ')', ['app' => 'files_trashbin']);
			} else {
				try {
					$locationNode = $userFolder->get($metadata->location);
					// if location no longer exists, restore file in the root directory
					if ($locationNode instanceof Folder && $locationNode->isCreatable()) {
						$targetParent = $locationNode;
					}
				} catch (NotFoundException) {
				}
			}
		}

		// we need a  extension in case a file/dir with the same name already exists
		$uniqueFilename = $this->getUniqueFilename($targetParent, $metadata?->name ?? $filename);

		if (!$targetParent->isCreatable()) {
			throw new NotPermittedException("Can't restore trash item because the target folder is not writable");
		}

		$free = $targetParent->getFreeSpace();
		if ($free >= 0 && $free < $sourceNode->getSize(false)) {
			throw new NotEnoughSpaceException('Not enough free space in ' . $targetParent->getPath() . ' to restore ' . $sourceNode->getPath());
		}

		$mtime = $sourceNode->getMTime();
		$targetNode = $this->getNonExistingNode($sourceNode, $targetParent->getPath() . '/' . $uniqueFilename);

		$run = true;
		$event = new BeforeNodeRestoredEvent($sourceNode, $targetNode, $run);
		try {
			$this->eventDispatcher->dispatchTyped($event);
			if ($run) {
				// Restoring is a rename for everything outside the trash bin
				$this->eventDispatcher->dispatchTyped(new BeforeNodeRenamedEvent($sourceNode, $targetNode));
			}
		} catch (AbortedEventException) {
			$run = false;
		}

		if (!$run) {
			return false;
		}

		if (!$this->moveNode($sourceNode, $targetParent, $uniqueFilename)) {
			return false;
		}

		$targetNode = $targetParent->get($uniqueFilename);
		if ($targetNode->isUpdateable()) {
			$targetNode->touch($mtime);
		} else {
			$targetNode->getStorage()->getCache()->update($targetNode->getId(), ['mtime' => $mtime]);
		}

		$restoredFrom = $this->getNonExistingNode($sourceNode, $sourceNode->getPath());
		$this->eventDispatcher->dispatchTyped(new NodeRenamedEvent($restoredFrom, $targetNode));
		$this->eventDispatcher->dispatchTyped(new NodeRestoredEvent($restoredFrom, $targetNode));

		$this->restoreVersions($user, $file, $filename, $targetNode, $timestamp);

		if ($metadata !== null) {
			$this->metadataMapper->delete($metadata);
		}

		return true;
	}

	/**
	 * Move a node on the storage level, without emitting rename hooks, to restore it into the files of a user
	 */
	private function moveNode(Node $source, Folder $targetParent, string $targetName): bool {
		/** @var ILockingStorage&IStorage $sourceStorage */
		$sourceStorage = $source->getStorage();
		$sourceInternalPath = $source->getInternalPath();
		/** @var ILockingStorage&IStorage $targetStorage */
		$targetStorage = $targetParent->getStorage();
		$targetInternalPath = ltrim($targetParent->getInternalPath() . '/' . $targetName, '/');

		$sourceStorage->acquireLock($sourceInternalPath, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
		try {
			$targetStorage->acquireLock($targetInternalPath, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
			try {
				if (!$targetStorage->moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath)) {
					return false;
				}
				$targetStorage->getUpdater()->renameFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
				return true;
			} finally {
				$targetStorage->releaseLock($targetInternalPath, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
			}
		} finally {
			$sourceStorage->releaseLock($sourceInternalPath, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
		}
	}

	/**
	 * restore versions from trash bin
	 *
	 * @param string $user user whose trash bin holds the versions
	 * @param string $file complete path to file
	 * @param string $filename name of file once it was deleted
	 * @param Node $target the restored file
	 * @param int|null $timestamp deletion time
	 */
	private function restoreVersions(string $user, string $file, string $filename, Node $target, ?int $timestamp): void {
		if (!$this->appManager->isEnabledForUser('files_versions')) {
			return;
		}

		$owner = $this->getOwnerNode($target);
		// file has been deleted in between
		if ($owner === null) {
			return;
		}
		[$owner, , $ownerPath] = $owner;

		try {
			/** @var Folder $trashVersions */
			$trashVersions = $this->rootFolder->getUserFolder($user)->getParent()->get('files_trashbin/versions');
		} catch (NotFoundException) {
			return;
		}

		$ownerVersionsPath = 'files_versions/' . ltrim($ownerPath, '/');
		$ownerVersionsParent = $this->getOrCreateFolder($this->rootFolder->getUserFolder($owner)->getParent(), dirname($ownerVersionsPath));
		$versionedName = basename($ownerVersionsPath);

		try {
			$versionsFolder = $trashVersions->get($file);
			if ($versionsFolder instanceof Folder) {
				$this->moveVersion($versionsFolder, $ownerVersionsParent, $versionedName);
				return;
			}
		} catch (NotFoundException) {
		}

		$versionedFile = $timestamp ? $filename : $file;
		foreach ($this->getVersionsFromTrash($trashVersions, $versionedFile, $timestamp) as $v) {
			$versionName = $timestamp ? self::getTrashFilename($versionedFile . '.v' . $v, $timestamp) : $versionedFile . '.v' . $v;
			try {
				$version = $trashVersions->get($versionName);
			} catch (NotFoundException) {
				continue;
			}
			$this->moveVersion($version, $ownerVersionsParent, $versionedName . '.v' . $v);
		}
	}

	/**
	 * Get the owner of a node, the node as seen by the owner and its path relative to the owner's files folder
	 *
	 * @return array{0: string, 1: Node, 2: string}|null
	 */
	private function getOwnerNode(Node $node): ?array {
		$owner = $node->getOwner()?->getUID();
		// if the owner doesn't exist locally, e.g. a remote user of a federated share,
		// we use the current logged-in user
		if ($owner === null || !$this->userManager->userExists($owner)) {
			$owner = $this->getUser();
		}
		if (!$owner) {
			return null;
		}

		$ownerFolder = $this->rootFolder->getUserFolder($owner);
		// The same file can be reachable at several paths of the owner, e.g. a storage
		// mounted twice, so prefer the path the node was accessed through
		$relativePath = $ownerFolder->getRelativePath($node->getPath());
		if ($relativePath !== null) {
			return [$owner, $node, ltrim($relativePath, '/')];
		}

		$ownerNode = $ownerFolder->getFirstNodeById($node->getId());
		if ($ownerNode === null) {
			return null;
		}
		return [$owner, $ownerNode, ltrim($ownerFolder->getRelativePath($ownerNode->getPath()) ?? '', '/')];
	}

	private function getOrCreateFolder(Folder $root, string $path): Folder {
		$folder = $root;
		foreach (explode('/', trim($path, '/')) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			try {
				$child = $folder->get($part);
			} catch (NotFoundException) {
				$child = $folder->newFolder($part);
			}
			if (!$child instanceof Folder) {
				throw new NotPermittedException('Can not create folder ' . $path . ', a file with the same name exists');
			}
			$folder = $child;
		}
		return $folder;
	}

	/**
	 * delete all files from the trash
	 */
	public function deleteAll(IUser $user): bool {

		$userRoot = $this->rootFolder->getUserFolder($user->getUID())->getParent();

		try {
			/** @var Folder $trashRoot */
			$trashRoot = $userRoot->get('files_trashbin');
			/** @var Folder $trashFilesRoot */
			$trashFilesRoot = $trashRoot->get('files');
		} catch (NotFoundException|NotPermittedException) {
			return false;
		}

		$trashNodes = $trashFilesRoot->getDirectoryListing();

		// Single-File Hooks
		foreach ($trashNodes as $trashNode) {
			$event = new Events\BeforeNodeDeletedEvent($trashNode);
			$this->eventDispatcher->dispatchTyped($event);
		}

		// actual file deletion
		$trashRoot->delete();

		$this->metadataMapper->deleteForUser($user->getUID());

		// Remove cache rows that are no longer part of the tree, they were not
		// reached by the deletion above which walks the trash bin by parent
		try {
			$this->deleteOrphanCacheRows($user->getUID(), 'files_trashbin');
		} catch (\Exception $e) {
			$this->logger->warning('Failed to remove orphan cache rows of the trash bin of user "{user}"', [
				'exception' => $e,
				'app' => 'files_trashbin',
				'user' => $user->getUID(),
			]);
		}

		// Single-File Hooks
		foreach ($trashNodes as $trashNode) {
			$event = new NodeDeletedEvent($trashNode->getPath());
			$this->eventDispatcher->dispatchTyped($event);
		}

		$trash = $userRoot->newFolder('files_trashbin');
		$trash->newFolder('files');

		return true;
	}

	/**
	 * Delete a file or folder from the trash bin permanently
	 *
	 * @param Node $node the file or folder inside "files_trashbin/files"
	 * @param ?int $timestamp deletion time for items in the root of the trash bin,
	 *                        null for items inside a deleted folder
	 * @return int|float size of deleted files
	 * @throws NotPermittedException if the node is not in the trash bin of the user
	 */
	public function delete(Node $node, string $user, ?int $timestamp): int|float {
		$trashPath = $this->getTrashPath($node, $user);
		$fileId = $node->getId();
		$size = $node->getSize();
		$file = ltrim($trashPath, '/');

		$this->eventDispatcher->dispatchTyped(new Events\BeforeNodeDeletedEvent($node));
		$node->delete();
		$this->eventDispatcher->dispatchTyped(new NodeDeletedEvent($node->getPath()));

		// Remove cache rows of children that are no longer part of the tree,
		// they were not reached by the deletion above which walks by parent
		try {
			$this->deleteOrphanCacheRows($user, 'files_trashbin/files/' . $file);
			$this->deleteOrphanCacheRows($user, 'files_trashbin/versions/' . $file);
		} catch (\Exception $e) {
			$this->logger->warning('Failed to remove orphan cache rows of trash bin item "{item}" of user "{user}"', [
				'exception' => $e,
				'app' => 'files_trashbin',
				'item' => $file,
				'user' => $user,
			]);
		}

		return $size + $this->deleteVersionsAndMetadata($user, $trashPath, $timestamp, $fileId);
	}

	/**
	 * Delete the versions and the metadata of a trash bin item, also when its file no longer exists
	 *
	 * @param string $trashPath path of the item inside "files_trashbin/files"
	 * @param ?int $timestamp deletion time for items in the root of the trash bin,
	 *                        null for items inside a deleted folder
	 * @return int|float size of deleted versions
	 */
	public function deleteVersionsAndMetadata(string $user, string $trashPath, ?int $timestamp, ?int $fileId): int|float {
		$file = ltrim($trashPath, '/');
		$filename = $timestamp ? substr($file, 0, -strlen('.d' . $timestamp)) : $file;

		if ($timestamp) {
			$metadata = $this->metadataMapper->findForItem($user, $fileId, $filename, $timestamp);
			if ($metadata !== null) {
				$this->metadataMapper->delete($metadata);
			}
		}

		return $this->deleteVersions($user, $file, $filename, $timestamp);
	}

	/**
	 * @return string path of the node relative to "files_trashbin/files"
	 * @throws NotPermittedException if the node is not in the trash bin of the user
	 */
	private function getTrashPath(Node $node, string $user): string {
		$prefix = '/' . $user . '/files_trashbin/files/';
		if (!str_starts_with($node->getPath(), $prefix)) {
			throw new NotPermittedException('The node is not in the trash bin of ' . $user);
		}
		return substr($node->getPath(), strlen($prefix));
	}

	/**
	 * Name of a trash bin item without the ".d<timestamp>" suffix of items in its root
	 */
	private function getOriginalName(Node $node, ?int $timestamp): string {
		$name = $node->getName();
		return $timestamp ? substr($name, 0, -strlen('.d' . $timestamp)) : $name;
	}

	/**
	 * Delete version files corresponding to a given file from trash bin permanently.
	 */
	private function deleteVersions(string $user, string $file, string $filename, ?int $timestamp): int|float {
		if (!$this->appManager->isEnabledForUser('files_versions')) {
			return 0;
		}

		try {
			$trashVersions = $this->rootFolder->getUserFolder($user)->getParent()->get('files_trashbin/versions');
		} catch (NotFoundException) {
			return 0;
		}
		if (!$trashVersions instanceof Folder) {
			return 0;
		}

		try {
			$fileVersions = $trashVersions->get($file);
			$size = $fileVersions->getSize();
			$fileVersions->delete();
			return $size;
		} catch (NotFoundException) {
		}

		$size = 0;
		foreach ($this->getVersionsFromTrash($trashVersions, $filename, $timestamp) as $v) {
			$versionName = $filename . '.v' . $v;
			$version = $trashVersions->get($timestamp ? self::getTrashFilename($versionName, $timestamp) : $versionName);
			$size += $version->getSize();
			$version->delete();
		}
		return $size;
	}

	/**
	 * deletes used space for trash bin in db if user was deleted
	 *
	 * @param string $uid id of deleted user
	 * @return bool result of db delete operation
	 */
	public function deleteUser(string $uid): bool {
		return $this->metadataMapper->deleteForUser($uid) > 0;
	}

	/**
	 * Calculate remaining free space for trash bin
	 *
	 * @param int|float $trashbinSize current size of the trash bin
	 * @return int|float available free space for trash bin
	 */
	private function calculateFreeSpace(Folder $userFolder, int|float $trashbinSize, IUser $user): int|float {
		$configuredTrashbinSize = $this->getConfiguredTrashbinSize($user->getUID());
		if ($configuredTrashbinSize > -1) {
			return $configuredTrashbinSize - $trashbinSize;
		}

		$softQuota = true;
		$quota = $user->getQuota();
		if ($quota === 'none') {
			$quota = $this->rootFolder->getUserFolder($user->getUID())->getFreeSpace();
			$softQuota = false;
			// inf or unknown free space
			if ($quota < 0) {
				$quota = PHP_INT_MAX;
			}
		} else {
			$quota = Util::computerFileSize($quota);
			// invalid quota
			if ($quota === false) {
				$quota = PHP_INT_MAX;
			}
		}

		// calculate available space for trash bin
		// subtract size of files and current trash bin size from quota
		if ($softQuota) {
			$free = $quota - $userFolder->getSize(false); // remaining free space for user
			if ($free > 0) {
				$availableSpace = ($free * self::DEFAULTMAXSIZE / 100) - $trashbinSize; // how much space can be used for versions
			} else {
				$availableSpace = $free - $trashbinSize;
			}
		} else {
			$availableSpace = $quota;
		}

		return Util::numericToNumber($availableSpace);
	}

	/**
	 * Resize trash bin if necessary after a new file was added to Nextcloud
	 */
	public function resizeTrash(Folder $trashRoot, IUser $user): void {
		$trashBinSize = $trashRoot->getSize();

		$freeSpace = $this->calculateFreeSpace($trashRoot->getParent(), $trashBinSize, $user);

		if ($freeSpace < 0) {
			$this->scheduleExpire($user->getUID());
		}
	}

	/**
	 * Clean up the trash bin
	 */
	public function expire(Folder $trashRoot, IUser $user): void {
		$trashBinSize = $trashRoot->getSize();
		$availableSpace = $this->calculateFreeSpace($trashRoot->getParent(), $trashBinSize, $user);

		$dirContent = $this->trashListing->getTrashFiles('/', $user->getUID(), 'mtime');

		// delete all files older then $retention_obligation
		[$delSize, $count] = $this->deleteExpiredFiles($dirContent, $user->getUID());

		$availableSpace += $delSize;

		// delete files from trash until we meet the trash bin size limit again
		$this->deleteFiles(array_slice($dirContent, $count), $user->getUID(), $availableSpace);
	}

	private function scheduleExpire(string $user): void {
		// let the admin disable auto expire
		if ($this->expiration->isEnabled()) {
			$this->bus->push(new Expire($user));
		}
	}

	/**
	 * if the size limit for the trash bin is reached, we delete the oldest
	 * files in the trash bin until we meet the limit again
	 *
	 * @param FileInfo[] $files
	 * @param string $user
	 * @param int|float $availableSpace available disc space
	 * @return int|float size of deleted files
	 */
	protected function deleteFiles(array $files, string $user, int|float $availableSpace): int|float {
		$size = 0;

		if ($availableSpace <= 0) {
			$propagator = $this->getUserStoragePropagator($user);
			$propagator?->beginBatch();
			try {
				foreach ($files as $file) {
					if ($availableSpace <= 0 && $this->expiration->isExpired($file->getMtime(), true)) {
						$tmp = $this->deleteTrashFile($file, $user);
						$this->logger->info(
							'remove "' . $file->getName() . '" (' . $tmp . 'B) to meet the limit of trash bin size (' . self::DEFAULTMAXSIZE . '% of available quota) for user "{user}"',
							[
								'app' => 'files_trashbin',
								'user' => $user,
							]
						);
						$availableSpace += $tmp;
						$size += $tmp;
					} else {
						break;
					}
				}
			} finally {
				$propagator?->commitBatch();
			}
		}
		return $size;
	}

	/**
	 * delete files older then max storage time
	 *
	 * @param FileInfo[] $files list of files sorted by mtime
	 * @return array{int|float, int} size of deleted files and number of deleted files
	 */
	public function deleteExpiredFiles(array $files, string $user): array {
		$size = 0;
		$count = 0;

		$propagator = $this->getUserStoragePropagator($user);
		$propagator?->beginBatch();
		try {
			foreach ($files as $file) {
				$timestamp = $file->getMtime();
				$filename = $file->getName();
				if (!$this->expiration->isExpired($timestamp)) {
					break;
				}

				try {
					$size += $this->deleteTrashFile($file, $user);
					$count++;
				} catch (NotPermittedException $e) {
					$this->logger->warning('Removing "' . $filename . '" from trashbin failed for user "{user}"',
						[
							'exception' => $e,
							'app' => 'files_trashbin',
							'user' => $user,
						]
					);
				}
				$this->logger->info(
					'Remove "' . $filename . '" from trashbin for user "{user}" because it exceeds max retention obligation term.',
					[
						'app' => 'files_trashbin',
						'user' => $user,
					],
				);
			}
		} finally {
			$propagator?->commitBatch();
		}

		return [$size, $count];
	}

	/**
	 * @param FileInfo $file item in the root of the trash bin, as listed by TrashListing
	 */
	private function deleteTrashFile(FileInfo $file, string $user): int|float {
		try {
			$node = $this->rootFolder->get(dirname($file->getPath()) . '/' . self::getTrashFilename($file->getName(), $file->getMtime()));
		} catch (NotFoundException) {
			return 0;
		}
		return $this->delete($node, $user, $file->getMtime());
	}

	private function getUserStoragePropagator(string $user): ?IPropagator {
		try {
			return $this->rootFolder->getUserFolder($user)->getStorage()->getPropagator();
		} catch (\Exception) {
			return null;
		}
	}

	/**
	 * Remove file cache rows below the given path whose parent row is missing,
	 * together with the objects they still point to
	 *
	 * Deletions walk the trash bin by parent, so rows without a valid parent
	 * are not reached and would otherwise stay there forever.
	 *
	 * @throws \Exception when the cache rows could not be removed
	 */
	private function deleteOrphanCacheRows(string $user, string $prefix): void {
		$storage = $this->rootFolder->getUserFolder($user)->getStorage();
		$storageId = $storage->getCache()->getNumericStorageId();
		if ($storageId === null) {
			return;
		}

		// Unwrap the storage to find the object store backend, if any, so the
		// objects of the orphan rows are removed together with their rows
		$objectStoreStorage = null;
		$probe = $storage;
		while ($probe instanceof IStorage) {
			if ($probe instanceof ObjectStoreStorage) {
				$objectStoreStorage = $probe;
				break;
			}
			$probe = $probe instanceof Wrapper ? $probe->getWrapperStorage() : null;
		}

		$parentExists = $this->connection->getQueryBuilder();
		$parentExists->select('p.fileid')
			->from('filecache', 'p')
			->where($parentExists->expr()->eq('p.fileid', 'f.parent'));

		$select = $this->connection->getQueryBuilder();
		$select->select('f.fileid')
			->from('filecache', 'f')
			->where($select->expr()->eq('f.storage', $select->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($select->expr()->orX(
				$select->expr()->like('f.path', $select->createNamedParameter($this->connection->escapeLikeParameter($prefix) . '/%')),
				$select->expr()->eq('f.path', $select->createNamedParameter($prefix)),
			))
			->andWhere($select->expr()->notExists($parentExists));

		$delete = $this->connection->getQueryBuilder();
		$delete->delete('filecache')
			->where($delete->expr()->eq('fileid', $delete->createParameter('fileid')));

		// Deleting the top of a disconnected subtree makes its children parentless,
		// so repeat until no further rows are reachable
		$removed = 0;
		$fileIds = [];
		do {
			$result = $select->executeQuery();
			$fileIds = [];
			while (($fileId = $result->fetchOne()) !== false) {
				$fileIds[] = (int)$fileId;
			}
			$result->closeCursor();

			foreach ($fileIds as $fileId) {
				if ($objectStoreStorage !== null) {
					try {
						$objectStoreStorage->getObjectStore()->deleteObject($objectStoreStorage->getURN($fileId));
					} catch (\Exception $e) {
						$this->logger->warning('Failed to remove the object of the orphan cache row {fileId}', [
							'exception' => $e,
							'app' => 'files_trashbin',
							'fileId' => $fileId,
						]);
					}
				}
				$delete->setParameter('fileid', $fileId, IQueryBuilder::PARAM_INT);
				$delete->executeStatement();
				$removed++;
			}
		} while ($fileIds);

		if ($removed > 0) {
			$this->logger->info('Removed {count} orphan cache row(s) below "{path}" of user "{user}"', [
				'app' => 'files_trashbin',
				'count' => $removed,
				'path' => $prefix,
				'user' => $user,
			]);
		}
	}

	/**
	 * find all versions which belong to the file we want to restore
	 *
	 * @param Folder $trashVersions the versions folder of the trash bin
	 * @param string $filename name of the file which should be restored
	 * @param int|null $timestamp timestamp when the file was deleted
	 * @return list<string>
	 */
	private function getVersionsFromTrash(Folder $trashVersions, string $filename, ?int $timestamp): array {
		$parentPath = dirname($filename);
		try {
			$parent = ($parentPath === '.' || $parentPath === '/') ? $trashVersions : $trashVersions->get($parentPath);
		} catch (NotFoundException) {
			return [];
		}
		if (!$parent instanceof Folder) {
			return [];
		}

		$prefix = basename($filename) . '.v';
		$suffix = $timestamp ? '.d' . $timestamp : '';

		// Query the direct children by name, a folder search would scan the whole subtree
		$query = $this->connection->getQueryBuilder();
		$query->select('name')
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter($parent->getStorage()->getCache()->getNumericStorageId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('parent', $query->createNamedParameter($parent->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->like('name', $query->createNamedParameter($this->connection->escapeLikeParameter($prefix) . '%')));
		$result = $query->executeQuery();

		$versions = [];
		while (($name = $result->fetchOne()) !== false) {
			if (!str_starts_with($name, $prefix) || !str_ends_with($name, $suffix)) {
				continue;
			}
			$version = substr($name, strlen($prefix), strlen($name) - strlen($prefix) - strlen($suffix));
			if (ctype_digit($version)) {
				$versions[] = $version;
			}
		}
		$result->closeCursor();

		return $versions;
	}

	/**
	 * find unique extension for restored file if a file with the same name already exists
	 *
	 * @param Folder $folder folder the file is restored into
	 * @param string $filename name of the file
	 * @return string with unique extension
	 */
	private function getUniqueFilename(Folder $folder, string $filename): string {
		$ext = pathinfo($filename, PATHINFO_EXTENSION);
		$name = pathinfo($filename, PATHINFO_FILENAME);

		// if extension is not empty we set a dot in front of it
		if ($ext !== '') {
			$ext = '.' . $ext;
		}

		if ($folder->nodeExists($filename)) {
			$i = 2;
			$uniqueName = $name . ' (' . $this->l10n->t('restored') . ')' . $ext;
			while ($folder->nodeExists($uniqueName)) {
				$uniqueName = $name . ' (' . $this->l10n->t('restored') . ' ' . $i . ')' . $ext;
				$i++;
			}

			return $uniqueName;
		}

		return $filename;
	}

	/**
	 * Return the filename used in the trash bin
	 */
	public static function getTrashFilename(string $filename, int $timestamp): string {
		$trashFilename = $filename . '.d' . $timestamp;
		$length = strlen($trashFilename);
		// oc_filecache `name` column has a limit of 250 chars
		$maxLength = 250;
		if ($length > $maxLength) {
			// truncate at the middle, since the last characters are fairly likely to have meaningful information such as version numbering

			$charsToRemove = $length - $maxLength + 1;
			$charLength = mb_strlen($trashFilename);
			$start = mb_substr($trashFilename, 0, intdiv($charLength, 2) - $charsToRemove);
			$end = mb_substr($trashFilename, intdiv($charLength, 2));
			return $start . '_' . $end;
		}
		return $trashFilename;
	}

	private function getNonExistingNode(Node $node, string $path): Node {
		if ($node instanceof Folder) {
			return new NonExistingFolder($this->rootFolder, $this->view, $path);
		}
		return new NonExistingFile($this->rootFolder, $this->view, $path);
	}

	/**
	 * in case the request is authed, and user token is from a federated share
	 * we use shared_with as initiator of the deletion
	 */
	private function overwriteDeletedBy(string $user): string {
		try {
			/** @psalm-suppress NoInterfaceProperties */
			$token = $this->request->server['PHP_AUTH_USER'] ?? '';
			if ($token === '') {
				return $user;
			}

			$share = $this->shareProviderFactory->getProviderForType(IShare::TYPE_REMOTE)->getShareByToken($token);

			return $share->getSharedWith();
		} catch (ProviderException|ShareNotFound) {
		}

		return $user;
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforeNodeDeletedEvent) {
			$this->ensureFileScannedHook($event->getNode());
		}
	}
}
