<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Upload;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\View;
use OCA\DAV\Connector\Sabre\Directory;
use OCP\Files\ObjectStore\IObjectStoreMultiPartUpload;
use OCP\Files\Storage\IStorage;
use OCP\ICacheFactory;
use OCP\Server;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\ICollection;

class UploadFolder implements ICollection {
	public function __construct(
		private Directory $node,
		private CleanupService $cleanupService,
		private IStorage $storage,
		private string $uid,
	) {
	}

	#[\Override]
	public function createFile($name, $data = null) {
		// TODO: verify name - should be a simple number
		try {
			$this->node->createFile($name, $data);
		} catch (\Exception $e) {
			if ($this->node->childExists($name)) {
				$child = $this->node->getChild($name);
				$child->delete();
			}
			throw $e;
		}
	}

	#[\Override]
	public function createDirectory($name) {
		throw new Forbidden('Permission denied to create file (filename ' . $name . ')');
	}

	#[\Override]
	public function getChild($name) {
		if ($name === '.file') {
			return new FutureFile($this->node, '.file');
		}
		return new UploadFile($this->node->getChild($name));
	}

	#[\Override]
	public function getChildren() {
		$tmpChildren = $this->node->getChildren();

		$children = [];
		$children[] = new FutureFile($this->node, '.file');

		foreach ($tmpChildren as $child) {
			$children[] = new UploadFile($child);
		}

		if ($this->storage->instanceOfStorage(ObjectStoreStorage::class)) {
			/** @var ObjectStoreStorage $partStorage */
			$partStorage = $this->storage;
			$cache = Server::get(ICacheFactory::class)->createDistributed(ChunkingV2Plugin::CACHE_KEY);
			$uploadSession = $cache->get($this->getName());
			$directPath = $uploadSession[ChunkingV2Plugin::UPLOAD_DIRECT_PATH] ?? null;
			if ($directPath !== null) {
				// The parts were uploaded straight to the destination's object store
				[$directStorage] = (new View())->resolvePath($directPath);
				$partStorage = $directStorage?->instanceOfStorage(ObjectStoreStorage::class) ? ChunkingV2Plugin::unwrapObjectStore($directStorage) : null;
			}
			$objectStore = $partStorage?->getObjectStore();
			if ($objectStore instanceof IObjectStoreMultiPartUpload) {
				if ($uploadSession) {
					$uploadId = $uploadSession[ChunkingV2Plugin::UPLOAD_ID];
					$id = $uploadSession[ChunkingV2Plugin::UPLOAD_TARGET_ID];
					$parts = $objectStore->getMultipartUploads($partStorage->getURN($id), $uploadId);
					foreach ($parts as $part) {
						$children[] = new PartFile($this->node, $part);
					}
				}
			}
		}

		return $children;
	}

	#[\Override]
	public function childExists($name) {
		if ($name === '.file') {
			return true;
		}
		return $this->node->childExists($name);
	}

	#[\Override]
	public function delete() {
		$this->node->delete();

		// Background cleanup job is not needed anymore
		$this->cleanupService->removeJob($this->uid, $this->getName());
	}

	#[\Override]
	public function getName() {
		return $this->node->getName();
	}

	#[\Override]
	public function setName($name) {
		throw new Forbidden('Permission denied to rename this folder');
	}

	#[\Override]
	public function getLastModified() {
		return $this->node->getLastModified();
	}

	public function getStorage() {
		return $this->storage;
	}

	public function addDirectUploadJob(string $path, int $fileId, string $uploadId, bool $createdPartFile): void {
		$this->cleanupService->addDirectUploadJob($this->uid, $this->getName(), $path, $fileId, $uploadId, $createdPartFile);
	}

	/**
	 * Parts uploaded to another storage do not change this folder,
	 * so keep its mtime current for the cleanup job
	 */
	public function markActive(): void {
		$this->node->touch((string)time());
	}
}
