<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Migration;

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
	table: 'dav_resumable_uploads',
	columns: ['id', 'user_id', 'share_token', 'token', 'target_path', 'dav_path', 'part_path', 'backend', 'multipart_id', 'size', 'complete'],
	description: 'Upload resources of resumable uploads',
)]
#[AddIndex(table: 'dav_resumable_uploads', type: IndexType::PRIMARY)]
#[AddIndex(table: 'dav_resumable_uploads', type: IndexType::UNIQUE, description: 'Look up uploads by their token')]
final class Version3000Date20261117000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if ($schema->hasTable('dav_resumable_uploads')) {
			return null;
		}

		$table = $schema->createTable('dav_resumable_uploads');
		$table->addColumn('id', Types::BIGINT, [
			'notnull' => true,
			'unsigned' => true,
		]);
		$table->addColumn('user_id', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('share_token', Types::STRING, [
			'notnull' => false,
			'length' => 64,
		]);
		$table->addColumn('token', Types::STRING, [
			'notnull' => true,
			'length' => 32,
		]);
		$table->addColumn('target_path', Types::TEXT, [
			'notnull' => true,
		]);
		$table->addColumn('dav_path', Types::TEXT, [
			'notnull' => true,
		]);
		$table->addColumn('part_path', Types::TEXT, [
			'notnull' => true,
		]);
		$table->addColumn('backend', Types::SMALLINT, [
			'notnull' => true,
			'unsigned' => true,
		]);
		$table->addColumn('multipart_id', Types::STRING, [
			'notnull' => false,
			'length' => 512,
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
		$table->addUniqueIndex(['token'], 'dav_resumable_uploads_token');

		return $schema;
	}
}
