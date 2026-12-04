<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'oauth2_access_tokens', name: 'hashed_code_challenge', type: ColumnType::STRING)]
#[AddColumn(table: 'oauth2_access_tokens', name: 'code_challenge_method', type: ColumnType::STRING)]
final class Version030000Date20261202224022 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$modified = false;

		$table = $schema->getTable('oauth2_access_tokens');
		if (!$table->hasColumn('hashed_code_challenge')) {
			$table->addColumn('hashed_code_challenge', Types::STRING, [
				'notnull' => false,
				'length' => 128,
			]);
			$modified = true;
		}

		if (!$table->hasColumn('code_challenge_method')) {
			$table->addColumn('code_challenge_method', Types::STRING, [
				'notnull' => false,
				'length' => 10,
			]);
			$modified = true;
		}

		return $modified ? $schema : null;
	}
}
