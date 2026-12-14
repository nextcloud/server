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
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[AddColumn(table: 'authtoken', name: 'login_id', type: ColumnType::BIGINT, description: 'id of the first token of the login a renewed session token belongs to')]
#[AddIndex(table: 'authtoken', type: IndexType::INDEX, description: 'finds the tokens of a login')]
#[AddColumn(table: 'authtoken', name: 'superseded_at', type: ColumnType::INTEGER, description: 'when a renewal replaced the session token, which stays valid for a grace period')]
#[AddIndex(table: 'authtoken', type: IndexType::INDEX, description: 'counts the logins that were active in a time frame without reading the tokens')]
#[DropIndex(table: 'authtoken', type: IndexType::INDEX, description: 'remove the index on last_activity alone, as the new index starts with that column')]
#[AddColumn(table: 'remember_login_tokens', name: 'superseded_at', type: ColumnType::INTEGER, description: 'when a remember-me login replaced the token, which stays valid for a grace period')]
class Version36000Date20261027192721 extends SimpleMigrationStep {

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		$table = $schema->getTable('authtoken');
		if (!$table->hasColumn('login_id')) {
			// Holds values of `id`, which is an integer or, after `occ db:convert-filecache-bigint`, a bigint
			$table->addColumn('login_id', Types::BIGINT, [
				'notnull' => false,
				'unsigned' => true,
			]);
			$table->addIndex(['login_id'], 'authtoken_login_id_idx');
		}
		if (!$table->hasColumn('superseded_at')) {
			$table->addColumn('superseded_at', Types::INTEGER, [
				'notnull' => false,
				'length' => 4,
				'unsigned' => true,
			]);
		}
		if (!$table->hasIndex('authtoken_activity_login_idx')) {
			$table->addIndex(['last_activity', 'login_id', 'id'], 'authtoken_activity_login_idx');
		}
		// Tables created before Nextcloud 16 or by ownCloud have the index under the second name
		foreach (['authtoken_last_activity_idx', 'authtoken_last_activity_index'] as $indexName) {
			if ($table->hasIndex($indexName)) {
				$table->dropIndex($indexName);
			}
		}

		$table = $schema->getTable('remember_login_tokens');
		if (!$table->hasColumn('superseded_at')) {
			$table->addColumn('superseded_at', Types::INTEGER, [
				'notnull' => false,
				'length' => 4,
				'unsigned' => true,
			]);
		}
		return $schema;
	}
}
