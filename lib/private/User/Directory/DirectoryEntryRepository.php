<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

use OC\AppFramework\ORM\EntityInfo;
use OC\AppFramework\ORM\PropertyAttributes;
use OCP\AppFramework\ORM\Repository;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IParameter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;

/**
 * @extends Repository<DirectoryEntry>
 * @psalm-suppress ClassMustBeFinal For unit tests
 */
class DirectoryEntryRepository extends Repository {
	public const string entityClass = DirectoryEntry::class;

	/** Added to a snowflake id, moves its timestamp by one millisecond */
	private const int SNOWFLAKE_MILLISECOND = 1 << 22;

	/**
	 * Case- and accent-insensitive collation of the display_name column on MySQL and MariaDB
	 *
	 * It orders display names alphabetically and lets the user search ignore accents.
	 */
	public static function getDisplayNameCollation(IDBConnection $connection): ?string {
		return match ($connection->getDatabaseProvider(true)) {
			IDBConnection::PLATFORM_MYSQL => 'utf8mb4_0900_ai_ci',
			IDBConnection::PLATFORM_MARIADB => 'utf8mb4_uca1400_nopad_ai_ci',
			default => null,
		};
	}

	/**
	 * Column definition of display_name with the collation of {@see self::getDisplayNameCollation()}
	 */
	public static function getDisplayNameDefinition(string $collation): string {
		return 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE ' . $collation . ' NULL';
	}

	public function findByUid(string $uid): ?DirectoryEntry {
		[$qb, $relations] = $this->buildSelectQuery();
		$qb->where($this->matchUid($qb, $uid));
		$entries = $this->fetchAll($qb, $relations);
		return reset($entries) ?: null;
	}

