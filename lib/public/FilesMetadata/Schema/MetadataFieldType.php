<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\FilesMetadata\Schema;

use OCP\AppFramework\Attribute\Consumable;
use OCP\FilesMetadata\Model\IMetadataValueWrapper;

/**
 * Value type of a metadata field, defining how its value is validated and displayed.
 * Each type is stored as one of the IMetadataValueWrapper::TYPE_* types, see {@see self::getStorageType()}.
 *
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
enum MetadataFieldType: string {
	/**
	 * Free text value
	 *
	 * @since 36.0.0
	 */
	case STRING = 'string';

	/**
	 * Integer value
	 *
	 * @since 36.0.0
	 */
	case INT = 'int';

	/**
	 * Decimal value
	 *
	 * @since 36.0.0
	 */
	case FLOAT = 'float';

	/**
	 * Boolean value, displayed as a checkbox
	 *
	 * @since 36.0.0
	 */
	case BOOL = 'bool';

	/**
	 * Point in time (instant), stored as a unix timestamp.
	 * Calendar dates without a time and time zone are not supported.
	 *
	 * @since 36.0.0
	 */
	case DATE = 'date';

	/**
	 * One value out of a fixed list of options, e.g. displayed as a dropdown
	 *
	 * @see MetadataField::getOptions()
	 * @since 36.0.0
	 */
	case ENUM = 'enum';

	/**
	 * Type the value is stored as
	 *
	 * @psalm-return IMetadataValueWrapper::TYPE_STRING|IMetadataValueWrapper::TYPE_INT|IMetadataValueWrapper::TYPE_FLOAT|IMetadataValueWrapper::TYPE_BOOL
	 * @since 36.0.0
	 */
	public function getStorageType(): string {
		return match ($this) {
			self::STRING, self::ENUM => IMetadataValueWrapper::TYPE_STRING,
			self::INT, self::DATE => IMetadataValueWrapper::TYPE_INT,
			self::FLOAT => IMetadataValueWrapper::TYPE_FLOAT,
			self::BOOL => IMetadataValueWrapper::TYPE_BOOL,
		};
	}
}
