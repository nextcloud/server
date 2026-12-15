<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Db;

use OCP\AppFramework\ORM\Attribute\Column;
use OCP\AppFramework\ORM\Attribute\Entity;
use OCP\AppFramework\ORM\Attribute\Id;
use OCP\DB\Schema\ColumnType;

/**
 * Metadata of an item in the root of a user's trash bin
 *
 * @psalm-suppress MissingConstructor ORM based hydration
 */
#[Entity(name: 'files_trash')]
final class TrashMetadata {
	#[Id]
	#[Column(name: 'auto_id', type: ColumnType::Bigint)]
	public int $id;

	/** user owning the trash bin */
	#[Column(name: 'user', type: ColumnType::String, length: 64)]
	public string $user = '';

	/** original name of the deleted file or folder */
	#[Column(name: 'id', type: ColumnType::String, length: 250)]
	public string $name = '';

	/** deletion time */
	#[Column(name: 'timestamp', type: ColumnType::String, length: 12)]
	public string $timestamp = '';

	/** original parent folder, relative to the user's files folder */
	#[Column(name: 'location', type: ColumnType::String, length: 512)]
	public string $location = '';

	/** user who deleted the file or folder */
	#[Column(name: 'deleted_by', type: ColumnType::String, length: 64, nullable: true)]
	public ?string $deletedBy = null;

	/** file id of the item in the trash bin, null for items trashed before it was stored */
	#[Column(name: 'fileid', type: ColumnType::Bigint, nullable: true)]
	public ?int $fileId = null;

	public static function create(string $user, string $name, int $timestamp, string $location, ?string $deletedBy, ?int $fileId): self {
		$metadata = new self();
		$metadata->user = $user;
		$metadata->name = $name;
		$metadata->timestamp = (string)$timestamp;
		$metadata->location = $location;
		$metadata->deletedBy = $deletedBy;
		$metadata->fileId = $fileId;
		return $metadata;
	}

	public function getTimestamp(): int {
		return (int)$this->timestamp;
	}
}
