<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Versions\Service;

use OC\Files\Filesystem;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\User\NoUserException;
use OCA\Files_Sharing\SharedMount;
use OCA\Files_Versions\Command\Expire;
use OCA\Files_Versions\Db\VersionEntity;
use OCA\Files_Versions\Db\VersionsMapper;
use OCA\Files_Versions\Events\BeforeVersionDeletedEvent;
use OCA\Files_Versions\Events\CreateVersionEvent;
use OCA\Files_Versions\Events\VersionDeletedEvent;
use OCA\Files_Versions\Events\VersionDeletionTrigger;
use OCA\Files_Versions\Expiration;
use OCA\Files_Versions\Versions\IVersionManager;
use OCP\Command\IBus;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\IPropagator;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IWriteStreamStorage;
use OCP\Files\StorageInvalidException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\User\Exceptions\UserNotFoundException;
use OCP\Util;
use Psr\Log\LoggerInterface;

class VersionsService {
	public const DEFAULTENABLED = true;
	public const DEFAULTMAXSIZE = 50; // unit: percentage; 50% of available disk space/quota
	public const VERSIONS_ROOT = 'files_versions/';

	/**
	 * Owner and owner path of files for which we can remove the versions after the delete operation was successful
	 *
	 * @var array<string, array{0: string, 1: string}|null>
	 */
	private array $deletedFiles = [];

	/**
	 * Owner and owner path of the sources of running renames and copies
	 *
	 * @var array<string, array{0: string, 1: string}|null>
	 */
	private array $sourcePathAndUser = [];

	private const array MAX_VERSIONS_PER_INTERVAL = [
		//first 10sec, one version every 2sec
		1 => ['intervalEndsAfter' => 10,      'step' => 2],
		//next minute, one version every 10sec
		2 => ['intervalEndsAfter' => 60,      'step' => 10],
		//next hour, one version every minute
		3 => ['intervalEndsAfter' => 3600,    'step' => 60],
		//next 24h, one version every hour
		4 => ['intervalEndsAfter' => 86400,   'step' => 3600],
		//next 30days, one version per day
		5 => ['intervalEndsAfter' => 2592000, 'step' => 86400],
		//until the end one version per week
		6 => ['intervalEndsAfter' => -1,      'step' => 604800],
	];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IVersionManager $versionManager,
		private readonly VersionsMapper $versionsMapper,
		private readonly Expiration $expiration,
		private readonly IBus $bus,
		private readonly ISetupManager $setupManager,
		private readonly IMimeTypeDetector $mimeTypeDetector,
		private readonly IDBConnection $connection,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Get the user storing the versions of a file, the file as that user sees it and its path in their files folder
	 *
	 * Versions of shared files are stored by the share owner. Versions of other files are stored
	 * by the given user, or else by the file owner. When the owner is not a local user, e.g. for
	 * federated shares, the logged in user is used instead, as versions need a local user.
	 *
	 * @return array{0: IUser, 1: FileInfo, 2: string}|null
	 */
	public function getVersionOwner(FileInfo $file, ?IUser $user = null): ?array {
		if ($user === null || $file->getStorage()->instanceOfStorage(ISharedStorage::class)) {
			try {
				$ownerId = $file->getOwner()?->getUID();
			} catch (NotFoundException) {
				$ownerId = null;
			}
			$owner = $ownerId === null ? null : $this->userManager->get($ownerId);
			$user = $owner ?? $user ?? $this->userSession->getUser();
		}
		if ($user === null) {
			return null;
		}

		$ownerFolder = $this->rootFolder->getUserFolder($user->getUID());
		$path = $ownerFolder->getRelativePath($file->getPath());
		if ($path === null) {
			$fileId = $file->getId();
			$ownerNode = $fileId === null ? null : $ownerFolder->getFirstNodeById($fileId);
			if ($ownerNode === null) {
				return null;
			}
			$file = $ownerNode;
			$path = $ownerFolder->getRelativePath($ownerNode->getPath());
		}
		if ($path === null) {
			return null;
		}
		// single files shared across servers can end with a trailing slash
		return [$user, $file, rtrim($path, '/')];
	}

	/**
	 * Get the owner of a file and the path of the file relative to the owner's files folder
	 *
	 * @return array{0: string, 1: string}|null
	 * @see self::getVersionOwner()
	 */
	public function getOwnerAndPath(FileInfo $file): ?array {
		$versionOwner = $this->getVersionOwner($file);
		if ($versionOwner === null) {
			return null;
		}
		return [$versionOwner[0]->getUID(), $versionOwner[2]];
	}

