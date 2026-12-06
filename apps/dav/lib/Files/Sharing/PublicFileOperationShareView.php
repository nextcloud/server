<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Files\Sharing;

use OC\Files\Filesystem;
use OC\Files\Storage\StorageFactory;
use OC\Files\Storage\Wrapper\DirPermissionsMask;
use OC\Files\Storage\Wrapper\PermissionsMask;
use OCA\DAV\Storage\PublicOwnerWrapper;
use OCA\DAV\Storage\PublicShareWrapper;
use OCP\Constants;
use OCP\Files\IHomeStorage;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\Share\IShare;

class PublicFileOperationShareView {
	public function __construct(private readonly IRootFolder $rootFolder) {
	}

	public function getRoot(IShare $share): Node {
		$userFolder = $this->rootFolder->getUserFolder($share->getSharedBy());
		$fileId = $share->getNodeId();
		$node = $userFolder->getFirstNodeById($fileId);
		if ($node === null) {
			throw new NotFoundException();
		}

		// Reshares can refer to the same file ID through multiple mounts.
		if (!$node->isShareable()) {
			foreach ($userFolder->getById($fileId) as $candidate) {
				if ($candidate->isShareable()) {
					return $candidate;
				}
			}
		}
		return $node;
	}

	public function addStorageWrappers(IShare $share, bool $isUpload, string $prefix = ''): void {
		// Public DAV applies these wrappers after authentication.
		/** @psalm-suppress InternalMethod */
		$previousLog = Filesystem::logWarningWhenAddingStorageWrapper(false);
		try {
			Filesystem::addStorageWrapper($prefix . 'sharePermissions', static function (string $mountPoint, IStorage $storage) use ($share, $isUpload) {
				$mask = $share->getPermissions() | Constants::PERMISSION_SHARE;
				if ($isUpload) {
					// Chunk uploads are stored outside the share. Only the assembled file needs to be readable.
					$mask |= Constants::PERMISSION_READ;
				}
				if ($storage instanceof IHomeStorage) {
					return new DirPermissionsMask(['storage' => $storage, 'mask' => $mask, 'path' => 'files']);
				}
				return new PermissionsMask(['storage' => $storage, 'mask' => $mask]);
			});
			Filesystem::addStorageWrapper($prefix . 'shareOwner', static fn (string $mountPoint, IStorage $storage) => new PublicOwnerWrapper([
				'storage' => $storage,
				'owner' => $share->getShareOwner(),
			]));
			Filesystem::addStorageWrapper($prefix . 'getShare', static fn (string $mountPoint, IStorage $storage) => new PublicShareWrapper([
				'storage' => $storage,
				'share' => $share,
			]), 0);
		} finally {
			/** @psalm-suppress InternalMethod */
			Filesystem::logWarningWhenAddingStorageWrapper($previousLog);
		}
	}

	public function removeStorageWrappers(string $prefix): void {
		$loader = Filesystem::getLoader();
		if ($loader instanceof StorageFactory) {
			$loader->removeStorageWrapper($prefix . 'getShare');
			$loader->removeStorageWrapper($prefix . 'shareOwner');
			$loader->removeStorageWrapper($prefix . 'sharePermissions');
		}
	}
}
