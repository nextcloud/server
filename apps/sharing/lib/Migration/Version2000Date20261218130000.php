<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Sharing\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(table: 'sharing_share_sources_remote', description: 'Complements share sources that represent sources from remote instances, with additional data required by the OCM protocol')]
final class Version2000Date20261218130000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if ($schema->hasTable('sharing_share_sources_remote')) {
			return null;
		}

		$shareTable = $schema->getTable('sharing_share');

		$sourcesRemoteTable = $schema->createTable('sharing_share_sources_remote');
		$sourcesRemoteTable->addColumn('share_id', Types::BIGINT);
		$sourcesRemoteTable->addColumn('source_value', Types::STRING, ['length' => 255]);
		$sourcesRemoteTable->addColumn('provider_id', Types::STRING, ['length' => 255]);
		$sourcesRemoteTable->addColumn('name', Types::STRING, ['length' => 4000]);
		$sourcesRemoteTable->addColumn('shared_secret', Types::STRING, ['length' => 64]);
		$sourcesRemoteTable->addColumn('access_token', Types::STRING, ['length' => 4000, 'notnull' => false]);
		$sourcesRemoteTable->setPrimaryKey(['share_id', 'source_value']);
		$sourcesRemoteTable->addForeignKeyConstraint($shareTable->getName(), ['share_id'], ['id'], ['onDelete' => 'CASCADE']);
		$sourcesRemoteTable->addUniqueIndex(['source_value']);
		$sourcesRemoteTable->addUniqueIndex(['shared_secret', 'provider_id']);
		$sourcesRemoteTable->addIndex(['provider_id']);

		return $schema;
	}
}