	/**
	 * Remember the owner and the owner path of the source of a rename or copy
	 */
	public function setSourcePathAndUser(Node $source): void {
		$this->sourcePathAndUser[$source->getPath()] = $this->getOwnerAndPath($source);
	}

	/**
	 * Get the owner and the owner path remembered for the source of a rename or copy
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public function getSourcePathAndUser(Node $source): ?array {
		$ownerAndPath = $this->sourcePathAndUser[$source->getPath()] ?? null;
		unset($this->sourcePathAndUser[$source->getPath()]);
		return $ownerAndPath;
	}

	/**
	 * get current size of all versions from a given user
	 *
	 * @param string $user user who owns the versions
	 */
	private function getVersionsSize(string $user): int|float {
		try {
			return $this->rootFolder->get('/' . $user . '/files_versions')->getSize();
		} catch (NotFoundException) {
			return 0;
		}
	}

	/**
	 * store a new version of a file.
	 */
	public function store(Node $node) {
		// if the file gets streamed we need to remove the .part extension
		// to get the right target
		$path = $node->getPath();
		if (pathinfo($path, PATHINFO_EXTENSION) === 'part') {
			$path = substr($path, 0, -5);
		}

		// we only handle existing files
		try {
			$file = $this->rootFolder->get($path);
		} catch (NotFoundException) {
			return false;
		}
		if (!$file instanceof File) {
			return false;
		}

		// the node path starts with the user whose files it was accessed through
		$uid = explode('/', $path, 3)[1] ?? '';

		$mount = $file->getMountPoint();
		if ($mount instanceof SharedMount) {
			$ownerFolder = $this->rootFolder->getUserFolder($mount->getShare()->getShareOwner());
			$ownerNode = $ownerFolder->getFirstNodeById($file->getId());
			if ($ownerNode) {
				$file = $ownerNode;
				$uid = $mount->getShare()->getShareOwner();
			}
		}

		$user = $this->userManager->get($uid);

		if (!$user) {
			return false;
		}

		// no use making versions for empty files
		if ($file->getSize() === 0) {
			return false;
		}

		$event = new CreateVersionEvent($file);
		$this->eventDispatcher->dispatchTyped($event);
		$this->eventDispatcher->dispatch('OCA\Files_Versions::createVersion', $event);
		if ($event->shouldCreateVersion() === false) {
			return false;
		}

		$this->versionManager->createVersion($user, $file);
	}

	/**
	 * mark file as deleted so that we can remove the versions if the file is gone
	 */
	public function markDeletedFile(Node $node): void {
		$this->deletedFiles[$node->getPath()] = $this->getOwnerAndPath($node);
	}

	/**
	 * Keep the versions of a file marked as deleted, as they were already moved away, e.g. to the trash bin
	 */
	public function unmarkDeletedFile(Node $node): void {
		unset($this->deletedFiles[$node->getPath()]);
	}

	private function getUserStoragePropagator(string $uid): ?IPropagator {
		try {
			return $this->rootFolder->getUserFolder($uid)->getStorage()->getPropagator();
		} catch (\Exception) {
			return null;
		}
	}

	/**
	 * Delete a version from the storage and cache
	 *
	 * @param string $uid owner of the version
	 * @param string $path path of the version, relative to the owner's files_versions folder
	 */
	protected function deleteVersion(string $uid, string $path): void {
		try {
			$this->rootFolder->get('/' . $uid . '/files_versions/' . ltrim($path, '/'))->delete();
		} catch (NotFoundException) {
		}
	}

	/**
	 * @param string $versionPath path of the version file relative to the versions folder of $uid
	 */
	private function emitBeforeVersionDeleted(string $uid, string $versionPath, VersionDeletionTrigger $trigger): void {
		\OC_Hook::emit('\OCP\Versions', 'preDelete', ['path' => $versionPath, 'trigger' => $trigger->value]);
		[$path, $revision] = $this->splitVersionPath($versionPath);
		$this->eventDispatcher->dispatchTyped(new BeforeVersionDeletedEvent($uid, $path, $revision, $trigger));
	}

	/**
	 * @param string $versionPath path of the version file relative to the versions folder of $uid
	 */
	private function emitVersionDeleted(string $uid, string $versionPath, VersionDeletionTrigger $trigger): void {
		\OC_Hook::emit('\OCP\Versions', 'delete', ['path' => $versionPath, 'trigger' => $trigger->value]);
		[$path, $revision] = $this->splitVersionPath($versionPath);
		$this->eventDispatcher->dispatchTyped(new VersionDeletedEvent($uid, $path, $revision, $trigger));
	}

