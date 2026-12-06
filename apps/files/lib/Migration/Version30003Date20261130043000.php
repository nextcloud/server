<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version30003Date20261130043000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$items = $schema->getTable('files_op_items');
		if (!$items->hasColumn('reservations')) {
			$items->addColumn('reservations', Types::TEXT, ['notnull' => false]);
			$items->addIndex(['state'], 'files_op_state_idx');
		}
		if (!$schema->hasTable('files_op_admission')) {
			$lock = $schema->createTable('files_op_admission');
			$lock->addColumn('id', Types::INTEGER);
			$lock->setPrimaryKey(['id']);
		}
		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('files_op_admission')->setMaxResults(1);
		$result = $qb->executeQuery();
		try {
			$found = $result->fetchOne();
		} finally {
			$result->closeCursor();
		}
		if ($found === false) {
			$insert = $this->db->getQueryBuilder()->insert('files_op_admission');
			$insert->setValue('id', $insert->createNamedParameter(1, IQueryBuilder::PARAM_INT));
			$insert->executeStatement();
		}
	}
}
