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

#[AddColumn(table: 'oauth2_access_tokens', name: 'code_challenge', type: ColumnType::STRING)]
final class Version030000Date20261218000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		$table = $schema->getTable('oauth2_access_tokens');
		if ($table->hasColumn('code_challenge')) {
			return null;
		}

		// An S256 challenge is always 43 characters. 128 is the longest challenge RFC 7636 allows.
		$table->addColumn('code_challenge', Types::STRING, [
			'notnull' => false,
			'length' => 128,
		]);
		return $schema;
	}
}
