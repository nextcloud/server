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
use OCP\IDBConnection;

/**
 * @extends Repository<DirectoryEntry>
 * @psalm-suppress ClassMustBeFinal For unit tests
 */
class DirectoryEntryRepository extends Repository {
	public const string entityClass = DirectoryEntry::class;

	/** Rows per insert statement, 13 parameters each, well below the parameter limits of all databases */
	private const int INSERT_CHUNK_SIZE = 500;

	/** Logins per query computing their comparison keys */
	private const int KEY_CHUNK_SIZE = 500;

	/**
	 * Case-insensitive collation of the name column on MySQL and MariaDB
	 *
	 * Other databases compare lowercased copies of the user id and the name instead,
	 * in the uid_lower and name_lower columns.
	 */
	public static function getLoginCollation(IDBConnection $connection): ?string {
		return match ($connection->getDatabaseProvider(true)) {
			IDBConnection::PLATFORM_MYSQL => 'utf8mb4_0900_as_ci',
			IDBConnection::PLATFORM_MARIADB => 'utf8mb4_uca1400_nopad_as_ci',
			default => null,
		};
	}

	/**
	 * Column definition of uid_ci, the virtual copy of the user id with the case-insensitive collation
	 */
	public static function getUidCiDefinition(string $collation): string {
		return 'VARCHAR(64) CHARACTER SET utf8mb4 COLLATE ' . $collation . ' GENERATED ALWAYS AS (`uid`) VIRTUAL';
	}

	/**
	 * Column definition of name with the case-insensitive collation
	 */
	public static function getNameDefinition(string $collation): string {
		return 'VARCHAR(64) CHARACTER SET utf8mb4 COLLATE ' . $collation . ' NOT NULL';
	}

	/**
	 * SQL for a key of the login in $sql, equal for logins the collation considers equal
	 */
	public static function getLoginKeyExpression(string $collation, string $sql): string {
		return 'HEX(WEIGHT_STRING(CONVERT(' . $sql . ' USING utf8mb4) COLLATE ' . $collation . '))';
	}

	/**
	 * Keys of these logins, equal for logins matching case-insensitively, by login
	 *
	 * @param list<string> $logins
	 * @return array<string, string>
	 */
	public function getLoginKeys(array $logins): array {
		$keys = [];
		$collation = self::getLoginCollation($this->connection);
		if ($collation === null) {
			foreach ($logins as $login) {
				$keys[$login] = mb_strtolower($login);
			}
			return $keys;
		}

		foreach (array_chunk(array_values(array_unique($logins)), self::KEY_CHUNK_SIZE) as $chunk) {
			$qb = $this->connection->getQueryBuilder();
			foreach ($chunk as $position => $login) {
				$qb->selectAlias($qb->createFunction(self::getLoginKeyExpression($collation, (string)$qb->createNamedParameter($login))), 'k' . $position);
			}
			$result = $qb->executeQuery();
			$row = $result->fetchAllNumeric()[0] ?? [];
			$result->closeCursor();
			foreach ($chunk as $position => $login) {
				$keys[$login] = (string)($row[$position] ?? '');
			}
		}
		return $keys;
	}

	/**
	 * Find the user with exactly this user id, or else one matching it case-insensitively,
	 * preferring the user who logs in with it over users renamed because of it
	 */
	public function findByUid(string $uid): ?DirectoryEntry {
		[$qb, $relations] = $this->buildSelectQuery();
		$qb->where($qb->expr()->orX(
			$qb->expr()->eq('e.uid', $qb->createNamedParameter($uid)),
			$this->matchUid($qb, $uid),
		))->orderBy('e.id');
		$entries = $this->fetchAll($qb, $relations);

		foreach ($entries as $entry) {
			if ($entry->uid === $uid) {
				return $entry;
			}
		}
		if (count($entries) < 2) {
			return $entries[0] ?? null;
		}

		$keys = $this->getLoginKeys([$uid, ...array_map(static fn (DirectoryEntry $entry): string => $entry->name, $entries)]);
		foreach ($entries as $entry) {
			if ($keys[$entry->name] === $keys[$uid]) {
				return $entry;
			}
		}
		return $entries[0];
	}

	/**
	 * Find the users using $value as user id or as name, case-insensitively
	 *
	 * @return list<DirectoryEntry>
	 */
	public function findByUidOrName(string $value): array {
		[$qb, $relations] = $this->buildSelectQuery();
		$qb->where($qb->expr()->orX(
			$this->matchUid($qb, $value),
			$this->matchName($qb, $value),
		));
		return $this->fetchAll($qb, $relations);
	}

