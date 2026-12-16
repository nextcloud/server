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
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IUser;

class TrashBackend implements ITrashBackend {
	/** @var array<string, string> */
	private array $deletedFiles = [];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly Trashbin $trashbin,
		private readonly TrashListing $trashListing,
	) {
	}

	#[\Override]
	public function listTrashRoot(IUser $user): array {
		return $this->trashListing->getTrashItems($this, $user);
	}

	#[\Override]
	public function getTrashRootItem(IUser $user, string $name): ?ITrashItem {
		return $this->trashListing->getTrashRootItem($this, $user, $name);
	}

	#[\Override]
	public function listTrashFolder(ITrashItem $folder): array {
		return $this->trashListing->getTrashItems($this, $folder->getUser(), $folder);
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
}
