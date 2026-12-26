<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use Doctrine\DBAL\Schema\Column as DBALColumn;
use NCU\User\Directory\IUserDirectory;
use NCU\User\Directory\NewDirectoryEntry;
use OC\DB\Schema\Column;
use OC\Repair\Events\RepairWarningEvent;
use OC\User\Directory\DirectoryEntryRepository;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\Types;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(
	table: 'user_directory',
	columns: ['id', 'uid', 'uid_lower', 'uid_ci', 'name', 'name_lower', 'backend', 'external_id', 'external_ref', 'external_ref_hash', 'display_name', 'home', 'password', 'email'],
	description: 'Central directory of the users of all user backends',
	notes: [
		'Users of the database backend are copied from oc_users',
		'email is a copy of the settings/email user preference',
		'On MySQL and MariaDB, name has a case-insensitive collation and uid_ci is a virtual case-insensitive copy of uid; other databases store lowercased copies in uid_lower and name_lower',
	],
)]
final class Version36000Date20261208120000 extends SimpleMigrationStep {
	private const int BATCH_SIZE = 1000;

	public function __construct(
		private readonly IUserDirectory $directory,
		private readonly IDBConnection $connection,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('user_directory')) {
			return null;
		}

		$collation = DirectoryEntryRepository::getLoginCollation($this->connection);
		$table = $schema->createTable('user_directory');
		$table->addColumn('id', Types::BIGINT, [
			'notnull' => true,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('uid', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		if ($collation === null) {
			$table->addColumn('uid_lower', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('name', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('name_lower', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
		} else {
			$this->getDoctrineColumn($table->addColumn('uid_ci', Types::STRING, [
				'length' => 64,
			]))->setColumnDefinition(DirectoryEntryRepository::getUidCiDefinition($collation));
			$this->getDoctrineColumn($table->addColumn('name', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]))->setPlatformOptions(['charset' => 'utf8mb4', 'collation' => $collation]);
		}
		$table->addColumn('backend', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('external_id', Types::STRING, [
			'notnull' => true,
			'length' => 255,
		]);
		$table->addColumn('external_ref', Types::STRING, [
			'notnull' => false,
			'length' => 4000,
		]);
		$table->addColumn('external_ref_hash', Types::STRING, [
			'notnull' => false,
			'length' => 64,
		]);
		$table->addColumn('display_name', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->addColumn('home', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->addColumn('password', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->addColumn('email', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['uid'], 'user_dir_uid');
		if ($collation === null) {
			$table->addIndex(['uid_lower'], 'user_dir_uid_lower');
			$table->addUniqueIndex(['name_lower'], 'user_dir_name_lower');
		} else {
			$table->addIndex(['uid_ci'], 'user_dir_uid_ci');
			$table->addUniqueIndex(['name'], 'user_dir_name');
		}
		$table->addUniqueIndex(['backend', 'external_id'], 'user_dir_backend_ext');
		$table->addUniqueIndex(['external_ref_hash'], 'user_dir_ext_ref_hash');
		$table->addIndex(['email'], 'user_dir_email');

		return $schema;
	}

	/**
	 * The column of Doctrine, for the MySQL options the public schema API doesn't offer
	 */
	private function getDoctrineColumn(IColumn $column): DBALColumn {
		if (!$column instanceof Column) {
			throw new \LogicException('Unexpected column implementation ' . $column::class);
		}
		return $column->getWrappedColumn();
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$schema = $schemaClosure();
		if (!$schema->hasTable('users')) {
			return;
		}

		// Users only differing by case from a user copied before are copied last, so the
		// suffixed name they get can't take the user id of a user not copied yet
		$collation = DirectoryEntryRepository::getLoginCollation($this->connection);
		$caseDuplicates = $this->getCaseDuplicateUids($collation);
		$deferred = [];
		$lastUid = null;
		do {
			$rows = $this->getUsersAfter($lastUid, $collation);
			$entries = [];
			foreach ($rows as $row) {
				$uid = $row['uid'];
				$lastUid = $uid;
				if ($uid === '') {
					continue;
				}
				$entry = new NewDirectoryEntry($uid, $uid, $row['displayname'], passwordHash: $row['password']);
				$key = crc32($row['login_key'] ?? mb_strtolower($uid));
				if ($caseDuplicates[$key] ?? false) {
					$deferred[] = $entry;
				} else {
					if (array_key_exists($key, $caseDuplicates)) {
						$caseDuplicates[$key] = true;
					}
					$entries[] = $entry;
				}
			}
			$this->import($entries, $output);
		} while (count($rows) === self::BATCH_SIZE);
		$this->import($deferred, $output);

		// oc_users is dropped next, so a user the paging skipped must stop the upgrade
		$missing = $this->countUsersNotCopied();
		if ($missing > 0) {
			throw new \RuntimeException($missing . ' users could not be copied to the user directory');
		}
	}

	/**
	 * Users copied by an earlier, interrupted run of this migration are reported as
	 * conflicts with themselves and skipped
	 *
	 * @param list<NewDirectoryEntry> $entries
	 */
	private function import(array $entries, IOutput $output): void {
		if ($entries === []) {
			return;
		}

		$result = $this->directory->import('database', $entries);
		foreach ($result->getConflicts() as $externalId => $holder) {
			/** @psalm-suppress RedundantCastGivenDocblockType numeric user ids are integer keys */
			if ($holder === null || $holder->getBackendId() !== 'database' || $holder->getExternalId() !== (string)$externalId) {
				throw new \RuntimeException('User "' . $externalId . '" could not be copied to the user directory');
			}
		}
		foreach ($result->getRenamed() as $entry) {
			$warning = 'User "' . $entry->getLegacyUid() . '" only differs by case from another user and now logs in as "' . $entry->getName() . '"';
			$output->warning($warning);
			$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($warning));
		}
	}

	/**
	 * @return list<array{uid: string, displayname: ?string, password: string, login_key?: string}>
	 */
	private function getUsersAfter(?string $lastUid, ?string $collation): array {
		$select = $this->connection->getQueryBuilder();
		$select->select('uid', 'displayname', 'password')
			->from('users')
			->orderBy('uid', 'ASC')
			->setMaxResults(self::BATCH_SIZE);
		if ($collation !== null) {
			$select->selectAlias($select->createFunction(DirectoryEntryRepository::getLoginKeyExpression($collation, 'uid')), 'login_key');
		}
		if ($lastUid !== null) {
			$select->where($select->expr()->gt('uid', $select->createNamedParameter($lastUid)));
		}

		$result = $select->executeQuery();
		/** @var list<array{uid: string, displayname: ?string, password: string, login_key?: string}> $rows */
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Users whose user id matches another user's case-insensitively, by a hash of its comparison key
	 *
	 * MySQL and MariaDB compute the key for the collation of the name column. Elsewhere, lowercasing
	 * happens in PHP because SQL LOWER() doesn't fold non-ASCII characters on all databases.
	 * A hash collision only defers a user that didn't need it.
	 *
	 * @return array<int, bool> whether the first of these users was seen
	 */
	private function getCaseDuplicateUids(?string $collation): array {
		$select = $this->connection->getQueryBuilder();
		$select->from('users');
		if ($collation === null) {
			$select->select('uid');
		} else {
			$select->select($select->createFunction(DirectoryEntryRepository::getLoginKeyExpression($collation, 'uid')));
		}
		$result = $select->executeQuery();
		$seen = [];
		$duplicates = [];
		/** @var list{string|int} $row numeric user ids may come back as integers */
		foreach ($result->iterateNumeric() as $row) {
			$key = crc32($collation === null ? mb_strtolower((string)$row[0]) : (string)$row[0]);
			if (isset($seen[$key])) {
				$duplicates[$key] = false;
			}
			$seen[$key] = true;
		}
		$result->closeCursor();
		return $duplicates;
	}

	private function countUsersNotCopied(): int {
		$select = $this->connection->getQueryBuilder();
		$select->select($select->func()->count('u.uid'))
			->from('users', 'u')
			->leftJoin('u', 'user_directory', 'd', $select->expr()->eq('d.uid', 'u.uid'))
			->where($select->expr()->isNull('d.id'));
		$result = $select->executeQuery();
		$notCopied = (int)$result->fetchOne();
		$result->closeCursor();

		// Rows with an empty user id are skipped on purpose; Oracle can't store them
		$empty = $this->connection->getQueryBuilder();
		$empty->select($empty->func()->count('uid'))
			->from('users')
			->where($empty->expr()->eq('uid', $empty->createNamedParameter('')));
		$result = $empty->executeQuery();
		$notCopied -= (int)$result->fetchOne();
		$result->closeCursor();
		return $notCopied;
	}
}
