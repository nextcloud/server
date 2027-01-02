<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User;

use NCU\User\IAccount;
use OC\User\Db\AccountRepository;
use OCP\User\Backend\ABackend;
use OCP\User\Backend\ICheckPasswordBackend;
use OCP\User\Backend\ICreateUserBackend;
use OCP\User\Backend\IGetDisplayNameBackend;
use OCP\User\Backend\IGetUserNameFromLoginNameBackend;
use OCP\User\Backend\ILimitAwareCountUsersBackend;
use OCP\User\Backend\IPasswordHashBackend;
use OCP\User\Backend\ISetDisplayNameBackend;
use OCP\User\Backend\ISetPasswordBackend;
use Override;

final class AllAccounts extends ABackend implements
	ICreateUserBackend,
	ISetPasswordBackend,
	ISetDisplayNameBackend,
	IGetDisplayNameBackend,
	ICheckPasswordBackend,
	ILimitAwareCountUsersBackend,
	IPasswordHashBackend,
	IGetUserNameFromLoginNameBackend {
	public function __construct(
		private readonly AccountRepository $repository,
	) {
	}

	#[Override]
	public function getBackendName(): string {
		return 'Unified backend';
	}

	#[Override]
	public function deleteUser($uid) {
	}

	#[Override]
	public function getUsers($search = '', $limit = null, $offset = null) {
		$this->repository->search($search, (int)$limit, (int)$offset);
	}

	#[Override]
	public function userExists($uid) {
		return $this->repository->identifierExists($uid);
	}

	#[Override]
	public function getDisplayName($uid): string {
	}

	#[Override]
	public function getDisplayNames($search = '', $limit = null, $offset = null) {
		$displayNames = [];
		foreach ($this->repository->search($search, $limit, $offset) as $account) {
			$displayNames[$account->getLegacyUid()] = $account->getDisplayName();
		}
		return $displayNames;
	}

	#[Override]
	public function hasUserListings(): bool {
		return true;
	}

	#[Override]
	public function createUser(string $uid, string $password): bool {
		return $this->repository->create($uid, $password) instanceof IAccount;
	}

	#[Override]
	public function setPassword(string $uid, string $password): bool {
	}

	#[Override]
	public function setDisplayName(string $uid, string $displayName): bool {
	}

	#[Override]
	public function checkPassword(string $loginName, string $password) {
	}

	#[Override]
	public function countUsers(int $limit = 0): int {
	}

	#[Override]
	public function getPasswordHash(string $userId): ?string {
	}

	#[Override]
	public function setPasswordHash(string $userId, string $passwordHash): bool {
	}

	#[Override]
	public function getUserNameFromLoginName(string $loginName): string|false {
	}
}