	public function findByName(string $name): ?DirectoryEntry {
		[$qb, $relations] = $this->buildSelectQuery();
		$qb->where($this->matchName($qb, $name))
			->setMaxResults(1);
		return $this->fetchAll($qb, $relations)[0] ?? null;
	}

	public function findByExternalRefHash(string $hash): ?DirectoryEntry {
		$qb = $this->getSelectQueryBuilder();
		return $qb->where($qb->expr()->eq('externalRefHash', $hash))
			->getOneOrNullResult();
	}

	/**
	 * @param list<string> $externalIds
	 * @return list<DirectoryEntry>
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
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * @param list<string> $hashes
	 * @return list<DirectoryEntry>
	 */
	public function findByExternalRefHashes(array $hashes): array {
		$entries = [];
		foreach (array_chunk($hashes, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->getSelectQueryBuilder();
			foreach ($qb->where($qb->expr()->in('externalRefHash', $chunk))->toIterable() as $entry) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * @return list<DirectoryEntry>
	 */
	public function findByEmail(string $backendId, string $email): array {
		[$qb, $relations] = $this->buildSearchQuery($backendId);
		$qb->andWhere($qb->expr()->eq('e.email', $qb->createNamedParameter($this->normalizeEmail($email))));

		return $this->fetchPage($qb, $relations, null, null);
	}

	public function findByExternalId(string $backendId, string $externalId): ?DirectoryEntry {
		$qb = $this->getSelectQueryBuilder();
		return $qb->where(
			$qb->expr()->eq('backend', $backendId),
			$qb->expr()->eq('externalId', $externalId),
		)->getOneOrNullResult();
	}

	/**
	 * @return list<DirectoryEntry>
	 */
	public function search(string $backendId, string $pattern, ?int $limit, ?int $offset, bool $matchEmail): array {
		[$qb, $relations] = $this->buildSearchQuery($backendId);
		$like = $qb->createNamedParameter('%' . $this->connection->escapeLikeParameter($pattern) . '%');
		$conditions = [
			$qb->expr()->iLike('e.uid', $like),
			$this->likeName($qb, $like),
			$qb->expr()->iLike('e.display_name', $like),
		];
		if ($matchEmail) {
			$conditions[] = $qb->expr()->iLike('e.email', $like);
		}
		$qb->andWhere($qb->expr()->orX(...$conditions));

		return $this->fetchPage($qb, $relations, $limit, $offset);
	}

	/**
	 * @return list<DirectoryEntry>
	 */
	public function searchKnownUsers(string $backendId, string $searcher, string $pattern, ?int $limit, ?int $offset): array {
		[$qb, $relations] = $this->buildSearchQuery($backendId);
		$like = '%' . $this->connection->escapeLikeParameter($pattern) . '%';
		$qb->innerJoin('e', 'known_users', 'k', $qb->expr()->andX(
			$qb->expr()->eq('k.known_user', 'e.uid'),
			$qb->expr()->eq('k.known_to', $qb->createNamedParameter($searcher)),
		))
			->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('e.uid', $qb->createNamedParameter($like)),
				$this->likeName($qb, $qb->createNamedParameter($like)),
				$qb->expr()->iLike('e.display_name', $qb->createNamedParameter($like)),
			));

		return $this->fetchPage($qb, $relations, $limit, $offset);
	}

	/**
	 * Store the copy of the email address of a user, set with {@see \OC\User\User::setSystemEMailAddress()}
	 */
	public function updateEmail(string $uid, ?string $email): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('email', $qb->createNamedParameter($this->normalizeEmail($email)))
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->executeStatement();
	}

	private function normalizeEmail(?string $email): ?string {
		$email = mb_strtolower(trim((string)$email));
		return $email === '' ? null : $email;
	}

