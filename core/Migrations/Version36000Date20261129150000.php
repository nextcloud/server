<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'bruteforce_attempts', name: 'unique_hash', type: ColumnType::STRING)]
class Version36000Date20261129150000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('bruteforce_attempts');
		if ($table->hasColumn('unique_hash')) {
			return null;
		}

		// Use the case-sensitive table collation for the Base64 digest.
		$table->addColumn('unique_hash', Types::STRING, [
			'notnull' => false,
			'length' => 88,
		]);

		return $schema;
	}
}
