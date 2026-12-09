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

/**
 * @extends Repository<DirectoryEntry>
 */
class DirectoryEntryRepository extends Repository {
	public const string entityClass = DirectoryEntry::class;

	/**
	 * Find the user with exactly this user id, or else one matching it case-insensitively,
	 * preferring the user who logs in with it over users renamed because of it
	 */
	public function findByUid(string $uid): ?DirectoryEntry {
		$lower = mb_strtolower($uid);
		$qb = $this->getSelectQueryBuilder();
		$qb->where($qb->expr()->orX(
			$qb->expr()->eq('uid', $uid),
			$qb->expr()->eq('uidLower', $lower),
		))->orderBy('id');
		$entries = $qb->getArrayResult();

		$found = null;
		foreach ($entries as $entry) {
			if ($entry->uid === $uid) {
				return $entry;
			}
			if ($found === null || ($found->identifierLower !== $lower && $entry->identifierLower === $lower)) {
				$found = $entry;
			}
		}
		return $found;
	}

	/**
	 * Find the users using $value as user id or as identifier, case-insensitively
	 *
	 * @return list<DirectoryEntry>
	 */
	public function findByUidOrIdentifier(string $value): array {
		$lower = mb_strtolower($value);
		$qb = $this->getSelectQueryBuilder();
		return array_values($qb->where($qb->expr()->orX(
			$qb->expr()->eq('uidLower', $lower),
			$qb->expr()->eq('identifierLower', $lower),
		))->getArrayResult());
	}

	public function findByIdentifier(string $identifier): ?DirectoryEntry {
		$qb = $this->getSelectQueryBuilder();
		return $qb->where($qb->expr()->eq('identifierLower', mb_strtolower($identifier)))
			->getOneOrNullResult();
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
			$qb->expr()->iLike('e.identifier', $like),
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
				$qb->expr()->iLike('e.identifier', $qb->createNamedParameter($like)),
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
		return array_values($qb->getArrayResult());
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
		/** @var EntityInfo<object> $entityInfo */
		$entityInfo = $this->entityManager->getEntityInfo(DirectoryEntry::class);
		[$qb, $relations] = $this->entityManager->buildJoinedSelectQuery($entityInfo);
		$qb->where($qb->expr()->eq('e.backend', $qb->createNamedParameter($backendId)));
		return [$qb, $relations];
	}

	/**
	 * @param array<string, array{attributes: PropertyAttributes, entityInfo: EntityInfo<object>}> $relations
	 * @return list<DirectoryEntry>
	 */
	private function fetchPage(IQueryBuilder $qb, array $relations, ?int $limit, ?int $offset): array {
		$qb->orderBy($qb->func()->lower('e.display_name'), 'ASC')
			->addOrderBy('e.uid_lower', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset ?? 0);

		return iterator_to_array($this->entityManager->yieldJoinedEntities(DirectoryEntry::class, $qb, $relations), false);
	}

	public function findPasswordHash(string $id): ?string {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('password')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$hash = (string)$result->fetchOne();
		$result->closeCursor();
		return $hash === '' ? null : $hash;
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
