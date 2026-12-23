<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\FilesMetadata\Schema;

use OCP\Actor\Actor;
use OCP\AppFramework\Attribute\Consumable;
use OCP\Files\Node;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\Exceptions\FilesMetadataValidationException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IFilesMetadata;

/**
 * Access to the metadata fields registered by apps.
 *
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
interface IMetadataSchemaManager {
	/**
	 * Registered fields of the apps enabled for the current user
	 *
	 * @return array<string, MetadataField> fields indexed by their key
	 * @since 36.0.0
	 */
	public function getFields(): array;

	/**
	 * Validate a value for a field and set it on the metadata, stored as {@see MetadataFieldType::getStorageType()}.
	 * Metadata is not saved, see {@see IFilesMetadataManager::saveMetadata()}.
	 * Access is not checked, see {@see self::canEdit()}.
	 *
	 * The value must match the field type, then the app owning the field validates it.
	 * - {@see MetadataFieldType::STRING}: a valid UTF-8 string of at most 255 characters
	 * - {@see MetadataFieldType::INT}: an int or a string containing one
	 * - {@see MetadataFieldType::FLOAT}: a finite int, float or a string containing one
	 * - {@see MetadataFieldType::BOOL}: a bool or one of `'1'`, `'0'`, `'true'`, `'false'`
	 * - {@see MetadataFieldType::DATE}: an instant, as a {@see \DateTimeInterface}, a unix timestamp or
	 *   an ISO 8601 date and time with a time zone offset, e.g. `2026-11-18T09:30:00+01:00`; stored as a unix timestamp
	 * - {@see MetadataFieldType::ENUM}: the value of one of the field options
	 *
	 * If the file already holds a value for the key, the new value keeps its index setting.
	 * The first value of a key on a file is indexed if the key is indexed in {@see IFilesMetadataManager::getKnownMetadata()}.
	 * Indexed string values cannot exceed 63 characters.
	 *
	 * @param IFilesMetadata $metadata the metadata of the file
	 * @param string $key the key of the metadata field
	 * @param mixed $value the value to set
	 * @throws FilesMetadataNotFoundException if no field is registered with this key
	 * @throws FilesMetadataValidationException if the value is not valid for the field, or the file already holds a value of another type under this key
	 * @since 36.0.0
	 */
	public function setValue(IFilesMetadata $metadata, string $key, mixed $value): void;

	/**
	 * Whether the actor may see the value of the field on the node, as decided by the app owning the field.
	 * Returns false for unknown fields and if the app is not enabled for the actor.
	 *
	 * @param string $key the key of the metadata field
	 * @param Node $node the node to which the metadata field applies
	 * @param Actor|null $actor the user, app or visitor accessing the value, null for unauthenticated access
	 * @since 36.0.0
	 */
	public function canRead(string $key, Node $node, ?Actor $actor): bool;

	/**
	 * Whether the actor may change the value of the field on the node, as decided by the app owning the field.
	 * Returns false for unknown fields and if the app is not enabled for the actor.
	 *
	 * @param string $key the key of the metadata field
	 * @param Node $node the node to which the metadata field applies
	 * @param Actor|null $actor the user, app or visitor changing the value, null for unauthenticated access
	 * @since 36.0.0
	 */
	public function canEdit(string $key, Node $node, ?Actor $actor): bool;
}
