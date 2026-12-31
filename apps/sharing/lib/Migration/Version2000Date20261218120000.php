<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Sharing\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[ModifyColumn(table: 'sharing_classmap', name: 'class_name', type: ColumnType::STRING, description: 'Increase class_name length to 255 characters')]
final class Version2000Date20261218120000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		$column = $schema->getTable('sharing_classmap')->getColumn('class_name');
		if ($column->getLength() >= 255) {
			return null;
		}

		$column->setLength(255);
		return $schema;
	}
}