	/**
	 * Split the path of a version file into the path of the versioned file and the revision
	 *
	 * @return array{0: string, 1: int}
	 */
	private function splitVersionPath(string $versionPath): array {
		$versionsBegin = (int)strrpos($versionPath, '.v');
		return ['/' . ltrim(substr($versionPath, 0, $versionsBegin), '/'), (int)substr($versionPath, $versionsBegin + 2)];
	}

	/**
	 * Remove the named versions, and the versions that might be named, from a list of versions of files of a user
	 *
	 * @param array<string, array{path: string, version: int|string, ...}> $versions
	 * @return array{0: array<string, array{path: string, version: int|string, ...}>, 1: array<string, VersionEntity>, 2: array<string, true>} the remaining versions, their database entries by version path, and the paths of the deleted files among them
	 */
	private function withoutNamedVersions(string $uid, array $versions): array {
		$userFolder = $this->rootFolder->getUserFolder($uid);
		$entitiesByFile = [];
		$entities = [];
		$deletedFiles = [];
		foreach ($versions as $key => $version) {
			$path = $version['path'];
			if (!array_key_exists($path, $entitiesByFile)) {
				$entitiesByFile[$path] = [];
				try {
					foreach ($this->versionsMapper->findAllVersionsForFileId($userFolder->get($path)->getId()) as $entity) {
						$entitiesByFile[$path][$entity->getTimestamp()] = $entity;
					}
				} catch (NotFoundException) {
					// the versions of a deleted file can't be named
					$deletedFiles[$path] = true;
				} catch (StorageNotAvailableException|StorageInvalidException) {
					// the versions might be named, keep them until the storage is back
					$entitiesByFile[$path] = null;
				}
			}
			if ($entitiesByFile[$path] === null) {
				unset($versions[$key]);
				continue;
			}

			$entity = $entitiesByFile[$path][(int)$version['version']] ?? null;
			if ($entity === null) {
				continue;
			}
			$label = $entity->getMetadataValue('label');
			if ($label !== null && $label !== '') {
				unset($versions[$key]);
				continue;
			}
			$entities[$path . '.v' . $version['version']] = $entity;
		}
		return [$versions, $entities, $deletedFiles];
	}

	/**
	 * Delete an expired version with its database entry
	 *
	 */
	private function deleteExpiredVersion(string $uid, string $versionPath, ?VersionEntity $versionEntity, VersionDeletionTrigger $trigger): void {
		$this->emitBeforeVersionDeleted($uid, $versionPath, $trigger);
		try {
			$this->deleteVersion($uid, $versionPath);
		} catch (NotPermittedException $e) {
			$this->logger->error('Missing permissions to delete version for user {uid}: {path}', ['uid' => $uid, 'path' => $versionPath, 'app' => 'files_versions', 'exception' => $e]);
			return;
		}
		if ($versionEntity !== null) {
			$this->versionsMapper->delete($versionEntity);
		}
		$this->emitVersionDeleted($uid, $versionPath, $trigger);
	}

	/**
	 * Get the file holding a version of a file
	 *
	 * @param string $path path of the versioned file relative to the files folder of $uid
	 * @throws NotFoundException
	 */
	public function getVersionFile(string $uid, string $path, int|string $revision): File {
		$file = $this->rootFolder->get('/' . $uid . '/' . self::VERSIONS_ROOT . ltrim($path, '/') . '.v' . $revision);
		if (!$file instanceof File) {
			throw new NotFoundException('Version ' . $revision . ' of ' . $path . ' not found');
		}
		return $file;
	}

	/**
	 * Delete versions of a file once the file itself is gone
	 */
	public function delete(Node $node): void {
		$ownerAndPath = $this->deletedFiles[$node->getPath()] ?? null;
		unset($this->deletedFiles[$node->getPath()]);
		if ($ownerAndPath === null || $this->rootFolder->nodeExists($node->getPath())) {
			return;
		}
		[$uid, $filename] = $ownerAndPath;

		$versions = $this->getVersions($uid, $filename);
		if (empty($versions)) {
			return;
		}
		$propagator = $this->getUserStoragePropagator($uid);
		$propagator?->beginBatch();
		try {
			foreach ($versions as $v) {
				$versionPath = $filename . '.v' . $v['version'];
				$this->emitBeforeVersionDeleted($uid, $versionPath, VersionDeletionTrigger::Deleted);
				$this->deleteVersion($uid, $versionPath);
				$this->emitVersionDeleted($uid, $versionPath, VersionDeletionTrigger::Deleted);
			}
		} finally {
			$propagator?->commitBatch();
		}
	}

