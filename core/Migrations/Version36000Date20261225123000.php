<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Jack Arru
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[ModifyColumn(table: 'preview_locations', name: 'bucket_name', type: ColumnType::STRING, description: 'Allow S3 bucket names up to 63 characters')]
class Version36000Date20261225123000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$column = $schema->getTable('preview_locations')->getColumn('bucket_name');
		$length = $column->getLength();
		if ($length === null || $length >= 63) {
			return null;
		}

		$column->setLength(63);
		return $schema;
	}
}
