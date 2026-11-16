<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCP\Files\GenericFileException;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use Override;

/**
 * Appends the representation data to a part file, for storages that support appending efficiently.
 *
 * @internal
 */
final readonly class PartFileWriter implements IResumableUploadWriter {
	public function __construct(
		private IStorage $storage,
		private string $internalPath,
	) {
	}

	#[Override]
	public function start(): void {
		if (!$this->storage->touch($this->internalPath)) {
			throw new GenericFileException('Could not create the part file');
		}
	}

	#[Override]
	public function getOffset(): int {
		if (!$this->storage->file_exists($this->internalPath)) {
			throw new NotFoundException('The part file does not exist anymore');
		}

		clearstatcache();
		$size = $this->storage->filesize($this->internalPath);
		if ($size === false) {
			throw new GenericFileException('Could not read the size of the part file');
		}

		return max(0, (int)$size);
	}

	#[Override]
	public function append($data, ?int $maxBytes): int {
		$handle = $this->storage->fopen($this->internalPath, 'ab');
		if ($handle === false) {
			throw new GenericFileException('Could not open the part file');
		}

		try {
			$copied = stream_copy_to_stream($data, $handle, $maxBytes);
		} finally {
			fclose($handle);
		}

		if ($copied === false) {
			throw new GenericFileException('Could not append to the part file');
		}

		return max(0, $copied);
	}

	#[Override]
	public function complete(): void {
	}

	#[Override]
	public function getPartFile(): array {
		return [$this->storage, $this->internalPath];
	}

	#[Override]
	public function cancel(): void {
		if ($this->storage->file_exists($this->internalPath)) {
			$this->storage->unlink($this->internalPath);
		}
	}
}
