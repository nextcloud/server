<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Trashbin\Trash;

use OC\Files\FileInfo;
use OCA\Files_Trashbin\Db\TrashMetadata;
use OCA\Files_Trashbin\Db\TrashMetadataMapper;
use OCP\Constants;
use OCP\Federation\ICloudIdManager;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\FileInfo as IFileInfo;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Util;

/**
 * Lists the contents of the trash bin with the metadata of the deleted items
 */
class TrashListing {
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly TrashMetadataMapper $metadataMapper,
		private readonly IMimeTypeDetector $mimeTypeDetector,
		private readonly IUserManager $userManager,
		private readonly ICloudIdManager $cloudIdManager,
	) {
	}

	/**
	 * Sort the given file info array.
	 *
	 * @param list<IFileInfo> $files
	 * @return list<IFileInfo>
	 */
	public static function sortFiles(array $files, string $sortAttribute = 'name', bool $sortDescending = false): array {
		$sortFunc = 'compareFileNames';
		if ($sortAttribute === 'mtime') {
			$sortFunc = 'compareTimestamp';
		} elseif ($sortAttribute === 'size') {
			$sortFunc = 'compareSize';
		}
		usort($files, [self::class, $sortFunc]);
		if ($sortDescending) {
			$files = array_reverse($files);
		}
		return $files;
	}

	private static function compareFileNames(IFileInfo $a, IFileInfo $b): int {
		$aType = $a->getType();
		$bType = $b->getType();
		if ($aType === 'dir' && $bType !== 'dir') {
			return -1;
		} elseif ($aType !== 'dir' && $bType === 'dir') {
			return 1;
		}
		return Util::naturalSortCompare($a->getName(), $b->getName());
	}

	private static function compareTimestamp(IFileInfo $a, IFileInfo $b): int {
		return ($a->getMTime() < $b->getMTime()) ? -1 : 1;
	}

	private static function compareSize(IFileInfo $a, IFileInfo $b): int {
		return ($a->getSize() < $b->getSize()) ? -1 : 1;
	}

	/**
	 * Retrieves the contents of a trash bin directory.
	 *
	 * @param string $dir path to the directory inside the trashbin
	 *                    or empty to retrieve the root of the trashbin
	 * @param string $sortAttribute attribute to sort on or empty to disable sorting
	 * @param bool $sortDescending true for descending sort, false otherwise
	 * @return list<IFileInfo>
	 */
	public function getTrashFiles(string $dir, string $user, string $sortAttribute = '', bool $sortDescending = false): array {
		$folder = $this->getTrashDirectory($dir, $user);
		if ($folder === null) {
			return [];
		}

		$result = array_values(array_map(
			fn (ICacheEntry $entry): FileInfo => $this->buildFileInfo($entry, $dir, $folder),
			$folder->getStorage()->getCache()->getFolderContentsById($folder->getId()),
		));

		if ($sortAttribute !== '') {
			return self::sortFiles($result, $sortAttribute, $sortDescending);
		}
		return $result;
	}

	/**
	 * List the items in the root of the trash bin of a user, or in a deleted folder
	 *
	 * @return list<ITrashItem>
	 */
	public function getTrashItems(ITrashBackend $backend, IUser $user, ?ITrashItem $parent = null): array {
		$folder = $this->getTrashDirectory($parent?->getTrashPath() ?? '/', $user->getUID());
		if ($folder === null) {
			return [];
		}
		$entries = array_values($folder->getStorage()->getCache()->getFolderContentsById($folder->getId()));

		if ($parent !== null) {
			return array_map(function (ICacheEntry $entry) use ($backend, $user, $folder, $parent): ITrashItem {
				$fileInfo = $this->buildFileInfo($entry, $parent->getTrashPath(), $folder);
				return new TrashItem(
					$backend,
					$parent->getOriginalLocation() . '/' . $fileInfo->getName(),
					$fileInfo->getMtime(),
					$parent->getTrashPath() . '/' . $entry->getName(),
					$fileInfo,
					$user,
					$parent->getDeletedBy(),
				);
			}, $entries);
		}

		$metadataByFileId = [];
		$metadataByName = [];
		foreach ($this->metadataMapper->findAllForUser($user->getUID()) as $metadata) {
			if ($metadata->fileId !== null) {
				$metadataByFileId[$metadata->fileId] = $metadata;
			} else {
				$metadataByName[$metadata->name][$metadata->getTimestamp()] = $metadata;
			}
		}

		return array_map(function (ICacheEntry $entry) use ($backend, $user, $folder, $metadataByFileId, $metadataByName): ITrashItem {
			$timestamp = self::getDeletionTimestamp($entry->getName(), '/');
			$metadata = $metadataByFileId[$entry->getId()]
				?? $metadataByName[self::getOriginalName($entry->getName(), $timestamp)][(int)$timestamp]
				?? null;
			return $this->buildRootItem($backend, $user, $entry, $folder, $metadata);
		}, $entries);
	}

	/**
	 * Get an item in the root of the trash bin of a user by its name in the trash bin
	 */
	public function getTrashRootItem(ITrashBackend $backend, IUser $user, string $name): ?ITrashItem {
		$trashRoot = $this->getTrashDirectory('/', $user->getUID());
		if ($trashRoot === null) {
			return null;
		}
		try {
			$node = $trashRoot->get($name);
		} catch (NotFoundException|NotPermittedException) {
			return null;
		}

		$timestamp = self::getDeletionTimestamp($node->getName(), '/');
		$metadata = $this->metadataMapper->findForItem($user->getUID(), $node->getId(), self::getOriginalName($node->getName(), $timestamp), (int)$timestamp);
		return $this->buildRootItem($backend, $user, $node->getData(), $trashRoot, $metadata);
	}

	private function buildRootItem(ITrashBackend $backend, IUser $user, ICacheEntry $entry, Folder $trashRoot, ?TrashMetadata $metadata): ITrashItem {
		$fileInfo = $this->buildFileInfo($entry, '/', $trashRoot);
		$location = rtrim($metadata?->location ?? '', '/');
		$originalName = $metadata?->name ?? self::getOriginalName($entry->getName(), self::getDeletionTimestamp($entry->getName(), '/'));
		$originalLocation = match ($location) {
			'' => $fileInfo->getName(),
			'.' => $originalName,
			default => $location . '/' . $originalName,
		};

		return new TrashItem(
			$backend,
			$originalLocation,
			$fileInfo->getMtime(),
			'/' . $entry->getName(),
			$fileInfo,
			$user,
			$this->resolveDeletedBy($metadata?->deletedBy),
		);
	}

	/**
	 * Resolve the user that deleted a trash item. Files deleted by a federated share
	 * recipient only carry the recipient's remote cloud ID, which no local IUserManager
	 * backend can resolve, so fall back to a display-only user for the cloud ID in that
	 * case instead of leaving the item without an "Unknown" deleted by user.
	 */
	private function resolveDeletedBy(?string $uid): ?IUser {
		if ($uid === null || $uid === '') {
			return null;
		}

		$user = $this->userManager->get($uid);
		if ($user !== null) {
			return $user;
		}

		try {
			$cloudId = $this->cloudIdManager->resolveCloudId($uid);
		} catch (\InvalidArgumentException) {
			return null;
		}

		return $this->userManager->getFederatedUser($cloudId);
	}

	/**
	 * Returns null when the user has no trash bin yet
	 *
	 * @throws \Exception if $dir is a subdirectory that does not exist
	 */
	private function getTrashDirectory(string $dir, string $user): ?Folder {
		$userRoot = $this->rootFolder->getUserFolder($user)->getParent();
		$relativeDir = trim($dir, '/');

		try {
			$folder = $userRoot->get(rtrim('files_trashbin/files/' . $relativeDir, '/'));
		} catch (NotFoundException|NotPermittedException) {
			$folder = null;
		}

		if ($folder instanceof Folder) {
			return $folder;
		}
		if ($relativeDir !== '') {
			throw new \Exception('Directory does not exists');
		}
		return null;
	}

	/**
	 * Root items carry their deletion time as ".d<timestamp>" suffix, their
	 * children inherit it from the root item they are in.
	 */
	private static function getDeletionTimestamp(string $entryName, string $dir): string {
		$rootName = ($dir === '' || $dir === '/') ? $entryName : explode('/', ltrim($dir, '/'))[0];
		return substr(pathinfo($rootName, PATHINFO_EXTENSION), 1);
	}

	private static function isRoot(string $dir): bool {
		return $dir === '' || $dir === '/';
	}

	private static function getOriginalName(string $entryName, string $timestamp): string {
		return substr($entryName, 0, -strlen($timestamp) - 2);
	}

	private function buildFileInfo(ICacheEntry $entry, string $dir, Folder $parent): FileInfo {
		$entryName = $entry->getName();
		$name = self::isRoot($dir) ? pathinfo($entryName, PATHINFO_FILENAME) : $entryName;
		$type = $entry->getMimeType() === ICacheEntry::DIRECTORY_MIMETYPE ? 'dir' : 'file';
		$data = [
			'name' => $name,
			'mtime' => self::getDeletionTimestamp($entryName, $dir),
			'mimetype' => $type === 'dir' ? 'httpd/unix-directory' : $this->mimeTypeDetector->detectPath($name),
			'type' => $type,
			'directory' => ($dir === '/') ? '' : $dir,
			'size' => $entry->getSize(),
			'etag' => '',
			'permissions' => Constants::PERMISSION_ALL - Constants::PERMISSION_SHARE,
			'fileid' => $entry->getId(),
		];
		return new FileInfo($parent->getPath() . '/' . $name, $parent->getStorage(), $parent->getInternalPath() . '/' . $name, $data, $parent->getMountPoint());
	}
}