	/**
	 * Delete a version of a file
	 */
	public function deleteRevision(FileInfo $sourceFile, int $revision): void {
		$ownerAndPath = $this->getOwnerAndPath($sourceFile);
		if ($ownerAndPath === null) {
			return;
		}
		[$uid, $filename] = $ownerAndPath;
		$versionPath = $filename . '.v' . $revision;
		$this->emitBeforeVersionDeleted($uid, $versionPath, VersionDeletionTrigger::Deleted);
		$this->deleteVersion($uid, $versionPath);
		$this->emitVersionDeleted($uid, $versionPath, VersionDeletionTrigger::Deleted);
	}

	/**
	 * Rename or copy the versions of a renamed or copied file or folder
	 *
	 * @param string $operation can be 'copy' or 'rename'
	 */
	public function renameOrCopy(Node $source, Node $target, string $operation) {
		// it was a upload of a existing file if no old path exists
		// in this case the pre-hook already called the store method and we can
		// stop here
		$sourceOwnerAndPath = $this->getSourcePathAndUser($source);
		if ($sourceOwnerAndPath === null) {
			return true;
		}
		$targetOwnerAndPath = $this->getOwnerAndPath($target);
		if ($targetOwnerAndPath === null) {
			return true;
		}
		[$sourceOwner, $sourcePath] = $sourceOwnerAndPath;
		[$targetOwner, $targetPath] = $targetOwnerAndPath;

		$sourcePath = ltrim($sourcePath, '/');
		$targetPath = ltrim($targetPath, '/');

		$move = $operation === 'rename';
		try {
			$targetIsFolder = $this->rootFolder->getUserFolder($targetOwner)->get($targetPath) instanceof Folder;
		} catch (NotFoundException) {
			$targetIsFolder = false;
		}
		$sourceVersionsPath = '/' . $sourceOwner . '/files_versions/' . $sourcePath;

		if ($targetIsFolder) {
			try {
				$sourceVersions = $this->rootFolder->get($sourceVersionsPath);
			} catch (NotFoundException) {
				$sourceVersions = null;
			}
			if ($sourceVersions instanceof Folder) {
				$targetParent = $this->getVersionsFolderForFile($targetOwner, $targetPath);
				$this->copyOrMoveNode($sourceVersions, $targetParent, basename($targetPath), $move);
			}
		} elseif ($versions = $this->getVersions($sourceOwner, '/' . $sourcePath)) {
			$targetParent = $this->getVersionsFolderForFile($targetOwner, $targetPath);
			foreach ($versions as $v) {
				try {
					$version = $this->getVersionFile($sourceOwner, $sourcePath, $v['version']);
				} catch (NotFoundException) {
					continue;
				}
				$this->copyOrMoveNode($version, $targetParent, basename($targetPath) . '.v' . $v['version'], $move);
			}
		}

		// if we moved versions directly for a file, schedule expiration check for that file
		if (!$targetIsFolder) {
			$this->scheduleExpire($targetOwner, $targetPath);
		}
	}

	/**
	 * Rollback to an old version of a file.
	 *
	 * @param string $file file name
	 * @param int $revision revision timestamp
	 * @return bool
	 */
	public function rollback(string $file, int $revision, IUser $user) {
		$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		try {
			$node = $userFolder->get($file);
		} catch (NotFoundException) {
			return false;
		}

		// check if user has the permissions to revert a version
		if (!$node instanceof File || !$node->isUpdateable()) {
			return false;
		}

		$versionsFolder = $this->getVersionsFolderForFile($user->getUID(), $file);
		try {
			$versionToRestore = $versionsFolder->get($node->getName() . '.v' . $revision);
		} catch (NotFoundException) {
			return false;
		}
		if (!$versionToRestore instanceof File) {
			return false;
		}

		//first create a new version
		$versionCreated = false;
		$currentVersionName = $node->getName() . '.v' . $node->getMTime();
		if (!$versionsFolder->nodeExists($currentVersionName)) {
			$this->copyOrMoveNode($node, $versionsFolder, $currentVersionName, false);
			$versionCreated = true;
		}

		// Restore encrypted version of the old file for the newly restored file
		// This has to happen manually here since the file is manually copied below
		$versionCacheEntry = $versionToRestore->getStorage()->getCache()->get($versionToRestore->getInternalPath());
		if ($versionCacheEntry === false) {
			return false;
		}
		$oldVersion = isset($versionCacheEntry['encryptedVersion']) ? (int)$versionCacheEntry['encryptedVersion'] : 1;
		$node->getStorage()->getCache()->update(
			$node->getId(), [
				'encrypted' => $oldVersion,
				'encryptedVersion' => $oldVersion,
				'size' => $versionCacheEntry['size'],
				'unencrypted_size' => $versionCacheEntry['unencrypted_size'],
			]
		);

		// rollback
		if ($this->copyFileContents($versionToRestore, $node)) {
			$node->touch($revision);
			$this->scheduleExpire($user->getUID(), $file);

			return true;
		} elseif ($versionCreated) {
			$this->deleteVersion($user->getUID(), dirname('/' . ltrim($file, '/')) . '/' . $currentVersionName);
		}

		return false;
	}

