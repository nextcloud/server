<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\RememberLogin;

use OC\AppFramework\ORM\EntityManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\ORM\Repository;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Snowflake\ISnowflakeDecoder;
use OCP\Snowflake\ISnowflakeGenerator;
use Override;

/**
 * @template-extends Repository<RememberLoginToken>
 */
class RememberLoginTokenMapper extends Repository {
	public const string entityClass = RememberLoginToken::class;

	public function __construct(
		IDBConnection $connection,
		EntityManager $entityManager,
		private readonly ISnowflakeGenerator $snowflakeGenerator,
		private readonly ISnowflakeDecoder $snowflakeDecoder,
		private readonly IConfig $config,
	) {
		/** @psalm-suppress InternalMethod */
		parent::__construct($connection, $entityManager);
	}

	#[Override]
	public function insert(object $entity): object {
		/** @var RememberLoginToken $entity */
		$entity->token = $this->hashToken($entity->token);

		return parent::insert($entity);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findByToken(string $token): RememberLoginToken {
		return $this->findOneBy(['token' => $this->hashToken($token)]);
	}

	public function deleteByToken(string $token): int {
		return $this->deleteBy(['token' => $this->hashToken($token)]);
	}

	/**
	 * Removes every remembered login token for given user
	 */
	public function deleteByUid(string $uid): int {
		return $this->deleteBy(['uid' => $uid]);
	}

	/**
	 * When the token was created, as its snowflake ID tells
	 */
	public function getIssuedAt(RememberLoginToken $token): int {
		return $this->snowflakeDecoder->decode((string)$token->id)->getCreatedAt()->getTimestamp();
	}

	/**
	 * Mark the token as replaced at $time, unless a concurrent request did already, so its grace period isn't extended
	 */
	public function markSuperseded(RememberLoginToken $token, int $time): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('superseded_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($token->id)))
			->andWhere($qb->expr()->isNull('superseded_at'))
			->executeStatement();
	}

	/**
	 * Removes every remembered login token that a remember-me login replaced before the given timestamp
	 */
	public function deleteSupersededBefore(int $timestamp): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('superseded_at', $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT)));

		return $qb->executeStatement();
	}

	/**
	 * Removes every remembered login token older than the given timestamp
	 */
	public function deleteOlderThan(int $timestamp): int {
		// snowflake IDs cannot predate the epoch
		if ($timestamp <= ISnowflakeGenerator::TS_OFFSET) {
			return 0;
		}

		$qb = $this->connection->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('id', $qb->createNamedParameter($this->snowflakeGenerator->minForTimeId($timestamp))));

		return $qb->executeStatement();
	}

	private function hashToken(string $token): string {
		return hash('sha512', $token . $this->config->getSystemValueString('secret'), true);
	}
}
