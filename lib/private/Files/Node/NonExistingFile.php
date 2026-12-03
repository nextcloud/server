<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Node;

use OCP\Files\FileInfo;
use OCP\Files\NotFoundException;

final class NonExistingFile extends File {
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
	public function getSize($includeMounts = true): int|float {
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
	public function getContent(): string {
		throw new NotFoundException();
	}

	#[\Override]
	public function putContent($data): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function getMimeType(): string {
		if ($this->fileInfo instanceof FileInfo) {
			return parent::getMimeType();
		}

		throw new NotFoundException();
	}

	#[\Override]
	public function fopen(string $mode): never {
		throw new NotFoundException();
	}
}
