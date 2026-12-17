<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Migration;

use Closure;
use NCU\User\Directory\IUserDirectory;
use OC\Repair\Events\RepairWarningEvent;
use OCA\User_LDAP\Mapping\UserMapping;
use OCP\DB\ISchemaWrapper;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DropTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Drops the LDAP user mapping once every user of it is in the user directory
 */
#[DropTable(table: 'ldap_user_mapping', description: 'The LDAP user mapping is stored in oc_user_directory')]
class Version3000Date20261209120001 extends SimpleMigrationStep {
	private const int BATCH_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IUserDirectory $directory,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('ldap_user_mapping')) {
			return null;
		}

		// on a fresh install the table is only part of the planned schema and holds no users
		$uncopied = $this->connection->tableExists('ldap_user_mapping') ? $this->countUncopiedUsers() : 0;
		if ($uncopied > 0) {
			$message = $uncopied . ' LDAP users were not copied to the user directory, so the ldap_user_mapping table is kept and nothing is lost';
			$output->warning($message);
			$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($message));
			return null;
		}

		$schema->dropTable('ldap_user_mapping');
		return $schema;
	}

	/**
	 * Number of mapped users without an LDAP user of the same UUID and user id in the directory
	 */
	private function countUncopiedUsers(): int {
		$uncopied = 0;
		$lastName = null;
		do {
			$select = $this->connection->getQueryBuilder();
			$select->select('owncloud_name', 'directory_uuid')
				->from('ldap_user_mapping')
				->orderBy('owncloud_name', 'ASC')
				->setMaxResults(self::BATCH_SIZE);
			if ($lastName !== null) {
				$select->where($select->expr()->gt('owncloud_name', $select->createNamedParameter($lastName)));
			}
			$result = $select->executeQuery();
			/** @var list<array{owncloud_name: string, directory_uuid: string}> $rows */
			$rows = $result->fetchAllAssociative();
			$result->closeCursor();
			if ($rows === []) {
				break;
			}

			$entries = $this->directory->getByExternalIds(UserMapping::BACKEND_ID, array_values(array_unique(array_column($rows, 'directory_uuid'))));
			foreach ($rows as $row) {
				$entry = $entries[$row['directory_uuid']] ?? null;
				if ($entry?->getLegacyUid() !== $row['owncloud_name']) {
					$uncopied++;
				}
			}
			$lastName = $rows[array_key_last($rows)]['owncloud_name'];
		} while (count($rows) === self::BATCH_SIZE);
		return $uncopied;
	}
}
