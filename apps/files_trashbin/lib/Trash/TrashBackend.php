<?php

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Trash;

use OC\Files\Filesystem;
use OC\Files\View;
use OCA\Files_Trashbin\Storage;
use OCA\Files_Trashbin\Trashbin;
use OCP\Federation\ICloudIdManager;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserManager;

class TrashBackend implements ITrashBackend {
	/** @var array<string, string> */
	private array $deletedFiles = [];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
		private readonly ICloudIdManager $cloudIdManager,
		private readonly Trashbin $trashbin,
		private readonly TrashListing $trashListing,
	) {
	}

	private function mapTrashItem(FileInfo $file, IUser $user, ?ITrashItem $parent = null): ITrashItem {
		$parentTrashPath = ($parent instanceof ITrashItem) ? $parent->getTrashPath() : '';
		$isRoot = $parent === null;

		$originalLocation = $isRoot ? $file['extraData'] : $parent->getOriginalLocation() . '/' . $file->getName();
		if (!$originalLocation) {
			$originalLocation = $file->getName();
		}
		/** @psalm-suppress UndefinedInterfaceMethod */
		$deletedBy = $this->resolveDeletedBy($file['deletedBy']) ?? $parent?->getDeletedBy();
		$trashFilename = Trashbin::getTrashFilename($file->getName(), $file->getMtime());
		return new TrashItem(
			$this,
			$originalLocation,
			$file->getMTime(),
			$parentTrashPath . '/' . ($isRoot ? $trashFilename : $file->getName()),
			$file,
			$user,
			$deletedBy,
		);
	}

	#[\Override]
	public function listTrashRoot(IUser $user): array {
		$entries = $this->trashListing->getTrashFiles('/', $user->getUID());
		return array_map(fn (FileInfo $fileInfo): ITrashItem => $this->mapTrashItem($fileInfo, $user), $entries);
	}

	#[\Override]
	public function getTrashRootItem(IUser $user, string $name): ?ITrashItem {
		$entry = $this->trashListing->getTrashFile('/', $user->getUID(), $name);
		if ($entry === null) {
			return null;
		}
		return $this->mapTrashItem($entry, $user);
	}

	#[\Override]
	public function listTrashFolder(ITrashItem $folder): array {
		$user = $folder->getUser();
		$entries = $this->trashListing->getTrashFiles($folder->getTrashPath(), $user->getUID());
		return array_map(fn (FileInfo $fileInfo): ITrashItem => $this->mapTrashItem($fileInfo, $user, $folder), $entries);
	}

	#[\Override]
	public function restoreItem(ITrashItem $item) {
		$node = $this->getItemNode($item);
		$timestamp = $item->isRootItem() ? $item->getDeletedTime() : null;
		if ($node === null) {
			$this->trashbin->deleteVersionsAndMetadata($item->getUser()->getUID(), $item->getTrashPath(), $timestamp, $item->getId());
			throw new NotFoundException('Trash bin item ' . $item->getTrashPath() . ' no longer exists');
		}
		$this->trashbin->restore($node, $timestamp);
	}

	#[\Override]
	public function removeItem(ITrashItem $item) {
		$node = $this->getItemNode($item);
		$timestamp = $item->isRootItem() ? $item->getDeletedTime() : null;
		if ($node !== null) {
			$this->trashbin->delete($node, $item->getUser()->getUID(), $timestamp);
		} else {
			$this->trashbin->deleteVersionsAndMetadata($item->getUser()->getUID(), $item->getTrashPath(), $timestamp, $item->getId());
		}
	}

	private function getItemNode(ITrashItem $item): ?Node {
		try {
			return $this->rootFolder->get('/' . $item->getUser()->getUID() . '/files_trashbin/files' . $item->getTrashPath());
		} catch (NotFoundException) {
			return null;
		}
	}

	#[\Override]
	public function moveToTrash(IStorage $storage, string $internalPath): bool {
		if (!$storage instanceof Storage) {
			return false;
		}
		$normalized = Filesystem::normalizePath($storage->getMountPoint() . '/' . $internalPath, true, false, true);
		if (isset($this->deletedFiles[$normalized])) {
			return false;
		}

		// only files deleted from the filesystem of the user that is set up go to the trash bin
		$view = Filesystem::getView();
		if (!$view instanceof View || $view->getRelativePath($normalized) === null) {
			return false;
		}
		[, $user, $files] = explode('/', $normalized, 4) + [null, null, null];
		if ($files !== 'files' || $user === null) {
			return false;
		}

		$this->deletedFiles[$normalized] = $normalized;
		try {
			$node = $this->rootFolder->get($normalized);
			$result = $this->trashbin->moveToTrash($node, $user);
		} catch (NotFoundException) {
			// file has been deleted in between
			$result = true;
		} finally {
			unset($this->deletedFiles[$normalized]);
		}

		return $result;
	}

	#[\Override]
	public function getTrashNodeById(IUser $user, int $fileId): ?Node {
		try {
			$userFolder = $this->rootFolder->getUserFolder($user->getUID());
			$trash = $userFolder->getParent()->get('files_trashbin/files');
			if ($trash instanceof Folder) {
				return $trash->getFirstNodeById($fileId);
			} else {
				return null;
			}
		} catch (NotFoundException $e) {
			return null;
		}
	}

	/**
	 * Resolve the user that deleted a trash item. Files deleted by a federated share
	 * recipient only carry the recipient's remote cloud ID, which no local IUserManager
	 * backend can resolve, so fall back to a display-only user for the cloud ID in that
	 * case instead of leaving the item without an "Unknown" deleted by user.
	 */
	private function resolveDeletedBy(?string $uid): ?IUser {
		if (!$uid) {
			return null;
		}

		$user = $this->userManager->get($uid);
		if ($user !== null) {
			return $user;
		}

		try {
			$cloudId = $this->cloudIdManager->resolveCloudId($uid);
		} catch (\InvalidArgumentException $e) {
			return null;
		}

		return $this->userManager->getFederatedUser($cloudId);
	}
}
