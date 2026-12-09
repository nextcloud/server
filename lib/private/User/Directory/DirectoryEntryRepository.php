<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

use NCU\User\Directory\AccountStatus;
use OC\AppFramework\ORM\EntityInfo;
use OC\AppFramework\ORM\PropertyAttributes;
use OCP\AppFramework\ORM\Repository;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * @extends Repository<DirectoryEntry>
 */
class DirectoryEntryRepository extends Repository {
	public const string entityClass = DirectoryEntry::class;

	/**
	 * Find the user with exactly this user id, or else the one matching it case-insensitively
	 */
	public function findByUid(string $uid): ?DirectoryEntry {
		$qb = $this->getSelectQueryBuilder();
		$entry = $qb->where($qb->expr()->eq('uid', $uid))
			->getOneOrNullResult();
		if ($entry !== null) {
			return $entry;
		}

		// A renamed user's lowercase user id is its suffixed identifier, so check the real user id
		$qb = $this->getSelectQueryBuilder();
		$entry = $qb->where($qb->expr()->eq('uidLower', mb_strtolower($uid)))
			->getOneOrNullResult();
		return $entry !== null && mb_strtolower($entry->uid) === mb_strtolower($uid) ? $entry : null;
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
	 * Store the email address of a user, or of all users when $uid is null
	 */
	public function updateEmail(?string $uid, ?string $email): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('email', $qb->createNamedParameter($this->normalizeEmail($email)));
		if ($uid !== null) {
			$qb->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		}
		$qb->executeStatement();
	}

	/**
	 * Store the account status of a user, or of all users when $uid is null
	 */
	public function updateStatus(?string $uid, AccountStatus $status): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($status->value, IQueryBuilder::PARAM_INT));
		if ($uid !== null) {
			$qb->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		}
		$qb->executeStatement();
	}

	/**
	 * Account status matching a `core/enabled` preference value, or null when unset
	 */
	public static function statusFromPreference(?string $value): AccountStatus {
		return $value === null || !in_array(strtolower($value), ['false', '0', 'off', 'no'], true)
			? AccountStatus::Enabled
			: AccountStatus::Disabled;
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

	public function updatePasswordHash(string $id, ?string $hash): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('password', $qb->createNamedParameter($hash))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
