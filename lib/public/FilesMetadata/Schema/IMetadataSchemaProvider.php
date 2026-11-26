<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\FilesMetadata\Schema;

use OCP\Actor\Actor;
use OCP\AppFramework\Attribute\Implementable;
use OCP\Files\Node;
use OCP\FilesMetadata\Exceptions\FilesMetadataValidationException;

/**
 * Implemented by apps to register metadata fields and decide who can access them.
 *
 * Register with {@see \OCP\AppFramework\Bootstrap\IRegistrationContext::registerMetadataSchemaProvider()}.
 *
 * @since 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface IMetadataSchemaProvider {
	/**
	 * Fields owned by this provider
	 *
	 * @return array<MetadataField>
	 * @since 36.0.0
	 */
	public function getFields(): array;

	/**
	 * Validate a value already checked against the field type, e.g. to restrict its format or range
	 *
	 * @param MetadataField $field the metadata field the value is set for
	 * @param string|int|float|bool $value the value normalized for storage
	 * @throws FilesMetadataValidationException if the value is not valid
	 * @since 36.0.0
	 */
	public function validateValue(MetadataField $field, string|int|float|bool $value): void;

	/**
	 * Whether the actor may see the value of the field on the node
	 *
	 * @param MetadataField $field the metadata field to check for readability
	 * @param Node $node the node to which the metadata field applies
	 * @param Actor|null $actor the user, app or visitor accessing the value, null for unauthenticated access
	 * @since 36.0.0
	 */
	public function canRead(MetadataField $field, Node $node, ?Actor $actor): bool;

	/**
	 * Whether the actor may change the value of the field on the node
	 *
	 * @param MetadataField $field the metadata field to check for editability
	 * @param Node $node the node to which the metadata field applies
	 * @param Actor|null $actor the user, app or visitor changing the value, null for unauthenticated access
	 * @since 36.0.0
	 */
	public function canEdit(MetadataField $field, Node $node, ?Actor $actor): bool;
}
