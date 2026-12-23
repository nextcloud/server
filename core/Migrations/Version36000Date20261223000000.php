<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Instances that added the column before the default in
 * Version18000Date20190920085628 was changed still have an empty string.
 */
#[ModifyColumn(table: 'groups', name: 'displayname', type: ColumnType::STRING, description: 'Align the default with new installations')]
class Version36000Date20261223000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$column = $schema->getTable('groups')->getColumn('displayname');
		if ($column->getDefault() === 'name') {
			return null;
		}

		$column->setDefault('name');

		return $schema;
	}
}
