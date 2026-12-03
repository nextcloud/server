<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Node;

use OCP\Files\FileInfo;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Search\ISearchQuery;
use Override;

final class NonExistingFolder extends Folder {
	#[\Override]
	public function delete(): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function copy($targetPath): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function touch($mtime = null): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function getId(): int {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::getId();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function getInternalPath(): string {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::getInternalPath();
		}

		return $this->getParent()->getMountPoint()->getInternalPath($this->getPath());
	}

	#[\Override]
	public function stat(): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function getMTime(): int {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::getMTime();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function getSize(bool $includeMounts = true): int|float {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::getSize($includeMounts);
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function getEtag(): string {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::getEtag();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function getPermissions(): int {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::getPermissions();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function isReadable(): bool {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::isReadable();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function isUpdateable(): bool {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::isUpdateable();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function isDeletable(): bool {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::isDeletable();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function isShareable(): bool {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::isShareable();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function get($path): never {
		throw new NotFoundException();
	}

	#[Override]
	public function getDirectoryListing(?string $mimetypeFilter = null): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function nodeExists($path): bool {
		return false;
	}

	#[\Override]
	public function newFolder($path): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function newFile($path, $content = null): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function search(string|ISearchQuery $query): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function searchByMime(string $mimetype): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function searchByTag($tag, $userId): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function searchBySystemTag(string $tagName, string $userId, int $limit = 0, int $offset = 0): array {
		throw new NotFoundException();
	}

	#[\Override]
	public function getById(int $id): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function getFirstNodeById(int $id): ?Node {
		throw new NotFoundException();
	}

	#[\Override]
	public function getFreeSpace(): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function isCreatable(): bool {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::isCreatable();
		}

		throw new NotFoundException();
	}
}
