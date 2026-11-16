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
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(
	table: 'resumable_upload',
	columns: ['id', 'user_id', 'token', 'path', 'size', 'complete'],
	description: 'Upload resources of resumable uploads',
)]
#[AddIndex(table: 'resumable_upload', type: IndexType::PRIMARY)]
#[AddIndex(table: 'resumable_upload', type: IndexType::UNIQUE, description: 'Look up uploads by their token')]
final class Version4000Date20261116120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if ($schema->hasTable('resumable_upload')) {
			return null;
		}

		$table = $schema->createTable('resumable_upload');
		$table->addColumn('id', Types::BIGINT, [
			'notnull' => true,
			'unsigned' => true,
		]);
		$table->addColumn('user_id', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('token', Types::STRING, [
			'notnull' => true,
			'length' => 32,
		]);
		$table->addColumn('path', Types::TEXT, [
			'notnull' => true,
		]);
		$table->addColumn('size', Types::BIGINT, [
			'notnull' => false,
			'unsigned' => true,
		]);
		$table->addColumn('complete', Types::BOOLEAN, [
			'notnull' => false,
			'default' => false,
		]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['token'], 'resumable_upload_token');

		return $schema;
	}
}
