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
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Snowflake\ISnowflakeGenerator;

/**
 * @extends Repository<DirectoryEntry>
 * @psalm-suppress ClassMustBeFinal For unit tests
 */
class DirectoryEntryRepository extends Repository {
	public const string entityClass = DirectoryEntry::class;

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

	public function findByExternalRefHash(string $hash): ?DirectoryEntry {
		$qb = $this->getSelectQueryBuilder();
		return $qb->where($qb->expr()->eq('externalRefHash', $hash))
			->getOneOrNullResult();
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
	public function findByExternalRefHashes(array $hashes): array {
		$entries = [];
		foreach (array_chunk($hashes, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->getSelectQueryBuilder();
			foreach ($qb->where($qb->expr()->in('externalRefHash', $chunk))->toIterable() as $entry) {
				$entries[$entry->uid] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function findByEmail(string $backendId, string $email): array {
		[$qb, $relations] = $this->buildSearchQuery($backendId);
		$qb->andWhere($qb->expr()->eq('e.email', $qb->createNamedParameter(DirectoryEntry::normalizeEmail($email))));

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
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	public function search(string $backendId, string $pattern, ?int $limit, ?int $offset, bool $matchEmail): array {
		[$qb, $relations] = $this->buildSearchQuery($backendId);
		$like = $qb->createNamedParameter('%' . $this->connection->escapeLikeParameter($pattern) . '%');
		$conditions = [
			$qb->expr()->iLike('e.uid', $like),
			$qb->expr()->iLike('e.login_name', $like),
			$qb->expr()->iLike('e.display_name', $like),
		];
		if ($matchEmail) {
			$conditions[] = $qb->expr()->iLike('e.email', $like);
		}
		$qb->andWhere($qb->expr()->orX(...$conditions));

		return $this->fetchPage($qb, $relations, $limit, $offset);
	}

	/**
	 * @return array<array-key, DirectoryEntry> by user id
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
				$qb->expr()->iLike('e.login_name', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('e.display_name', $qb->createNamedParameter($like)),
			));

		return $this->fetchPage($qb, $relations, $limit, $offset);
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
	public function findByBackend(string $backendId, ?int $limit, ?int $offset, ?string $externalIdPrefix): array {
		$qb = $this->getSelectQueryBuilder();
		$qb->where($qb->expr()->eq('backend', $backendId));
		if ($externalIdPrefix !== null) {
			$qb->andWhere($qb->expr()->like('externalId', $this->connection->escapeLikeParameter($externalIdPrefix) . '%'));
		}
		$qb->orderBy('id');
		if ($limit !== null) {
			$qb->setMaxResults($limit);
		}
		if ($offset !== null) {
			$qb->setFirstResult($offset);
		}
		return $this->indexByUid($qb->getArrayResult());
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
	 * @param array<string, array{attributes: PropertyAttributes, entityInfo: EntityInfo<object>}> $relations
	 * @return array<array-key, DirectoryEntry> by user id
	 */
	private function fetchPage(IQueryBuilder $qb, array $relations, ?int $limit, ?int $offset): array {
		$qb->orderBy($qb->func()->lower('e.display_name'), 'ASC')
			->addOrderBy('e.uid_lower', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset ?? 0);

		return $this->fetchAll($qb, $relations);
	}

	/**
	 * Insert an entry and set its id
	 *
	 * @throws Exception
	 */
	public function insertEntry(DirectoryEntry $entry): void {
		$entry->id = Server::get(ISnowflakeGenerator::class)->nextId();
		$qb = $this->connection->getQueryBuilder();
		$values = [
			'id' => $qb->createNamedParameter($entry->id, IQueryBuilder::PARAM_INT),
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
		];
		$qb->insert($this->getTableName())
			->values($values)
			->executeStatement();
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
