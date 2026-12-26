<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User\Db;

use Generator;
use NCU\User\IAccount;
use NCU\User\IUserBackend;
use NCU\User\IUserBackendManager;
use NCU\User\UserStatus;
use OC\User\Account;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Snowflake\ISnowflakeGenerator;

final readonly class AccountRepository {
	private const TABLE = 'user_accounts';

	public function __construct(
		private IDBConnection $connection,
		private IUserBackendManager $backendManager,
		private ISnowflakeGenerator $snowflakeGenerator,
	) {
	}

	public function getById(int $accountId): IUser|false {
		$qb = $this->connection->getQueryBuilder();
		$selectUser = $qb
			->select(
				'backend_id',
				'account_identifier',
				'account_display_name',
				'account_password',
				'legacy_uid',
				'account_status',
				'last_login',
				'last_seen',
			)
			->from(self::TABLE, 'A')
			->where($qb->expr()->eq('account_id', $qb->createNamedParameter($accountId)));
		$result = $selectUser->executeQuery()->fetchOne();
		if ($result) {
			$result['account_id'] = $accountId;
			return $this->createFromRow($result);
		}

		return false;
	}

	/**
	 * Search on primlary email
	 */
	public function getByEmail(string $email): IUser|false {
		$qb = $this->connection->getQueryBuilder();
		$selectUser = $qb
			->select(
				'account_id',
				'backend_id',
				'account_identifier',
				'account_display_name',
				'account_password',
				'legacy_uid',
				'account_status',
				'last_login',
				'last_seen',
			)
			->from(self::TABLE, 'A')
			->where($qb->expr()->eq('account_primary_email', $qb->createNamedParameter($email)));
		$result = $selectUser->executeQuery()->fetchOne();
		if ($result) {
			$result['account_primary_email'] = $email;
			return $this->createFromRow($result);
		}

		return false;
	}

	/**
	 * @return Generator<IAcccount>
	 */
	public function search(string $search = '', int $limit = 0, int $offset = 0): Generator {
		// TODO Check if it's required
		// Following query can't use any index because of "OR" and "LIKE %…"
		// It will be slow on large instances
		$qb = $this->connection->getQueryBuilder();
		$selectAccounts = $qb->select(
			'account_id',
			'backend_id',
			'account_identifier',
			'account_primary_email',
			'account_display_name',
			'account_password',
			'legacy_uid',
			'account_status',
			'account_last_seen',
		)->from(self::TABLE, 'A');
		$searchParameter = $selectAccounts->createNamedParameter($this->connection->escapeLikeParameter($search) . '%');
		$selectAccounts->where($qb->expr()->orX(
			$qb->expr()->like('account_identifier', $searchParameter),
			$qb->expr()->like('account_display_name', $searchParameter),
			$qb->expr()->like('account_primary_email', $searchParameter),
		))->addOrderBy('account_identifier', 'ASC');
		foreach ($selectAccounts->executeQuery()->iterateAssociative() as $row) {
			yield $row['account_id'] => $this->createFromRow($row);
		}
	}

	private function createFromRow(array $row): IAccount {
		return new Account(
			$row['account_id'],
			$this->backendManager->get($row['backend_id']),
			$row['account_identifier'],
			$row['account_display_name'],
			$row['account_password'],
			$row['legacy_uid'],
			UserStatus::from($row['account_status']),
			$row['last_seen'],
		);
	}

	public function create(string $login, string $hashedPassword = '', ?IUserBackend $backend = null): IAccount {
		if ($backend === null) {
			$backend = $this->backendManager->get(IUserBackendManager::DEFAULT_BACKEND_ID);
		}

		$accountId = $this->snowflakeGenerator->nextId();
		$qb = $this->connection->getQueryBuilder();
		$qb
			->insert(self::TABLE)
			->set('account_id', $qb->createNamedParameter($accountId))
			->set('backend_id', $qb->createNamedParameter($backend->getId()))
			->set('account_identifier', $qb->createNamedParameter($login))
			->set('account_display_name', $qb->createNamedParameter($login))
			->set('account_password', $qb->createNamedParameter($hashedPassword))
			->set('legacy_uid', $qb->createNamedParameter($login))
			->set('account_status', $qb->createNamedParameter(UserStatus::ENABLED->value));

		return new Account($accountId, $backend, $login, $login, $hashedPassword, $login, UserStatus::ENABLED, null);
	}

	public function save(IUser $account): bool {
	}

	public function identifierExists(string $identifier): bool {
		$qb = $this->connection->getQueryBuilder();
		$select = $qb
			->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('account_identifier', $qb->createNamedParameter($identifier)));
		$exists = $qb->select($qb->expr()->exists($select));

		return $exists->executeQuery()->fetchOne() > 0;
	}
}