	/**
	 * Find the users using $value as user id or as login name, case-insensitively
	 *
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByUidOrLoginName(string $value): array {
		[$qb, $relations] = $this->buildSelectQuery();
		$qb->where($qb->expr()->orX(
			$this->matchUid($qb, $value),
			$this->matchLoginName($qb, $value),
		));
		return $this->fetchAll($qb, $relations);
	}

	public function findByLoginName(string $loginName): ?DirectoryEntry {
		[$qb, $relations] = $this->buildSelectQuery();
		$qb->where($this->matchLoginName($qb, $loginName))
			->setMaxResults(1);
		$entries = $this->fetchAll($qb, $relations);
		return reset($entries) ?: null;
	}

	public function findByExternalRefHash(string $backendId, string $hash): ?DirectoryEntry {
		$qb = $this->getSelectQueryBuilder();
		return $qb->where(
			$qb->expr()->eq('backend', $backendId),
			$qb->expr()->eq('externalRefHash', $hash),
		)->getOneOrNullResult();
	}

	/**
	 * @param list<string> $externalIds
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByExternalIds(string $backendId, array $externalIds): array {
		$entries = [];
		foreach (array_chunk($externalIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->getSelectQueryBuilder();
			$query = $qb->where(
				$qb->expr()->eq('backend', $backendId),
				$qb->expr()->in('externalId', $chunk),
			);
			foreach ($query->toIterable() as $entry) {
				$entries[$entry->uid] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * @param list<string> $hashes
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByExternalRefHashes(string $backendId, array $hashes): array {
		$entries = [];
		foreach (array_chunk($hashes, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->getSelectQueryBuilder();
			$query = $qb->where(
				$qb->expr()->eq('backend', $backendId),
				$qb->expr()->in('externalRefHash', $chunk),
			);
			foreach ($query->toIterable() as $entry) {
				$entries[$entry->uid] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByEmail(string $backendId, string $email): array {
		$qb = $this->buildSearchQuery($backendId);
		$qb->andWhere($qb->expr()->eq('e.email', $qb->createNamedParameter(DirectoryEntry::normalizeEmail($email))));

		return $this->fetchPage($qb, null, null);
	}

	public function findByExternalId(string $backendId, string $externalId): ?DirectoryEntry {
		$qb = $this->getSelectQueryBuilder();
		return $qb->where(
			$qb->expr()->eq('backend', $backendId),
			$qb->expr()->eq('externalId', $externalId),
		)->getOneOrNullResult();
	}

	/**
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function search(string $backendId, string $pattern, ?int $limit, ?int $offset, bool $matchEmail): array {
		$qb = $this->buildSearchQuery($backendId);
		$like = $qb->createNamedParameter('%' . $this->connection->escapeLikeParameter($pattern) . '%');
		$conditions = [
			$qb->expr()->iLike('e.uid', $like),
			$qb->expr()->iLike('e.login_name', $like),
			$this->likeDisplayName($qb, $like),
		];
		if ($matchEmail) {
			$conditions[] = $qb->expr()->iLike('e.email', $like);
		}
		$qb->andWhere($qb->expr()->orX(...$conditions));

		return $this->fetchPage($qb, $limit, $offset);
	}

	/**
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function searchKnownUsers(string $backendId, string $searcher, string $pattern, ?int $limit, ?int $offset): array {
		$qb = $this->buildSearchQuery($backendId);
		$like = '%' . $this->connection->escapeLikeParameter($pattern) . '%';
		$qb->innerJoin('e', 'known_users', 'k', $qb->expr()->andX(
			$qb->expr()->eq('k.known_user', 'e.uid'),
			$qb->expr()->eq('k.known_to', $qb->createNamedParameter($searcher)),
		))
			->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('e.uid', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('e.login_name', $qb->createNamedParameter($like)),
				$this->likeDisplayName($qb, $qb->createNamedParameter($like)),
			));

		return $this->fetchPage($qb, $limit, $offset);
	}

	/**
	 * Store the copy of the email address of a user, set with {@see UserDirectory::setEmail()}
	 */
	public function updateEmail(string $uid, ?string $email): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('email', $qb->createNamedParameter(DirectoryEntry::normalizeEmail($email)))
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->executeStatement();
	}

	/**
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByBackend(string $backendId, int $limit, ?string $afterId, ?string $externalIdPrefix): array {
		$qb = $this->getSelectQueryBuilder();
		$qb->where($qb->expr()->eq('backend', $backendId));
		if ($afterId !== null) {
			$qb->andWhere($qb->expr()->gt('id', $afterId));
		}
		if ($externalIdPrefix !== null) {
			$qb->andWhere($qb->expr()->like('externalId', $this->connection->escapeLikeParameter($externalIdPrefix) . '%'));
		}
		$qb->orderBy('id')
			->setMaxResults($limit);
		return $this->indexByUid($qb->getArrayResult());
	}

	/**
	 * Find the users using any of these values as user id or login name, case-insensitively
	 *
	 * @param list<string> $values
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByUidsOrLoginNames(array $values): array {
		$entries = [];
		foreach (array_chunk($values, intdiv(IQueryBuilder::MAX_IN_PARAMETERS, 2)) as $chunk) {
			[$qb, $relations] = $this->buildSelectQuery();
			$parameter = $qb->createNamedParameter(array_map(mb_strtolower(...), $chunk), IQueryBuilder::PARAM_STR_ARRAY);
			$qb->where($qb->expr()->orX(
				$qb->expr()->in('e.uid_lower', $parameter),
				$qb->expr()->in('e.login_name_lower', $parameter),
			));
			$entries += $this->fetchAll($qb, $relations);
		}
		return $entries;
	}

	/**
	 * Entries with one of these user ids, compared exactly
	 *
	 * @param list<string> $uids
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByUids(array $uids): array {
		$entries = [];
		foreach (array_chunk($uids, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->getSelectQueryBuilder();
			foreach ($qb->where($qb->expr()->in('uid', $chunk))->toIterable() as $entry) {
				$entries[$entry->uid] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * @throws Exception
	 */
	public function insertEntry(DirectoryEntry $entry): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert($this->getTableName())
			->values([
				'id' => $qb->createNamedParameter((string)$entry->id, IQueryBuilder::PARAM_INT),
				'uid' => $qb->createNamedParameter($entry->uid),
				'uid_lower' => $qb->createNamedParameter(mb_strtolower($entry->uid)),
				'login_name' => $qb->createNamedParameter($entry->loginName),
				'login_name_lower' => $qb->createNamedParameter(mb_strtolower($entry->loginName)),
				'backend' => $qb->createNamedParameter($entry->backend),
				'external_id' => $qb->createNamedParameter($entry->externalId),
				'external_ref' => $qb->createNamedParameter($entry->externalRef),
				'external_ref_hash' => $qb->createNamedParameter($entry->externalRefHash),
				'display_name' => $qb->createNamedParameter($entry->displayName),
				'home' => $qb->createNamedParameter($entry->home),
				'password' => $qb->createNamedParameter($entry->passwordHash),
				'email' => $qb->createNamedParameter($entry->email),
			])
			->executeStatement();
	}

	/**
	 * Insert the users of a query whose user id only has ASCII characters, the only ones all
	 * databases lowercase like PHP does, and skip those taken in the directory or by an
	 * earlier user of the query
	 *
	 * @param IQueryBuilder $users query of the columns uid, external_id, external_ref, external_ref_hash, display_name, home and password
	 * @param string $idAfter snowflake id, each user gets the id of an earlier millisecond
	 * @return int number of users inserted
	 * @throws Exception
	 */
	public function insertFrom(string $backendId, IQueryBuilder $users, string $idAfter): int {
		$qb = $this->connection->getQueryBuilder();
		$octets = $qb->func()->octetLength('u.uid');
		$characters = $qb->func()->charLength('u.uid');
		$email = $qb->expr()->castColumn('p.configvalue', IQueryBuilder::PARAM_STR);
		$millisecond = self::SNOWFLAKE_MILLISECOND;

		return $this->connection->executeStatement(<<<SQL
			INSERT INTO `*PREFIX*user_directory` (
				`id`,
				`uid`, `uid_lower`,
				`login_name`, `login_name_lower`,
				`backend`, `external_id`,
				`external_ref`, `external_ref_hash`,
				`display_name`,
				`home`,
				`password`,
				`email`
			)
			SELECT
				$idAfter - ROW_NUMBER() OVER (ORDER BY `n`.`uid`) * $millisecond,
				`n`.`uid`, `n`.`uid_lower`,
				`n`.`uid`, `n`.`uid_lower`,
				`n`.`backend`, `n`.`external_id`,
				`n`.`external_ref`, `n`.`external_ref_hash`,
				NULLIF(`n`.`display_name`, ''),
				NULLIF(`n`.`home`, ''),
				NULLIF(`n`.`password`, ''),
				NULLIF(LOWER(TRIM($email)), '')
			FROM (
				SELECT
					`u`.*,
					:directory_backend AS `backend`,
					LOWER(`u`.`uid`) AS `uid_lower`,
					ROW_NUMBER() OVER (PARTITION BY LOWER(`u`.`uid`) ORDER BY `u`.`uid`) AS `uid_rank`,
					ROW_NUMBER() OVER (PARTITION BY `u`.`external_id` ORDER BY `u`.`uid`) AS `external_id_rank`,
					ROW_NUMBER() OVER (PARTITION BY `u`.`external_ref_hash` ORDER BY `u`.`uid`) AS `external_ref_rank`
				FROM ({$users->getSQL()}) `u`
				WHERE $octets = $characters AND $characters > 0
			) `n`
			LEFT JOIN `*PREFIX*preferences` `p`
				ON `p`.`userid` = `n`.`uid` AND `p`.`appid` = 'settings' AND `p`.`configkey` = 'email'
			WHERE `n`.`uid_rank` = 1
				AND `n`.`external_id_rank` = 1
				AND (`n`.`external_ref_rank` = 1 OR `n`.`external_ref_hash` IS NULL)
				AND NOT EXISTS (
					SELECT 1 FROM `*PREFIX*user_directory` `d` WHERE `d`.`uid_lower` = `n`.`uid_lower`
				)
				AND NOT EXISTS (
					SELECT 1 FROM `*PREFIX*user_directory` `d` WHERE `d`.`login_name_lower` = `n`.`uid_lower`
				)
				AND NOT EXISTS (
					SELECT 1 FROM `*PREFIX*user_directory` `d`
					WHERE `d`.`backend` = `n`.`backend` AND `d`.`external_id` = `n`.`external_id`
				)
				AND NOT EXISTS (
					SELECT 1 FROM `*PREFIX*user_directory` `d`
					WHERE `d`.`backend` = `n`.`backend` AND `d`.`external_ref_hash` = `n`.`external_ref_hash`
				)
			SQL,
			$users->getParameters() + ['directory_backend' => $backendId],
			$users->getParameterTypes(),
		);
	}

	public function findSmallestId(): ?string {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->min('id'))
			->from($this->getTableName());
		$result = $qb->executeQuery();
		/** @var int|string|false|null $id */
		$id = $result->fetchOne();
		$result->closeCursor();
		return $id === null || $id === false ? null : (string)$id;
	}

	/**
	 * Users of a query which {@see self::insertFrom()} leaves out for the characters of their user id
	 *
	 * @return list<array<string, ?string>>
	 */
	public function findNonAsciiUsersOf(IQueryBuilder $users): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('u.*')
			->from($this->asTable($qb, $users), 'u')
			->where($qb->expr()->neq($qb->func()->octetLength('u.uid'), $qb->func()->charLength('u.uid')));
		$result = $qb->executeQuery();
		/** @var list<array<string, ?string>> $rows */
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return $rows;
	}

	/**
	 * User ids of a query, ordered, that don't belong to a user of the backend
	 *
	 * @return list<string>
	 */
	public function findUnassignedUidsOf(string $backendId, IQueryBuilder $users, int $limit, string $afterUid): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('u.uid')
			->from($this->asTable($qb, $users), 'u')
			->leftJoin('u', $this->getTableName(), 'd', $qb->expr()->andX(
				$qb->expr()->eq('d.uid', 'u.uid'),
				$qb->expr()->eq('d.backend', $qb->createNamedParameter($backendId, placeHolder: ':directory_backend')),
			))
			->where($qb->expr()->isNull('d.id'))
			->andWhere($qb->expr()->gt($qb->func()->charLength('u.uid'), $qb->createFunction('0')))
			->orderBy('u.uid')
			->setMaxResults($limit);
		if ($afterUid !== '') {
			$qb->andWhere($qb->expr()->gt('u.uid', $qb->createNamedParameter($afterUid, placeHolder: ':directory_after')));
		}
		$result = $qb->executeQuery();
		$uids = array_map(strval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $uids;
	}

	/**
	 * Use a query as a table of another query, which takes over its parameters
	 */
	private function asTable(IQueryBuilder $qb, IQueryBuilder $users): IQueryFunction {
		/** @var array<string, int|string|null> $types */
		$types = $users->getParameterTypes();
		/** @var array<string, mixed> $parameters */
		$parameters = $users->getParameters();
		/** @var mixed $value */
		foreach ($parameters as $name => $value) {
			$qb->setParameter($name, $value, $types[$name] ?? null);
		}
		return $qb->createFunction('(' . $users->getSQL() . ')');
	}

	public function deleteByBackend(string $backendId): int {
		return $this->deleteBy(['backend' => $backendId]);
	}

	public function countByBackend(string $backendId, ?string $externalIdPrefix): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('backend', $qb->createNamedParameter($backendId)));
		if ($externalIdPrefix !== null) {
			$qb->andWhere($qb->expr()->like('external_id', $qb->createNamedParameter($this->connection->escapeLikeParameter($externalIdPrefix) . '%')));
		}
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Query for the user ids of matching users of a backend, completed by the caller
	 */
	private function buildSearchQuery(string $backendId): IQueryBuilder {
		$qb = $this->connection->getQueryBuilder();
		return $qb->select('e.uid')
			->from($this->getTableName(), 'e')
			->where($qb->expr()->eq('e.backend', $qb->createNamedParameter($backendId)));
	}

	/**
	 * @return array{0: IQueryBuilder, 1: array<string, array{attributes: PropertyAttributes, entityInfo: EntityInfo<object>}>}
	 */
	private function buildSelectQuery(): array {
		/** @var EntityInfo<object> $entityInfo */
		$entityInfo = $this->entityManager->getEntityInfo(DirectoryEntry::class);
		return $this->entityManager->buildJoinedSelectQuery($entityInfo);
	}

	/**
	 * @param array<string, array{attributes: PropertyAttributes, entityInfo: EntityInfo<object>}> $relations
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	private function fetchAll(IQueryBuilder $qb, array $relations): array {
		return $this->indexByUid($this->entityManager->yieldJoinedEntities(DirectoryEntry::class, $qb, $relations));
	}

	/**
	 * @param iterable<DirectoryEntry> $entries
	 * @return array<array-key, DirectoryEntry> by user id, numeric ones are integer keys
	 */
	private function indexByUid(iterable $entries): array {
		$byUid = [];
		foreach ($entries as $entry) {
			$byUid[$entry->uid] = $entry;
		}
		return $byUid;
	}

	private function matchUid(IQueryBuilder $qb, string $uid): string {
		return $qb->expr()->eq('e.uid_lower', $qb->createNamedParameter(mb_strtolower($uid)));
	}

	private function matchLoginName(IQueryBuilder $qb, string $loginName): string {
		return $qb->expr()->eq('e.login_name_lower', $qb->createNamedParameter(mb_strtolower($loginName)));
	}

	/**
	 * Case-insensitive match of display_name, whose collation is case-insensitive on MySQL and MariaDB
	 */
	private function likeDisplayName(IQueryBuilder $qb, IParameter|string $like): string {
		return self::getDisplayNameCollation($this->connection) === null
			? $qb->expr()->iLike('e.display_name', $like)
			: $qb->expr()->like('e.display_name', $like);
	}

	/**
	 * A page of the users found by a search query, in display name order
	 *
	 * The user ids are selected before the entries, so that MySQL and MariaDB find them
	 * in the user_dir_search index alone and stop reading it once the page is full.
	 *
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	private function fetchPage(IQueryBuilder $qb, ?int $limit, ?int $offset): array {
		if (self::getDisplayNameCollation($this->connection) === null) {
			$qb->orderBy($qb->func()->lower('e.display_name'), 'ASC')
				->addOrderBy('e.uid_lower', 'ASC');
		} else {
			$qb->orderBy('e.display_name', 'ASC')
				->addOrderBy('e.uid', 'ASC');
		}
		$result = $qb->setMaxResults($limit)
			->setFirstResult($offset ?? 0)
			->executeQuery();
		$uids = array_map(strval(...), $result->fetchFirstColumn());
		$result->closeCursor();

		$entries = $this->findByUids($uids);
		$page = [];
		foreach ($uids as $uid) {
			if (isset($entries[$uid])) {
				$page[$uid] = $entries[$uid];
			}
		}
		return $page;
	}

	/**
	 * Columns to update for a new login name
	 *
	 * @return array{login_name: string, login_name_lower: string}
	 */
	public function getLoginNameColumns(string $loginName): array {
		return ['login_name' => $loginName, 'login_name_lower' => mb_strtolower($loginName)];
	}

	/**
	 * Update only these columns of an entry, keeping concurrent changes to its other columns
	 *
	 * @param non-empty-array<string, ?string> $values values by column name
	 * @throws Exception
	 */
	public function updateColumns(string $id, array $values): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update($this->getTableName());
		foreach ($values as $column => $value) {
			$qb->set($column, $qb->createNamedParameter($value));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
