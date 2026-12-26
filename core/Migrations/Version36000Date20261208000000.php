<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'authtoken', name: 'max_expires', type: ColumnType::INTEGER, description: 'hard expiration date set by token_auth_max_lifetime')]
#[AddIndex(table: 'authtoken', type: IndexType::INDEX, description: 'Lets the hourly expiry notification job find tokens close to their hard expiration date')]
class Version36000Date20261208000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('authtoken');
		if ($table->hasColumn('max_expires')) {
			return null;
		}

		$table->addColumn('max_expires', Types::INTEGER, [
			'notnull' => false,
			'length' => 4,
			'default' => null,
			'unsigned' => true,
		]);
		$table->addIndex(['max_expires'], 'authtoken_max_expires_idx');

		return $schema;
	}
}
