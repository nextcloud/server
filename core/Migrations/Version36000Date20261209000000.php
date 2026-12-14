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
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[ModifyColumn(table: 'job_runs', name: 'duration', type: ColumnType::BIGINT, description: 'Change job_runs.duration from INTEGER to BIGINT to prevent overflow on long-running or crashed jobs')]
class Version36000Date20261209000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('job_runs')) {
			return null;
		}

		$table = $schema->getTable('job_runs');
		if (!$table->hasColumn('duration')) {
			return null;
		}

		$column = $table->getColumn('duration');
		if ($column->getType()->getName() === Types::BIGINT) {
			return null;
		}

		$column->setType(Types::BIGINT);
		$column->setLength(20);

		return $schema;
	}
}
