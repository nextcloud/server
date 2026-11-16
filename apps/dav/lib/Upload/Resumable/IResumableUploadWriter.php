<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCP\Files\GenericFileException;
use OCP\Files\Storage\IStorage;

/**
 * Stores the representation data of a resumable upload until it is complete.
 *
 * @internal
 */
interface IResumableUploadWriter {
	/**
	 * Prepares the storage for a new upload.
	 *
	 * @throws GenericFileException
	 */
	public function start(): void;

	/**
	 * Number of bytes that have been stored so far.
	 *
	 * @return non-negative-int
	 * @throws GenericFileException
	 */
	public function getOffset(): int;

	/**
	 * Appends the data until the end of the stream, or until $maxBytes bytes have been appended.
	 *
	 * @param resource $data
	 * @param ?non-negative-int $maxBytes
	 * @return non-negative-int The number of bytes appended
	 * @throws GenericFileException
	 */
	public function append($data, ?int $maxBytes): int;

	/**
	 * Makes the stored data available as the part file of the upload.
	 *
	 * @return array{IStorage, string} The storage and internal path of the part file
	 * @throws GenericFileException
	 */
	public function finalize(): array;

	/**
	 * Removes all stored data.
	 */
	public function cancel(): void;
}
