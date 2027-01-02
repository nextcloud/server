<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\WorkflowEngine\Migration;

use Closure;
use OCA\WorkflowEngine\Entity\File;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Tables created before Version2000Date20190808074233, or by an early revision
 * of it, have different column defaults than new installations.
 */
#[ModifyColumn(table: 'flow_checks', name: 'class', type: ColumnType::STRING, description: 'Align the default with new installations')]
#[ModifyColumn(table: 'flow_checks', name: 'operator', type: ColumnType::STRING, description: 'Align the default with new installations')]
#[ModifyColumn(table: 'flow_checks', name: 'hash', type: ColumnType::STRING, description: 'Align the default with new installations')]
#[ModifyColumn(table: 'flow_operations', name: 'class', type: ColumnType::STRING, description: 'Align the default with new installations')]
#[ModifyColumn(table: 'flow_operations', name: 'name', type: ColumnType::STRING, description: 'Align the default with new installations')]
#[ModifyColumn(table: 'flow_operations', name: 'entity', type: ColumnType::STRING, description: 'Align the default with new installations')]
class Version4000Date20261223000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('flow_checks');
		$column = $table->getColumn('class');
		if ($column->getDefault() !== '') {
			$column->setDefault('');
		}
		$column = $table->getColumn('operator');
		if ($column->getDefault() !== '') {
			$column->setDefault('');
		}
		$column = $table->getColumn('hash');
		if ($column->getDefault() !== '') {
			$column->setDefault('');
		}

		$table = $schema->getTable('flow_operations');
		$column = $table->getColumn('class');
		if ($column->getDefault() !== '') {
			$column->setDefault('');
		}
		$column = $table->getColumn('name');
		if ($column->getDefault() !== '') {
			$column->setDefault('');
		}
		$column = $table->getColumn('entity');
		if ($column->getDefault() !== File::class) {
			$column->setDefault(File::class);
		}

		return $schema;
	}
}
