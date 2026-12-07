<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Record the verified issuer and the resource type of received federated shares.
 * Existing rows keep NULL, as neither value can be derived for them.
 */
#[AddColumn(table: 'share_external', name: 'ocm_issuer', type: ColumnType::STRING)]
#[AddColumn(table: 'share_external', name: 'ocm_resource_type', type: ColumnType::STRING)]
class Version36000Date20261207000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('share_external');
		$changed = false;

		foreach (['ocm_issuer' => 255, 'ocm_resource_type' => 64] as $column => $length) {
			if (!$table->hasColumn($column)) {
				$table->addColumn($column, Types::STRING, ['notnull' => false, 'length' => $length]);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}
}
