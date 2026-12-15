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

/**
 * Add the system tag columns used by the core tag manager, which were
 * previously only created by the optional systemtags app.
 */
#[AddColumn(table: 'systemtag', name: 'etag', type: ColumnType::STRING)]
#[AddColumn(table: 'systemtag', name: 'color', type: ColumnType::STRING)]
class Version31000Date20261203120000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('systemtag');

		$changed = false;
		if (!$table->hasColumn('etag')) {
			$table->addColumn('etag', Types::STRING, [
				'notnull' => false,
				'length' => 32,
			]);
			$changed = true;
		}
		if (!$table->hasColumn('color')) {
			$table->addColumn('color', Types::STRING, [
				'notnull' => false,
				'length' => 6,
			]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
