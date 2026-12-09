<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use Doctrine\DBAL\Schema\Column as DBALColumn;
use OC\DB\Schema\Column;
use OC\Repair\Events\RepairWarningEvent;
use OC\User\Directory\DirectoryEntryRepository;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Snowflake\ISnowflakeGenerator;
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

	/** Rows per insert statement, well below the parameter limits of all databases */
	private const int INSERT_CHUNK_SIZE = 500;

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly ISnowflakeGenerator $snowflakeGenerator,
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

		$collation = DirectoryEntryRepository::getLoginCollation($this->connection);
		$caseDuplicates = $this->getCaseDuplicateUids($collation);
		$takenNames = [];
		$lastUid = null;
		do {
			$rows = $this->getUsersAfter($lastUid, $collation);

			$copied = $this->getCopiedNames(array_column($rows, 'uid'));
			$entries = [];
			foreach ($rows as $row) {
				$uid = $row['uid'];
				$lastUid = $uid;
				if ($uid === '') {
					continue;
				}
				$key = $row['login_key'] ?? mb_strtolower($uid);
				if (isset($copied[$uid])) {
					// Copied by an earlier, interrupted run of this migration
					if (array_key_exists($key, $caseDuplicates)) {
						$caseDuplicates[$key] = true;
					}
					$takenNames[$copied[$uid]] = true;
					continue;
				}
				$name = $uid;
				if (array_key_exists($key, $caseDuplicates)) {
					if ($caseDuplicates[$key]) {
						$name = $this->getFreeName($uid, $takenNames);
						$warning = 'User "' . $uid . '" only differs by case from another user and now logs in as "' . $name . '"';
						$output->warning($warning);
						$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($warning));
					} else {
						$caseDuplicates[$key] = true;
					}
				}
				$entries[] = [$uid, $name, $row];
			}

			$this->connection->beginTransaction();
			try {
				foreach (array_chunk($entries, self::INSERT_CHUNK_SIZE) as $chunk) {
					$insert = $this->connection->getQueryBuilder();
					$insert->insert('user_directory');
					foreach ($chunk as [$uid, $name, $row]) {
						$values = [
							'id' => $insert->createNamedParameter($this->snowflakeGenerator->nextId(), IQueryBuilder::PARAM_INT),
							'uid' => $insert->createNamedParameter($uid),
							'name' => $insert->createNamedParameter($name),
							'backend' => $insert->createNamedParameter('database'),
							'external_id' => $insert->createNamedParameter($uid),
							'display_name' => $insert->createNamedParameter($row['displayname']),
							'password' => $insert->createNamedParameter($row['password'] === '' ? null : $row['password']),
							'email' => $insert->createNamedParameter($this->normalizeEmail($row['email'])),
						];
						if ($collation === null) {
							$values['uid_lower'] = $insert->createNamedParameter(mb_strtolower($uid));
							$values['name_lower'] = $insert->createNamedParameter(mb_strtolower($name));
						}
						$insert->addValues($values);
					}
					$insert->executeStatement();
				}
				$this->connection->commit();
			} catch (\Throwable $throwable) {
				$this->connection->rollBack();
				throw $throwable;
			}
		} while (count($rows) === self::BATCH_SIZE);
	}

	/**
	 * @return list<array{uid: string, displayname: ?string, password: string, email: ?string, login_key?: string}>
	 */
	private function getUsersAfter(?string $lastUid, ?string $collation): array {
		$select = $this->connection->getQueryBuilder();
		$select->select('u.uid', 'u.displayname', 'u.password')
			->selectAlias('pe.configvalue', 'email')
			->from('users', 'u')
			->leftJoin('u', 'preferences', 'pe', $select->expr()->andX(
				$select->expr()->eq('pe.userid', 'u.uid'),
				$select->expr()->eq('pe.appid', $select->expr()->literal('settings')),
				$select->expr()->eq('pe.configkey', $select->expr()->literal('email')),
			))
			->orderBy('u.uid', 'ASC')
			->setMaxResults(self::BATCH_SIZE);
		if ($collation !== null) {
			$select->selectAlias($select->createFunction(DirectoryEntryRepository::getLoginKeyExpression($collation, 'u.uid')), 'login_key');
		}
		if ($lastUid !== null) {
			$select->where($select->expr()->gt('u.uid', $select->createNamedParameter($lastUid)));
		}

		$result = $select->executeQuery();
		/** @var list<array{uid: string, displayname: ?string, password: string, email: ?string, login_key?: string}> $rows */
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Lowercased names of the users of this batch that are already copied
	 *
	 * @param list<string> $uids
	 * @return array<string, string>
	 */
	private function getCopiedNames(array $uids): array {
		if ($uids === []) {
			return [];
		}
		$select = $this->connection->getQueryBuilder();
		$select->select('uid', 'name')
			->from('user_directory')
			->where($select->expr()->eq('backend', $select->createNamedParameter('database')))
			->andWhere($select->expr()->in('uid', $select->createNamedParameter($uids, IQueryBuilder::PARAM_STR_ARRAY)));

		$result = $select->executeQuery();
		$copied = [];
		while ($row = $result->fetchAssociative()) {
			$copied[(string)$row['uid']] = mb_strtolower((string)$row['name']);
		}
		$result->closeCursor();
		return $copied;
	}

	/**
	 * Keys of the user ids shared by several users, which only differ by case
	 *
	 * The keys are lowercased user ids, or comparison keys of the collation of the name column
	 * on MySQL and MariaDB.
	 *
	 * @return array<string, bool> whether the first of these users was copied
	 */
	private function getCaseDuplicateUids(?string $collation): array {
		$select = $this->connection->getQueryBuilder();
		$key = $collation === null
			? $select->func()->lower('uid')
			: $select->createFunction(DirectoryEntryRepository::getLoginKeyExpression($collation, 'uid'));
		$select->select($key)
			->from('users')
			->groupBy($key)
			->having($select->expr()->gt($select->func()->count('uid'), $select->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		$result = $select->executeQuery();
		$keys = array_map(static fn (mixed $key): string => $collation === null ? mb_strtolower((string)$key) : (string)$key, $result->fetchFirstColumn());
		$result->closeCursor();
		return array_fill_keys($keys, false);
	}

	/**
	 * First name of the form "<uid>_<n>" that no user id uses yet, case-insensitively
	 *
	 * @param array<string, true> $takenNames lowercased names already handed out
	 */
	private function getFreeName(string $uid, array &$takenNames): string {
		$select = $this->connection->getQueryBuilder();
		$select->select('uid')
			->from('users')
			->where($select->expr()->eq($select->func()->lower('uid'), $select->createParameter('candidate')))
			->setMaxResults(1);

		for ($n = 1; ; $n++) {
			$suffix = '_' . $n;
			$candidate = mb_substr($uid, 0, 64 - strlen($suffix)) . $suffix;
			$candidateLower = mb_strtolower($candidate);
			if (isset($takenNames[$candidateLower])) {
				continue;
			}
			$result = $select->setParameter('candidate', $candidateLower)->executeQuery();
			$exists = $result->fetchOne() !== false;
			$result->closeCursor();
			if (!$exists) {
				$takenNames[$candidateLower] = true;
				return $candidate;
			}
		}
	}

	private function normalizeEmail(?string $email): ?string {
		$email = mb_strtolower(trim((string)$email));
		return $email === '' ? null : $email;
	}
}
