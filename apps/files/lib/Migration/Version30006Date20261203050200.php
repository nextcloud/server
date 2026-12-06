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

class Version30006Date20261203050200 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$batches = $schema->getTable('files_op_batches');
		$admission = $schema->getTable('files_op_admission');
		if (!$admission->hasColumn('lock_token')) {
			$admission->addColumn('lock_token', Types::STRING, ['length' => 32, 'notnull' => false]);
		}
		if (!$batches->hasColumn('packed_result')) {
			$batches->addColumn('packed_result', Types::TEXT, ['notnull' => false]);
		}
		return $schema;
	}
}
