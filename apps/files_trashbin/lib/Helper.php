<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Trashbin;

use OC\Files\FileInfo;
use OCA\Files_Trashbin\Db\TrashMetadata;
use OCA\Files_Trashbin\Db\TrashMetadataMapper;
use OCP\Constants;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\FileInfo as IFileInfo;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\Server;
use OCP\Util;

class Helper {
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
	 * @param string $user
	 * @param string $sortAttribute attribute to sort on or empty to disable sorting
	 * @param bool $sortDescending true for descending sort, false otherwise
	 * @return \OCP\Files\FileInfo[]
	 */
	public static function getTrashFiles($dir, $user, $sortAttribute = '', $sortDescending = false) {
		$folder = self::getTrashDirectory($dir, $user);
		if ($folder === null) {
			return [];
		}

		$isRoot = self::isRoot($dir);
		$metadataByFileId = [];
		$metadataByName = [];
		if ($isRoot) {
			foreach (Server::get(TrashMetadataMapper::class)->findAllForUser($user) as $metadata) {
				if ($metadata->fileId !== null) {
					$metadataByFileId[$metadata->fileId] = $metadata;
				} else {
					$metadataByName[$metadata->name][$metadata->getTimestamp()] = $metadata;
				}
			}
		}

		$result = [];
		$storage = $folder->getStorage();
		foreach ($storage->getCache()->getFolderContentsById($folder->getId()) as $entry) {
			$metadata = null;
			if ($isRoot) {
				$timestamp = self::getDeletionTimestamp($entry->getName(), $dir);
				$metadata = $metadataByFileId[$entry->getId()]
					?? $metadataByName[self::getOriginalName($entry->getName(), $timestamp)][(int)$timestamp]
					?? null;
			}
			$result[] = self::buildFileInfo($entry, $dir, $metadata, $folder->getPath(), $storage, $folder->getInternalPath(), $folder->getMountPoint());
		}

		if ($sortAttribute !== '') {
			return self::sortFiles($result, $sortAttribute, $sortDescending);
		}
		return $result;
	}

	public static function getTrashFile(string $dir, string $user, string $name): ?FileInfo {
		$userRoot = Server::get(IRootFolder::class)->getUserFolder($user)->getParent();
		try {
			$node = $userRoot->get('files_trashbin/files/' . ltrim(rtrim($dir, '/') . '/' . $name, '/'));
		} catch (NotFoundException|NotPermittedException) {
			return null;
		}

		$metadata = null;
		if (self::isRoot($dir)) {
			$timestamp = self::getDeletionTimestamp($node->getName(), $dir);
			$metadata = Server::get(TrashMetadataMapper::class)->findForItem($user, $node->getId(), self::getOriginalName($node->getName(), $timestamp), (int)$timestamp);
		}

		$parentInternalPath = dirname($node->getInternalPath());
		return self::buildFileInfo(
			$node->getData(),
			$dir,
			$metadata,
			dirname($node->getPath()),
			$node->getStorage(),
			$parentInternalPath === '.' ? '' : $parentInternalPath,
			$node->getMountPoint(),
		);
	}

	/**
	 * Returns null when the user has no trash bin yet
	 *
	 * @throws \Exception if $dir is a subdirectory that does not exist
	 */
	private static function getTrashDirectory(string $dir, string $user): ?Folder {
		$userRoot = Server::get(IRootFolder::class)->getUserFolder($user)->getParent();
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

	private static function buildFileInfo(ICacheEntry $entry, string $dir, ?TrashMetadata $metadata, string $parentPath, IStorage $storage, string $parentInternalPath, IMountPoint $mount): FileInfo {
		$entryName = $entry->getName();
		$name = $entryName;
		if (self::isRoot($dir)) {
			$name = pathinfo($entryName, PATHINFO_FILENAME);
		}
		$timestamp = self::getDeletionTimestamp($entryName, $dir);
		$originalPath = rtrim($metadata?->location ?? '', '/');
		$originalName = $metadata?->name ?? self::getOriginalName($entryName, $timestamp);
		$type = $entry->getMimeType() === ICacheEntry::DIRECTORY_MIMETYPE ? 'dir' : 'file';
		$i = [
			'name' => $name,
			'mtime' => $timestamp,
			'mimetype' => $type === 'dir' ? 'httpd/unix-directory' : Server::get(IMimeTypeDetector::class)->detectPath($name),
			'type' => $type,
			'directory' => ($dir === '/') ? '' : $dir,
			'size' => $entry->getSize(),
			'etag' => '',
			'permissions' => Constants::PERMISSION_ALL - Constants::PERMISSION_SHARE,
			'fileid' => $entry->getId(),
		];
		if ($originalPath) {
			if ($originalPath !== '.') {
				$i['extraData'] = $originalPath . '/' . $originalName;
			} else {
				$i['extraData'] = $originalName;
			}
		}
		$i['deletedBy'] = $metadata?->deletedBy;
		return new FileInfo($parentPath . '/' . $i['name'], $storage, $parentInternalPath . '/' . $i['name'], $i, $mount);
	}
}