	/**
	 * Stream copy file contents from $sourceNode to $targetNode
	 *
	 * @return bool true for success, false otherwise
	 */
	private function copyFileContents(File $sourceNode, File $targetNode): bool {
		$storage1 = $sourceNode->getStorage();
		$versionPath1 = $sourceNode->getInternalPath();
		$storage2 = $targetNode->getStorage();
		$versionPath2 = $targetNode->getInternalPath();

		$sourceNode->lock(ILockingProvider::LOCK_EXCLUSIVE);
		$targetNode->lock(ILockingProvider::LOCK_EXCLUSIVE);

		try {
			// TODO add a proper way of overwriting a file while maintaining file ids
			if ($storage1->instanceOfStorage(ObjectStoreStorage::class)
				|| $storage2->instanceOfStorage(ObjectStoreStorage::class)
			) {
				$source = $storage1->fopen($versionPath1, 'r');
				$result = $source !== false;
				if ($result) {
					if ($storage2->instanceOfStorage(IWriteStreamStorage::class)) {
						/** @var IWriteStreamStorage $storage2 */
						$storage2->writeStream($versionPath2, $source);
					} else {
						$target = $storage2->fopen($versionPath2, 'w');
						$result = $target !== false;
						if ($result) {
							$result = stream_copy_to_stream($source, $target);
							if ($result !== false) {
								$result = true;
							}
						}
						// explicit check as S3 library closes streams already
						if (is_resource($target)) {
							fclose($target);
						}
					}
				}
				// explicit check as S3 library closes streams already
				if (is_resource($source)) {
					fclose($source);
				}

				if ($result !== false) {
					$storage1->unlink($versionPath1);
				}
			} else {
				$result = $storage2->moveFromStorage($storage1, $versionPath1, $versionPath2);
			}
			if ($result !== false) {
				$storage1->getUpdater()->remove($versionPath1);
			}
		} finally {
			$sourceNode->unlock(ILockingProvider::LOCK_EXCLUSIVE);
			$targetNode->unlock(ILockingProvider::LOCK_EXCLUSIVE);
		}

		return ($result !== false);
	}

	/**
	 * Get the versions of a file, newest first
	 *
	 * @param string $uid owner of the file
	 * @param string $filename path of the file relative to the files folder of $uid
	 * @return array<string, array{version: string, path: string, size: int|float, mimetype: string}> versions by version path
	 */
	public function getVersions(string $uid, string $filename): array {
		$filename = Filesystem::normalizePath('/' . $filename);
		if ($filename === '/') {
			return [];
		}
		$mimetype = $this->mimeTypeDetector->detectPath($filename);
		return array_map(fn (array $version): array => $version + ['mimetype' => $mimetype], $this->findVersions($uid, $filename));
	}

	/**
	 * Expire the versions older than the maximum retention time, and the versions of deleted files
	 *
	 * @param string $uid
	 */
	public function expireOlderThanMaxForUser($uid) {
		$threshold = $this->expiration->getMaxAgeAsTimestamp();
		if (!$threshold) {
			return;
		}

		[$versions, $versionEntities, $deletedFiles] = $this->withoutNamedVersions($uid, $this->getAllVersions($uid));
		$versions = array_filter($versions, fn (array $version): bool => (int)$version['version'] < $threshold || isset($deletedFiles[$version['path']]));

		$propagator = $this->getUserStoragePropagator($uid);
		$propagator?->beginBatch();
		try {
			foreach (array_keys($versions) as $versionPath) {
				$this->deleteExpiredVersion($uid, $versionPath, $versionEntities[$versionPath] ?? null, VersionDeletionTrigger::Retention);
			}
		} finally {
			$propagator?->commitBatch();
		}
	}

	/**
	 * Get the versions of all files of a user, newest first
	 *
	 * @return array<string, array{version: string, path: string, size: int|float}> versions by version path
	 */
	private function getAllVersions(string $uid): array {
		return $this->findVersions($uid);
	}

