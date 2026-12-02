<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Migration;

use Closure;
use OCA\Files_Trashbin\BackgroundJob\BackfillFileIds;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'files_trash', name: 'fileid', type: ColumnType::BIGINT, description: 'file id of the item in the trash bin')]
class Version1030Date20261202000000 extends SimpleMigrationStep {
	public function __construct(
		private readonly IJobList $jobList,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('files_trash')) {
			return null;
		}

		$table = $schema->getTable('files_trash');
		if ($table->hasColumn('fileid')) {
			return null;
		}

		$table->addColumn('fileid', Types::BIGINT, [
			'notnull' => false,
			'length' => 20,
		]);
		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->jobList->add(BackfillFileIds::class, ['lastId' => null]);
	}
}
