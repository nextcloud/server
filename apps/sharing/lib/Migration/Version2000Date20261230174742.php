<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Migration;

use Closure;
use OC\Sharing\InstanceMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[ModifyColumn(table: 'sharing_share', name: 'owner_instance_id')]
#[ModifyColumn(table: 'sharing_share_recipients', name: 'initiator_instance_id')]
#[ModifyColumn(table: 'sharing_share_recipients', name: 'recipient_instance_id')]
final class Version2000Date20261230174742 extends SimpleMigrationStep {
	public const array INSTANCE_COLUMNS = [
		'sharing_share' => ['owner_instance_id'],
		'sharing_share_recipients' => ['initiator_instance_id', 'recipient_instance_id'],
	];

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly InstanceMapper $instanceMapper,
	) {
	}

	#[Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->connection->beginTransaction();

		$this->instanceMapper->ensureLocalMapping();

		foreach (self::INSTANCE_COLUMNS as $table => $columns) {
			foreach ($columns as $column) {
				$this->migrateInstanceIds($table, $column);
			}
		}
		$this->connection->commit();
	}

	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;
		foreach (self::INSTANCE_COLUMNS as $table => $columns) {
			foreach ($columns as $column) {
				$changed = $changed || $this->adjustSchema($schema, $table, $column);
			}
		}
		return $changed ? null: $schema;
	}

	private function migrateInstanceIds(string $table, string $column): void {
		$query = $this->connection->getQueryBuilder();
		$query->update($table)
			->set($column, $query->createNamedParameter(InstanceMapper::LOCAL_INSTANCE_ID, IQueryBuilder::PARAM_INT))
			->where($query->expr()->isNull($column));
		$query->executeStatement();
	}

	/**
	 * @param non-empty-string $tableName
	 * @param non-empty-string $columnName
	 */
	private function adjustSchema(ISchemaWrapper $schema, string $tableName, string $columnName): bool {
		if ($schema->hasTable($tableName)) {
			$table = $schema->getTable($tableName);
			$column = $table->getColumn($columnName);
			if (!$column->getNotnull()) {
				$column->setNotnull(true);
				return true;
			}
		}
		return false;
	}
}
