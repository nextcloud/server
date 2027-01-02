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
use OC\User\Directory\DirectoryEntryRepository;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Schema\IColumn;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Snowflake\ISnowflakeGenerator;
use Override;

#[CreateTable(
	table: 'user_directory',
	columns: ['id', 'uid', 'uid_lower', 'login_name', 'login_name_lower', 'backend', 'external_id', 'external_ref', 'external_ref_hash', 'display_name', 'home', 'password', 'email'],
	description: 'Central directory of the users of all user backends',
	notes: [
		'Users of the database backend are copied from oc_users',
		'email is a copy of the settings/email user preference',
		'uid_lower and login_name_lower are lowercased copies of uid and login_name, for case-insensitive lookups',
		'On MySQL and MariaDB, display_name has a case- and accent-insensitive collation, and user_dir_search holds every searched column, ordered by display name',
	],
)]
final class Version36000Date20261208120000 extends SimpleMigrationStep {
	/** Added to a snowflake id, moves its timestamp by one millisecond */
	private const int SNOWFLAKE_MILLISECOND = 1 << 22;

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly ISnowflakeGenerator $snowflakeGenerator,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('user_directory')) {
			return null;
		}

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
		$table->addColumn('uid_lower', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('login_name', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('login_name_lower', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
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
		$displayName = $table->addColumn('display_name', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$displayNameCollation = DirectoryEntryRepository::getDisplayNameCollation($this->connection);
		if ($displayNameCollation !== null) {
			$this->getDoctrineColumn($displayName)->setPlatformOptions(['charset' => 'utf8mb4', 'collation' => $displayNameCollation]);
		}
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
		$table->addUniqueIndex(['uid_lower'], 'user_dir_uid_lower');
		$table->addUniqueIndex(['login_name_lower'], 'user_dir_login_name_lower');
		if ($displayNameCollation !== null) {
			// lets the user search read users in display name order from the index alone
			$table->addIndex(['backend', 'display_name', 'uid', 'login_name', 'email'], 'user_dir_search');
		}
		$table->addUniqueIndex(['backend', 'external_id'], 'user_dir_backend_ext');
		if ($this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_ORACLE) {
			// a unique index of Oracle would allow a single user without external reference per backend
			$table->addIndex(['external_ref_hash', 'backend'], 'user_dir_ext_ref_hash');
		} else {
			$table->addUniqueIndex(['external_ref_hash', 'backend'], 'user_dir_ext_ref_hash');
		}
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

		$idAfter = $this->getSmallestId();
		$millisecond = self::SNOWFLAKE_MILLISECOND;
		$email = $this->connection->getQueryBuilder()->expr()->castColumn('p.configvalue', IQueryBuilder::PARAM_STR);

		// Users copied by an earlier run, interrupted before oc_users was dropped, are skipped.
		// LENGTH() excludes empty user ids, which Oracle can't compare with ''.
		$this->connection->executeStatement(<<<SQL
			INSERT INTO `*PREFIX*user_directory` (
				`id`,
				`uid`, `uid_lower`,
				`login_name`, `login_name_lower`,
				`backend`, `external_id`,
				`display_name`,
				`password`,
				`email`
			)
			SELECT
				$idAfter - ROW_NUMBER() OVER (ORDER BY `u`.`uid`) * $millisecond,
				`u`.`uid`, `u`.`uid_lower`,
				`u`.`uid`, `u`.`uid_lower`,
				'database', `u`.`uid`,
				`u`.`displayname`,
				NULLIF(`u`.`password`, ''),
				NULLIF(LOWER(TRIM($email)), '')
			FROM `*PREFIX*users` `u`
			LEFT JOIN `*PREFIX*preferences` `p`
				ON `p`.`userid` = `u`.`uid` AND `p`.`appid` = 'settings' AND `p`.`configkey` = 'email'
			LEFT JOIN `*PREFIX*user_directory` `d`
				ON `d`.`uid` = `u`.`uid`
			WHERE `d`.`id` IS NULL AND LENGTH(`u`.`uid`) > 0
			SQL);
	}

	/**
	 * Smallest snowflake id of the directory: earlier ones are unused and, being of the past, won't be generated later
	 */
	private function getSmallestId(): string {
		$select = $this->connection->getQueryBuilder();
		$select->select($select->func()->min('id'))
			->from('user_directory');
		$result = $select->executeQuery();
		/** @var int|string|false|null $id */
		$id = $result->fetchOne();
		$result->closeCursor();

		return $id === null || $id === false ? $this->snowflakeGenerator->nextId() : (string)$id;
	}
}