	/**
	 * Find the versions of one file, or of all files of a user, newest first
	 *
	 * The file cache is queried directly, as loading a node for each version is several times slower.
	 *
	 * @param ?string $filename normalized path of the file relative to the files folder of $uid, null for all files
	 * @return array<string, array{version: string, path: string, size: int|float}> versions by version path
	 */
	private function findVersions(string $uid, ?string $filename = null): array {
		try {
			$folder = $this->rootFolder->get(Filesystem::normalizePath('/' . $uid . '/' . self::VERSIONS_ROOT . ($filename === null ? '' : dirname($filename))));
		} catch (NotFoundException) {
			return [];
		}
		if (!$folder instanceof Folder) {
			return [];
		}

		$storagePath = $folder->getInternalPath();
		$storagePrefix = $storagePath === '' ? '' : $storagePath . '/';
		// path of the folder relative to the versions folder
		$folderPath = $filename === null ? '' : rtrim(dirname($filename), '/');

		$query = $this->connection->getQueryBuilder();
		$query->select('f.name', 'f.path', 'f.size', 'f.unencrypted_size', 'f.encrypted')
			->from('filecache', 'f')
			->where($query->expr()->eq('f.storage', $query->createNamedParameter($folder->getStorage()->getCache()->getNumericStorageId(), IQueryBuilder::PARAM_INT)));
		if ($filename === null) {
			$query->innerJoin('f', 'mimetypes', 'm', $query->expr()->eq('f.mimetype', 'm.id'))
				->andWhere($query->expr()->like('f.path', $query->createNamedParameter($this->connection->escapeLikeParameter($storagePrefix) . '%')))
				->andWhere($query->expr()->neq('m.mimetype', $query->createNamedParameter(FileInfo::MIMETYPE_FOLDER)));
		} else {
			$query->andWhere($query->expr()->eq('f.parent', $query->createNamedParameter($folder->getId(), IQueryBuilder::PARAM_INT)))
				->andWhere($query->expr()->like('f.name', $query->createNamedParameter($this->connection->escapeLikeParameter(basename($filename) . '.v') . '%')));
		}
		$result = $query->executeQuery();

		$versions = [];
		while ($row = $result->fetch()) {
			$versionPath = $folderPath . '/' . substr((string)$row['path'], strlen($storagePrefix));
			$versionsBegin = strrpos($versionPath, '.v');
			if ($versionsBegin === false) {
				continue;
			}
			$path = substr($versionPath, 0, $versionsBegin);
			// the database can compare names case-insensitively, and the name of another file can start with the same name
			if ($filename !== null && $path !== $filename) {
				continue;
			}
			$revision = substr($versionPath, $versionsBegin + 2);
			if (!ctype_digit($revision)) {
				$this->logger->error('Version file {path} has incorrect name format', ['path' => $versionPath, 'app' => 'files_versions']);
				continue;
			}
			$versions[$versionPath] = [
				'version' => $revision,
				'path' => $path,
				'size' => Util::numericToNumber($row['encrypted'] ? $row['unencrypted_size'] : $row['size']),
			];
		}
		$result->closeCursor();

		uasort($versions, fn (array $a, array $b): int => (int)$b['version'] <=> (int)$a['version']);
		return $versions;
	}

	/**
	 * get list of files we want to expire
	 * @param array $versions list of versions
	 * @param integer $time
	 * @param bool $quotaExceeded is versions storage limit reached
	 * @return array containing the list of to deleted versions and the size of them
	 */
	protected function getExpireList($time, $versions, $quotaExceeded = false) {

		if ($this->expiration->shouldAutoExpire()) {
			// Exclude versions that are newer than the minimum age from the auto expiration logic.
			$minAge = $this->expiration->getMinAgeAsTimestamp();
			if ($minAge !== false) {
				$versionsToAutoExpire = array_filter($versions, fn ($version) => $version['version'] < $minAge);
			} else {
				$versionsToAutoExpire = $versions;
			}

			[$toDelete, $size] = $this->getAutoExpireList($time, $versionsToAutoExpire);
		} else {
			$size = 0;
			$toDelete = [];  // versions we want to delete
		}

		foreach ($versions as $key => $version) {
			if (!is_numeric($version['version'])) {
				$this->logger->error(
					'Found a non-numeric timestamp version: ' . json_encode($version),
					['app' => 'files_versions']);
				continue;
			}
			if ($this->expiration->isExpired((int)($version['version']), $quotaExceeded) && !isset($toDelete[$key])) {
				$size += $version['size'];
				$toDelete[$key] = $version['path'] . '.v' . $version['version'];
			}
		}

		return [$toDelete, $size];
	}

