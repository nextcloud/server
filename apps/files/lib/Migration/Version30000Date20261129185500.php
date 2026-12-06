<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version30000Date20261129185500 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('files_op_batches')) {
			$table = $schema->createTable('files_op_batches');
			$table->addColumn('id', Types::STRING, ['length' => 32]);
			$table->addColumn('owner', Types::STRING, ['length' => 64]);
			$table->addColumn('request_id', Types::STRING, ['length' => 64]);
			$table->addColumn('payload_hash', Types::STRING, ['length' => 64]);
			$table->addColumn('operation', Types::STRING, ['length' => 8]);
			$table->addColumn('state', Types::STRING, ['length' => 16]);
			$table->addColumn('entry_count', Types::INTEGER);
			$table->addColumn('claim_token', Types::STRING, ['length' => 32, 'notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT);
			$table->addColumn('updated_at', Types::BIGINT);
			$table->addColumn('completed_at', Types::BIGINT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['owner', 'request_id'], 'files_op_request_idx');
			$table->addIndex(['owner', 'created_at'], 'files_op_history_idx');
			$table->addIndex(['state', 'updated_at'], 'files_op_pending_idx');
		}

		if (!$schema->hasTable('files_op_items')) {
			$table = $schema->createTable('files_op_items');
			$table->addColumn('batch_id', Types::STRING, ['length' => 32]);
			$table->addColumn('ordinal', Types::INTEGER);
			$table->addColumn('payload', Types::TEXT);
			$table->addColumn('state', Types::STRING, ['length' => 16]);
			$table->addColumn('error', Types::TEXT, ['notnull' => false]);
			$table->addColumn('started_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('completed_at', Types::BIGINT, ['notnull' => false]);
			$table->setPrimaryKey(['batch_id', 'ordinal']);
			$table->addIndex(['batch_id', 'state'], 'files_op_entry_state_idx');
		}
		return $schema;
	}
}
