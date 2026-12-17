<?php

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Trash;

use OCP\Files\Storage\IStorage;
use OCP\IUser;

class TrashManager implements ITrashManager {
	/** @var array<string, ITrashBackend> backends by the storage type they are for */
	private array $backends = [];

	private bool $trashPaused = false;

	#[\Override]
	public function registerBackend(string $storageType, ITrashBackend $backend) {
		$this->backends[$storageType] = $backend;
	}

	#[\Override]
	public function listTrashRoot(IUser $user): array {
		$items = [];
		foreach ($this->backends as $backend) {
			$items = array_merge($items, $backend->listTrashRoot($user));
		}
		usort($items, fn (ITrashItem $a, ITrashItem $b): int => $b->getDeletedTime() <=> $a->getDeletedTime());
		return $items;
	}

	#[\Override]
	public function getTrashRootItem(IUser $user, string $name): ?ITrashItem {
		foreach ($this->backends as $backend) {
			$item = $backend->getTrashRootItem($user, $name);
			if ($item !== null) {
				return $item;
			}
		}
		return null;
	}

	#[\Override]
	public function listTrashFolder(ITrashItem $folder): array {
		return $folder->getTrashBackend()->listTrashFolder($folder);
	}

	#[\Override]
	public function restoreItem(ITrashItem $item) {
		return $item->getTrashBackend()->restoreItem($item);
	}

	#[\Override]
	public function removeItem(ITrashItem $item) {
		$item->getTrashBackend()->removeItem($item);
	}

	/**
	 * Get the backend registered for the most specific type of the storage
	 *
	 * @throws BackendNotFoundException
	 */
	public function getBackendForStorage(IStorage $storage): ITrashBackend {
		$foundType = null;
		foreach (array_keys($this->backends) as $type) {
			/** @var class-string<IStorage> $type */
			if ($storage->instanceOfStorage($type) && ($foundType === null || is_subclass_of($type, $foundType))) {
				$foundType = $type;
			}
		}
		if ($foundType === null) {
			throw new BackendNotFoundException('Trash backend for ' . get_class($storage) . ' not found');
		}
		return $this->backends[$foundType];
	}

	#[\Override]
	public function moveToTrash(IStorage $storage, string $internalPath): bool {
		if ($this->trashPaused) {
			return false;
		}
		try {
			$backend = $this->getBackendForStorage($storage);
		} catch (BackendNotFoundException) {
			return false;
		}

		// pausing prevents the backend from recursing into the trash logic again,
		// it has to be released even when the move fails or the trash bin would
		// stay disabled for the rest of the request
		$this->trashPaused = true;
		try {
			return $backend->moveToTrash($storage, $internalPath);
		} finally {
			$this->trashPaused = false;
		}
	}

	#[\Override]
	public function getTrashNodeById(IUser $user, int $fileId) {
		foreach ($this->backends as $backend) {
			$node = $backend->getTrashNodeById($user, $fileId);
			if ($node !== null) {
				return $node;
			}
		}
		return null;
	}

	#[\Override]
	public function pauseTrash() {
		$this->trashPaused = true;
	}

	#[\Override]
	public function resumeTrash() {
		$this->trashPaused = false;
	}
}