	/**
	 * get list of files we want to expire
	 * @param array $versions list of versions
	 * @param integer $time
	 * @return array containing the list of to deleted versions and the size of them
	 */
	protected function getAutoExpireList($time, $versions) {
		$size = 0;
		$toDelete = [];  // versions we want to delete

		$interval = 1;
		$step = self::MAX_VERSIONS_PER_INTERVAL[$interval]['step'];
		$nextInterval = $time - self::MAX_VERSIONS_PER_INTERVAL[$interval]['intervalEndsAfter'];

		$firstVersion = reset($versions);

		if ($firstVersion === false) {
			return [$toDelete, $size];
		}

		$firstKey = key($versions);
		$prevTimestamp = $firstVersion['version'];
		$nextVersion = $firstVersion['version'] - $step;
		unset($versions[$firstKey]);

		foreach ($versions as $key => $version) {
			$newInterval = true;
			while ($newInterval) {
				if ($nextInterval === -1 || $prevTimestamp > $nextInterval) {
					if ($version['version'] > $nextVersion) {
						//distance between two version too small, mark to delete
						$toDelete[$key] = $version['path'] . '.v' . $version['version'];
						$size += $version['size'];
						$this->logger->info('Mark to expire ' . $version['path'] . ' next version should be ' . $nextVersion . ' or smaller. (prevTimestamp: ' . $prevTimestamp . '; step: ' . $step, ['app' => 'files_versions']);
					} else {
						$nextVersion = $version['version'] - $step;
						$prevTimestamp = $version['version'];
					}
					$newInterval = false; // version checked so we can move to the next one
				} else { // time to move on to the next interval
					$interval++;
					if ($interval > count(self::MAX_VERSIONS_PER_INTERVAL)) {
						/* Should never happen, as last interval has -1 as nextInterval */
						throw new \Exception('MAX_VERSIONS_PER_INTERVAL is malformed or there is a logic issue');
					}
					$step = self::MAX_VERSIONS_PER_INTERVAL[$interval]['step'];
					$nextVersion = $prevTimestamp - $step;
					if (self::MAX_VERSIONS_PER_INTERVAL[$interval]['intervalEndsAfter'] === -1) {
						$nextInterval = -1;
					} else {
						$nextInterval = $time - self::MAX_VERSIONS_PER_INTERVAL[$interval]['intervalEndsAfter'];
					}
					$newInterval = true; // we changed the interval -> check same version with new interval
				}
			}
		}

		return [$toDelete, $size];
	}

	/**
	 * Schedule versions expiration for the given file
	 *
	 * @param string $uid owner of the file
	 * @param string $fileName file/folder for which to schedule expiration
	 */
	public function scheduleExpire($uid, $fileName) {
		// let the admin disable auto expire
		if ($this->expiration->isEnabled()) {
			$command = new Expire($uid, $fileName);
			$this->bus->push($command);
		}
	}