	/**
	 * @return list<DirectoryEntry>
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
		return array_values($qb->getArrayResult());
	}

	/**
	 * Find the users using any of these values as user id or name, case-insensitively
	 *
	 * @param list<string> $values
	 * @return list<DirectoryEntry>
	 */
	public function findByUidsOrNames(array $values): array {
		$lower = self::getLoginCollation($this->connection) === null;
		$entries = [];
		foreach (array_chunk($values, intdiv(IQueryBuilder::MAX_IN_PARAMETERS, 2)) as $chunk) {
			if ($lower) {
				$chunk = array_map(mb_strtolower(...), $chunk);
			}
			[$qb, $relations] = $this->buildSelectQuery();
			$parameter = $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY);
			$qb->where($qb->expr()->orX(
				$qb->expr()->in($lower ? 'e.uid_lower' : 'e.uid_ci', $parameter),
				$qb->expr()->in($lower ? 'e.name_lower' : 'e.name', $parameter),
			));
			foreach ($this->fetchAll($qb, $relations) as $entry) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * Entries with one of these legacy user ids, compared exactly
	 *
	 * @param list<string> $uids
	 * @return list<DirectoryEntry>
	 */
	public function findByUids(array $uids): array {
		$entries = [];
		foreach (array_chunk($uids, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->getSelectQueryBuilder();
			foreach ($qb->where($qb->expr()->in('uid', $chunk))->toIterable() as $entry) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * Insert entries with their ids already set, together with the copy of their email address,
	 * all or none of them
	 *
	 * @param list<array{entry: DirectoryEntry, email: ?string}> $rows
	 * @throws Exception
	 */
	public function insertAll(array $rows): void {
		$lower = self::getLoginCollation($this->connection) === null;
		$this->connection->beginTransaction();
		try {
			foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
				$qb = $this->connection->getQueryBuilder();
				$qb->insert($this->getTableName());
				foreach ($chunk as ['entry' => $entry, 'email' => $email]) {
					$values = [
						'id' => $qb->createNamedParameter((string)$entry->id, IQueryBuilder::PARAM_INT),
						'uid' => $qb->createNamedParameter($entry->uid),
						'name' => $qb->createNamedParameter($entry->name),
						'backend' => $qb->createNamedParameter($entry->backend),
						'external_id' => $qb->createNamedParameter($entry->externalId),
						'external_ref' => $qb->createNamedParameter($entry->externalRef),
						'external_ref_hash' => $qb->createNamedParameter($entry->externalRefHash),
						'display_name' => $qb->createNamedParameter($entry->displayName),
						'home' => $qb->createNamedParameter($entry->home),
						'password' => $qb->createNamedParameter($entry->passwordHash),
						'email' => $qb->createNamedParameter($this->normalizeEmail($email)),
					];
					if ($lower) {
						$values['uid_lower'] = $qb->createNamedParameter(mb_strtolower($entry->uid));
						$values['name_lower'] = $qb->createNamedParameter(mb_strtolower($entry->name));
					}
					$qb->addValues($values);
				}
				$qb->executeStatement();
			}
			$this->connection->commit();
		} catch (\Throwable $throwable) {
			$this->connection->rollBack();
			throw $throwable;
		}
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
	 * @return array{0: IQueryBuilder, 1: array<string, array{attributes: PropertyAttributes, entityInfo: EntityInfo<object>}>}
	 */
	private function buildSearchQuery(string $backendId): array {
		[$qb, $relations] = $this->buildSelectQuery();
		$qb->where($qb->expr()->eq('e.backend', $qb->createNamedParameter($backendId)));
		return [$qb, $relations];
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
	 * @return list<DirectoryEntry>
	 */
	private function fetchAll(IQueryBuilder $qb, array $relations): array {
		return iterator_to_array($this->entityManager->yieldJoinedEntities(DirectoryEntry::class, $qb, $relations), false);
	}

	private function matchUid(IQueryBuilder $qb, string $uid): string {
		return self::getLoginCollation($this->connection) === null
			? $qb->expr()->eq('e.uid_lower', $qb->createNamedParameter(mb_strtolower($uid)))
			: $qb->expr()->eq('e.uid_ci', $qb->createNamedParameter($uid));
	}

	private function matchName(IQueryBuilder $qb, string $name): string {
		return self::getLoginCollation($this->connection) === null
			? $qb->expr()->eq('e.name_lower', $qb->createNamedParameter(mb_strtolower($name)))
			: $qb->expr()->eq('e.name', $qb->createNamedParameter($name));
	}

	/**
	 * Case-insensitive match of the name, which has a utf8mb4 collation of its own on MySQL
	 */
	private function likeName(IQueryBuilder $qb, IParameter|string $like): string {
		return self::getLoginCollation($this->connection) === null
			? $qb->expr()->iLike('e.name', $like)
			: $qb->expr()->like('e.name', $like);
	}

	/**
	 * @param array<string, array{attributes: PropertyAttributes, entityInfo: EntityInfo<object>}> $relations
	 * @return list<DirectoryEntry>
	 */
	private function fetchPage(IQueryBuilder $qb, array $relations, ?int $limit, ?int $offset): array {
		$qb->orderBy($qb->func()->lower('e.display_name'), 'ASC')
			->addOrderBy(self::getLoginCollation($this->connection) === null ? 'e.uid_lower' : 'e.uid', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset ?? 0);

		return $this->fetchAll($qb, $relations);
	}

	/**
	 * Columns to update for a new name
	 *
	 * @return array{name: string, name_lower?: string}
	 */
	public function getNameColumns(string $name): array {
		if (self::getLoginCollation($this->connection) !== null) {
			return ['name' => $name];
		}
		return ['name' => $name, 'name_lower' => mb_strtolower($name)];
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
