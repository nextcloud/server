<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Versions\Service;

use OC\Files\Filesystem;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Search\SearchBinaryOperator;
use OC\Files\Search\SearchComparison;
use OC\Files\Search\SearchOrder;
use OC\Files\Search\SearchQuery;
use OCA\Files_Sharing\SharedMount;
use OCA\Files_Versions\BackgroundJob\ExpireFileVersions;
use OCA\Files_Versions\Events\BeforeVersionDeletedEvent;
use OCA\Files_Versions\Events\CreateVersionEvent;
use OCA\Files_Versions\Events\VersionDeletedEvent;
use OCA\Files_Versions\Events\VersionDeletionTrigger;
use OCA\Files_Versions\Expiration;
use OCA\Files_Versions\Versions\IVersionManager;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IPropagator;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\Files\Search\ISearchComparison;
use OCP\Files\Search\ISearchOrder;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IWriteStreamStorage;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/**
 * Stores, moves, lists and deletes the versions of the files of the users
 *
 * @psalm-type VersionInfo = array{version: string, path: string, size: int|float, ...}
 * @psalm-suppress ClassMustBeFinal For unit tests
 */
class VersionsService {
	public const bool DEFAULTENABLED = true;

	public const string VERSIONS_ROOT = 'files_versions/';

	private const int BATCH_SIZE = 1000;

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

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IVersionManager $versionManager,
		private readonly Expiration $expiration,
		private readonly IJobList $jobList,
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
		if (!$user instanceof IUser || $file->getStorage()->instanceOfStorage(ISharedStorage::class)) {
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
			if (!$ownerNode instanceof Node) {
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
	 * store a new version of a file.
	 *
	 * @return bool whether a version was stored
	 */
	public function store(Node $node): bool {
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
			if ($ownerNode instanceof Node) {
				$file = $ownerNode;
				$uid = $mount->getShare()->getShareOwner();
			}
		}

		$user = $this->userManager->get($uid);

		if (!$user instanceof IUser) {
			return false;
		}

		// no use making versions for empty files
		if ($file->getSize() === 0) {
			return false;
		}

		$event = new CreateVersionEvent($file);
		$this->eventDispatcher->dispatchTyped($event);
		/** @psalm-suppress DeprecatedMethod Apps listening to the event by name */
		$this->eventDispatcher->dispatch('OCA\Files_Versions::createVersion', $event);
		if ($event->shouldCreateVersion() === false) {
			return false;
		}

		$this->versionManager->createVersion($user, $file);
		return true;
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

	public function getUserStoragePropagator(string $uid): ?IPropagator {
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
	 * @return bool whether there was a version to delete
	 */
	private function deleteVersionFile(string $uid, string $path): bool {
		try {
			$this->rootFolder->get('/' . $uid . '/files_versions/' . ltrim($path, '/'))->delete();
			return true;
		} catch (NotFoundException) {
			return false;
		}
	}

	/**
	 * Delete a version, announcing it to the legacy hooks and the version deletion events
	 *
	 * The deletion is only reported as done when there was a version file to delete.
	 *
	 * @param string $versionPath path of the version file relative to the versions folder of $uid
	 * @throws NotPermittedException
	 * @throws \InvalidArgumentException if $versionPath is not the path of a version
	 */
	public function deleteVersion(string $uid, string $versionPath, VersionDeletionTrigger $trigger): void {
		[$path, $revision] = $this->splitVersionPath($versionPath);
		\OC_Hook::emit('\OCP\Versions', 'preDelete', ['path' => $versionPath, 'trigger' => $trigger->value]);
		$this->eventDispatcher->dispatchTyped(new BeforeVersionDeletedEvent($uid, $path, $revision, $trigger));
		if (!$this->deleteVersionFile($uid, $versionPath)) {
			return;
		}
		\OC_Hook::emit('\OCP\Versions', 'delete', ['path' => $versionPath, 'trigger' => $trigger->value]);
		$this->eventDispatcher->dispatchTyped(new VersionDeletedEvent($uid, $path, $revision, $trigger));
	}

	/**
	 * Split the path of a version file into the path of the versioned file and the revision
	 *
	 * @return array{0: string, 1: int}
	 * @throws \InvalidArgumentException if $versionPath is not the path of a version
	 */
	private function splitVersionPath(string $versionPath): array {
		$versionsBegin = strrpos($versionPath, '.v');
		if ($versionsBegin === false) {
			throw new \InvalidArgumentException('Not the path of a version: ' . $versionPath);
		}
		return ['/' . ltrim(substr($versionPath, 0, $versionsBegin), '/'), (int)substr($versionPath, $versionsBegin + 2)];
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
		if ($versions === []) {
			return;
		}
		$propagator = $this->getUserStoragePropagator($uid);
		$propagator?->beginBatch();
		try {
			foreach ($versions as $v) {
				$versionPath = $filename . '.v' . $v['version'];
				$this->deleteVersion($uid, $versionPath, VersionDeletionTrigger::Deleted);
			}
		} finally {
			$propagator?->commitBatch();
		}
	}

	/**
	 * Delete a version of a file
	 *
	 * @throws NotFoundException if the owner of the versions of the file can't be found
	 */
	public function deleteRevision(FileInfo $sourceFile, int $revision): void {
		$ownerAndPath = $this->getOwnerAndPath($sourceFile);
		if ($ownerAndPath === null) {
			throw new NotFoundException('No owner found for the versions of ' . $sourceFile->getPath());
		}
		[$uid, $filename] = $ownerAndPath;
		$versionPath = $filename . '.v' . $revision;
		$this->deleteVersion($uid, $versionPath, VersionDeletionTrigger::Deleted);
	}

	/**
	 * Rename or copy the versions of a renamed or copied file or folder
	 *
	 * @param string $operation can be 'copy' or 'rename'
	 */
	public function renameOrCopy(Node $source, Node $target, string $operation): void {
		// it was a upload of a existing file if no old path exists
		// in this case the pre-hook already called the store method and we can
		// stop here
		$sourceOwnerAndPath = $this->getSourcePathAndUser($source);
		if ($sourceOwnerAndPath === null) {
			return;
		}
		$targetOwnerAndPath = $this->getOwnerAndPath($target);
		if ($targetOwnerAndPath === null) {
			return;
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
	 */
	public function rollback(string $file, int $revision, IUser $user): bool {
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
		}

		if ($versionCreated) {
			$this->deleteVersionFile($user->getUID(), dirname('/' . ltrim($file, '/')) . '/' . $currentVersionName);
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

				if ($result) {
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
	 * Get the versions of all files of a user, newest first
	 *
	 * @return array<string, array{version: string, path: string, size: int|float}> versions by version path
	 */
	public function getAllVersions(string $uid): array {
		$versions = [];
		foreach ($this->getAllVersionsInBatches($uid) as $batch) {
			$versions += $batch;
		}
		return $this->sortNewestFirst($versions);
	}

	/**
	 * Get the versions of all files of a user in batches, in no particular order
	 *
	 * The versions of a batch can be deleted before the next one is read.
	 *
	 * @param positive-int $batchSize
	 * @return \Generator<int, array<string, array{version: string, path: string, size: int|float}>> versions by version path
	 */
	public function getAllVersionsInBatches(string $uid, int $batchSize = self::BATCH_SIZE): \Generator {
		$folder = $this->getVersionsFolder($uid, '');
		if (!$folder instanceof Folder) {
			return;
		}

		$cache = $folder->getStorage()->getCache();
		$lastFileId = 0;
		while (true) {
			$search = new SearchBinaryOperator(ISearchBinaryOperator::OPERATOR_AND, [
				new SearchComparison(ISearchComparison::COMPARE_GREATER_THAN, 'fileid', $lastFileId),
				new SearchComparison(ISearchComparison::COMPARE_LIKE, 'path', $this->connection->escapeLikeParameter($this->getStoragePrefix($folder)) . '%'),
				new SearchBinaryOperator(ISearchBinaryOperator::OPERATOR_NOT, [
					new SearchComparison(ISearchComparison::COMPARE_EQUAL, 'mimetype', FileInfo::MIMETYPE_FOLDER),
				]),
			]);
			$entries = $cache->searchQuery(new SearchQuery($search, $batchSize, 0, [new SearchOrder(ISearchOrder::DIRECTION_ASCENDING, 'fileid')]));
			$lastEntry = end($entries);
			if ($lastEntry === false) {
				return;
			}
			$lastFileId = $lastEntry->getId();
			yield $this->getVersionsFromEntries($entries, $folder, '');
		}
	}

	/**
	 * Find the versions of one file, newest first
	 *
	 * The file cache is searched directly, as loading a node for each version is several times slower.
	 *
	 * @param string $filename normalized path of the file relative to the files folder of $uid
	 * @return array<string, array{version: string, path: string, size: int|float}> versions by version path
	 */
	private function findVersions(string $uid, string $filename): array {
		$folder = $this->getVersionsFolder($uid, dirname($filename));
		if (!$folder instanceof Folder) {
			return [];
		}

		$search = new SearchBinaryOperator(ISearchBinaryOperator::OPERATOR_AND, [
			new SearchComparison(ISearchComparison::COMPARE_EQUAL, 'parent', $folder->getId()),
			new SearchComparison(ISearchComparison::COMPARE_LIKE, 'name', $this->connection->escapeLikeParameter(basename($filename) . '.v') . '%'),
		]);
		$entries = $folder->getStorage()->getCache()->searchQuery(new SearchQuery($search, 0, 0, []));

		$versions = $this->getVersionsFromEntries($entries, $folder, rtrim(dirname($filename), '/'));
		// the database can compare names case-insensitively, and the name of another file can start with the same name
		$versions = array_filter($versions, fn (array $version): bool => $version['path'] === $filename);
		return $this->sortNewestFirst($versions);
	}

	/**
	 * @param string $path path relative to the versions folder of $uid
	 */
	private function getVersionsFolder(string $uid, string $path): ?Folder {
		try {
			$folder = $this->rootFolder->get(Filesystem::normalizePath('/' . $uid . '/' . self::VERSIONS_ROOT . $path));
		} catch (NotFoundException) {
			return null;
		}
		return $folder instanceof Folder ? $folder : null;
	}

	private function getStoragePrefix(Folder $folder): string {
		$storagePath = $folder->getInternalPath();
		return $storagePath === '' ? '' : $storagePath . '/';
	}

	/**
	 * @param ICacheEntry[] $entries file cache entries inside of $folder
	 * @param string $folderPath path of $folder relative to the versions folder
	 * @return array<string, array{version: string, path: string, size: int|float}> versions by version path
	 */
	private function getVersionsFromEntries(array $entries, Folder $folder, string $folderPath): array {
		$storagePrefix = $this->getStoragePrefix($folder);
		$versions = [];
		foreach ($entries as $entry) {
			$versionPath = $folderPath . '/' . substr($entry->getPath(), strlen($storagePrefix));
			$versionsBegin = strrpos($versionPath, '.v');
			if ($versionsBegin === false) {
				continue;
			}
			$revision = substr($versionPath, $versionsBegin + 2);
			if (!ctype_digit($revision)) {
				$this->logger->error('Version file {path} has incorrect name format', ['path' => $versionPath, 'app' => 'files_versions']);
				continue;
			}
			$versions[$versionPath] = [
				'version' => $revision,
				'path' => substr($versionPath, 0, $versionsBegin),
				'size' => $entry->getUnencryptedSize(),
			];
		}
		return $versions;
	}

	/**
	 * @param array<string, array{version: string, path: string, size: int|float}> $versions
	 * @return array<string, array{version: string, path: string, size: int|float}>
	 */
	private function sortNewestFirst(array $versions): array {
		uasort($versions, fn (array $a, array $b): int => (int)$b['version'] <=> (int)$a['version']);
		return $versions;
	}

	/**
	 * Schedule versions expiration for the given file
	 *
	 * @param string $uid owner of the file
	 * @param string $fileName file/folder for which to schedule expiration
	 */
	public function scheduleExpire(string $uid, string $fileName): void {
		// let the admin disable auto expire
		if ($this->expiration->isEnabled()) {
			$this->jobList->add(ExpireFileVersions::class, ['uid' => $uid, 'path' => $fileName]);
		}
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
	 * Copy or move a file or folder of versions, skipping sources that are gone and targets that can't be written
	 */
	public function copyOrMoveNode(FileInfo $source, Folder $targetParent, string $targetName, bool $move): void {
		$targetPath = $targetParent->getPath() . '/' . $targetName;
		try {
			$node = $source instanceof Node ? $source : $this->rootFolder->get($source->getPath());
			if ($move) {
				$node->move($targetPath);
			} else {
				$node->copy($targetPath);
			}
		} catch (NotFoundException|NotPermittedException) {
		}
	}
}