	/**
	 * Expire versions which exceed the quota.
	 *
	 * This will setup the filesystem for the given user but will not
	 * tear it down afterwards.
	 *
	 * @param string $filename path to file to expire
	 * @param string $uid user for which to expire the version
	 * @return bool|int|null
	 * @throws UserNotFoundException
	 */
	public function expire($filename, $uid) {

		if ($this->expiration->isEnabled()) {
			// get available disk space for user
			$user = $this->userManager->get($uid);
			if (is_null($user)) {
				$this->logger->error('Backends provided no user object for ' . $uid, ['app' => 'files_versions']);
				throw new NoUserException('Backends provided no user object for ' . $uid);
			}

			$this->setupManager->setupForUser($user);

			try {
				if (!$this->rootFolder->getUserFolder($uid)->nodeExists($filename)) {
					return false;
				}
			} catch (StorageNotAvailableException $e) {
				// if we can't check that the file hasn't been deleted we can only assume that it hasn't
				// note that this `StorageNotAvailableException` is about the file the versions originate from,
				// not the storage that the versions are stored on
			}

			if (empty($filename)) {
				// file maybe renamed or deleted
				return false;
			}
			$softQuota = true;
			$quota = $user->getQuota();
			if ($quota === 'none') {
				$quota = $this->rootFolder->getUserFolder($uid)->getFreeSpace();
				$softQuota = false;
			} else {
				$quota = Util::computerFileSize($quota);
			}

			// make sure that we have the current size of the version history
			$versionsSize = $this->getVersionsSize($uid);

			// calculate available space for version history
			// subtract size of files and current versions size from quota
			if ($quota >= 0) {
				if ($softQuota) {
					$userFolder = $this->rootFolder->getUserFolder($uid);
					$free = $quota - $userFolder->getSize(false); // remaining free space for user
					if ($free > 0) {
						$availableSpace = ($free * self::DEFAULTMAXSIZE / 100) - $versionsSize; // how much space can be used for versions
					} else {
						$availableSpace = $free - $versionsSize;
					}
				} else {
					$availableSpace = $quota;
				}
			} else {
				$availableSpace = PHP_INT_MAX;
			}

			// named versions are never expired
			[$allVersions, $versionEntities] = $this->withoutNamedVersions($uid, $this->getVersions($uid, $filename));

			$time = time();
			[$toDelete, $sizeOfDeletedVersions] = $this->getExpireList($time, $allVersions, $availableSpace <= 0);

			// if still not enough free space we rearrange the versions from all files
			if ($availableSpace + $sizeOfDeletedVersions <= 0) {
				[$allVersions, $versionEntities] = $this->withoutNamedVersions($uid, $this->getAllVersions($uid));
				$versionsByFile = [];
				foreach ($allVersions as $key => $version) {
					$versionsByFile[$version['path']][$key] = $version;
				}

				$toDelete = [];
				$sizeOfDeletedVersions = 0;
				foreach ($versionsByFile as $versions) {
					[$toDeleteNew, $size] = $this->getExpireList($time, $versions, true);
					$toDelete = array_merge($toDelete, $toDeleteNew);
					$sizeOfDeletedVersions += $size;
				}
			}
			$availableSpace = $availableSpace + $sizeOfDeletedVersions;
			$versionsSize = $versionsSize - $sizeOfDeletedVersions;

			$propagator = $this->getUserStoragePropagator($uid);
			$propagator?->beginBatch();
			try {
				foreach ($toDelete as $key => $path) {
					$this->deleteExpiredVersion($uid, $path, $versionEntities[$path] ?? null, VersionDeletionTrigger::Quota);
					unset($allVersions[$key]); // update array with the versions we keep
					$this->logger->info('Expire: ' . $path, ['app' => 'files_versions']);
				}

				// Check if enough space is available after versions are rearranged.
				// If not we delete the oldest versions until we meet the size limit for versions,
				// but always keep the two latest versions
				$oldestVersions = array_reverse(array_slice($allVersions, 2, null, true), true);
				foreach ($oldestVersions as $version) {
					if ($availableSpace >= 0) {
						break;
					}
					$versionPath = $version['path'] . '.v' . $version['version'];
					$this->deleteExpiredVersion($uid, $versionPath, $versionEntities[$versionPath] ?? null, VersionDeletionTrigger::Quota);
					$this->logger->info('running out of space! Delete oldest version: ' . $versionPath, ['app' => 'files_versions']);
					$versionsSize -= $version['size'];
					$availableSpace += $version['size'];
				}
			} finally {
				$propagator?->commitBatch();
			}

			return $versionsSize; // finally return the new size of the version history
		}

		return false;
	}

	/**
	 * Get the folder inside files_versions that holds the versions of a file,
	 * creating it if it is missing.
	 *
	 * @param string $filename path to a file, relative to the user's "files" folder
	 * @throws NotPermittedException if a file is in the way of the folder
	 */
	public function getVersionsFolderForFile(string $uid, string $filename): Folder {
		$folder = $this->rootFolder->getUserFolder($uid)->getParent();
		$dirname = trim(dirname($filename), '/');
		try {
			$versionsFolder = $folder->get('files_versions' . ($dirname === '' || $dirname === '.' ? '' : '/' . $dirname));
			if ($versionsFolder instanceof Folder) {
				return $versionsFolder;
			}
		} catch (NotFoundException) {
		}

		foreach (explode('/', 'files_versions/' . trim(dirname($filename), '/')) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			try {
				$child = $folder->get($part);
			} catch (NotFoundException) {
				$child = $folder->newFolder($part);
			}
			if (!$child instanceof Folder) {
				throw new NotPermittedException('Can not create versions folder for ' . $filename . ', a file with the same name exists');
			}
			$folder = $child;
		}
		return $folder;
	}

	/**
	 * Copy or move a file or folder of versions
	 */
	public function copyOrMoveNode(FileInfo $source, Folder $targetParent, string $targetName, bool $move): bool {
		$targetPath = $targetParent->getPath() . '/' . $targetName;
		try {
			$node = $source instanceof Node ? $source : $this->rootFolder->get($source->getPath());
			if ($move) {
				$node->move($targetPath);
			} else {
				$node->copy($targetPath);
			}
			return true;
		} catch (NotFoundException|NotPermittedException) {
			return false;
		}
	}
}
