<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ITable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version36000Date20261213000000 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$authtoken = $schema->getTable('authtoken');
		$result = false;

		$loginNameColumn = $authtoken->getColumn('login_name');
		if ($loginNameColumn->getLength() !== 255) {
			$loginNameColumn->setLength(255);
			$result = true;
		}

		$result = $this->ensureColumnIsNullable($authtoken, 'type') || $result;
		$result = $this->ensureColumnIsNullable($authtoken, 'last_activity') || $result;
		$result = $this->ensureColumnIsNullable($authtoken, 'last_check') || $result;
		$result = $this->ensureColumnIsNullable($authtoken, 'remember') || $result;

		$expiresColumn = $authtoken->getColumn('expires');
		if ($expiresColumn->getDefault() !== null) {
			$expiresColumn->setDefault(null);
			$result = true;
		}

		return $result ? $schema : null;
	}

	/**
	 * @param ITable $table
	 * @param non-empty-string $columnName
	 */
	protected function ensureColumnIsNullable(ITable $table, string $columnName): bool {
		$column = $table->getColumn($columnName);

		if ($column->getNotnull()) {
			$column->setNotnull(false);
			return true;
		}

		return false;
	}
}
