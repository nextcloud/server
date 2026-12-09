<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OCP\Cache\CappedMemoryCache;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use Override;

final class UserDirectory implements IUserDirectory {
	/** @var CappedMemoryCache<DirectoryEntry|false> entries by uid */
	private CappedMemoryCache $byUid;

	/** @var CappedMemoryCache<DirectoryEntry|false> entries by lowercased login name */
	private CappedMemoryCache $byLoginName;

	/** @var CappedMemoryCache<DirectoryEntry|false> entries by backend and external id */
	private CappedMemoryCache $byExternalId;

	public function __construct(
		private readonly DirectoryEntryRepository $repository,
		private readonly IUserConfig $userConfig,
	) {
		$this->byUid = new CappedMemoryCache();
		$this->byLoginName = new CappedMemoryCache();
		$this->byExternalId = new CappedMemoryCache();
	}

	#[Override]
	public function getByUid(string $uid): ?DirectoryEntry {
		if ($uid === '') {
			return null;
		}

		if (!$this->byUid->hasKey($uid)) {
			$this->byUid[$uid] = $this->found($this->repository->findByUid($uid));
		}
		return $this->byUid[$uid] ?: null;
	}

	#[Override]
	public function getByLoginName(string $loginName): ?DirectoryEntry {
		if ($loginName === '') {
			return null;
		}

		$key = mb_strtolower($loginName);
		if (!$this->byLoginName->hasKey($key)) {
			$this->byLoginName[$key] = $this->found($this->repository->findByLoginName($loginName));
		}
		return $this->byLoginName[$key] ?: null;
	}

	#[Override]
	public function getByExternalId(string $backendId, string $externalId): ?DirectoryEntry {
		$key = $this->externalIdKey($backendId, $externalId);
		if (!$this->byExternalId->hasKey($key)) {
			$this->byExternalId[$key] = $this->found($this->repository->findByExternalId($backendId, $externalId));
		}
		return $this->byExternalId[$key] ?: null;
	}

	#[Override]
	public function getByExternalIds(string $backendId, array $externalIds): array {
		$entries = [];
		$missing = [];
		foreach (array_unique($externalIds) as $externalId) {
			$key = $this->externalIdKey($backendId, $externalId);
			if (!$this->byExternalId->hasKey($key)) {
				$missing[] = $externalId;
			} elseif ($this->byExternalId[$key] instanceof DirectoryEntry) {
				$entries[$externalId] = $this->byExternalId[$key];
			}
		}

		foreach ($this->repository->findByExternalIds($backendId, $missing) as $entry) {
			$entries[$entry->externalId] = $entry;
			$this->cache($entry);
		}
		return $entries;
	}

	#[Override]
	public function getByExternalRef(string $backendId, string $externalRef): ?DirectoryEntry {
		if ($externalRef === '') {
			return null;
		}

		$entry = $this->repository->findByExternalRefHash($this->hashExternalRef($backendId, $externalRef));
		if (!$entry instanceof DirectoryEntry || $entry->backend !== $backendId || $entry->externalRef !== $externalRef) {
			return null;
		}
		return $entry;
	}

	#[Override]
	public function getByExternalRefs(string $backendId, array $externalRefs): array {
		$hashes = [];
		foreach ($externalRefs as $externalRef) {
			if ($externalRef !== '') {
				$hashes[] = $this->hashExternalRef($backendId, $externalRef);
			}
		}

		$entries = [];
		foreach ($this->repository->findByExternalRefHashes(array_values(array_unique($hashes))) as $entry) {
			if ($entry->backend === $backendId && $entry->externalRef !== null) {
				$entries[$entry->externalRef] = $entry;
			}
		}
		return $entries;
	}

	#[Override]
	public function getByEmail(string $backendId, string $email): array {
		if (trim($email) === '') {
			return [];
		}
		return array_values($this->repository->findByEmail($backendId, $email));
	}

	#[Override]
	public function assign(string $backendId, string $externalId, string $uid, ?string $displayName = null, ?string $loginName = null, ?string $externalRef = null, ?string $home = null): DirectoryEntry {
		$loginName ??= $uid;
		$this->assertAvailable($uid, null);
		if (mb_strtolower($loginName) !== mb_strtolower($uid)) {
			$this->assertAvailable($loginName, null);
		}
		if ($this->getByExternalId($backendId, $externalId) instanceof DirectoryEntry) {
			throw new AlreadyAssignedException('External id ' . $externalId . ' of backend ' . $backendId . ' is already assigned');
		}
		$externalRef = $externalRef === '' ? null : $externalRef;
		if ($externalRef !== null && $this->getByExternalRef($backendId, $externalRef) instanceof DirectoryEntry) {
			throw new AlreadyAssignedException('External reference ' . $externalRef . ' of backend ' . $backendId . ' is already assigned');
		}

		$entry = new DirectoryEntry();
		$entry->uid = $uid;
		$entry->loginName = $loginName;
		$entry->backend = $backendId;
		$entry->externalId = $externalId;
		$entry->externalRef = $externalRef;
		$entry->externalRefHash = $externalRef === null ? null : $this->hashExternalRef($backendId, $externalRef);
		$entry->displayName = $displayName;
		$entry->email = DirectoryEntry::normalizeEmail($this->userConfig->getValueString($uid, 'settings', 'email'));
		$entry->home = $home === '' ? null : $home;

		try {
			$this->repository->insertEntry($entry);
		} catch (Exception $exception) {
			if ($exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException('User id ' . $uid . ' or login name ' . $loginName . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}
		$this->clearCaches();
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function reassign(string $backendId, IDirectoryEntry $entry, string $targetBackendId, string $externalId, ?string $externalRef = null, bool $keepPasswordHash = false): DirectoryEntry {
		$entry = $this->getBackendEntry($backendId, $entry);
		$externalRef = $externalRef === '' ? null : $externalRef;
		foreach ([$this->getByExternalId($targetBackendId, $externalId), $externalRef === null ? null : $this->getByExternalRef($targetBackendId, $externalRef)] as $holder) {
			if ($holder instanceof DirectoryEntry && $holder->getId() !== $entry->getId()) {
				throw new AlreadyAssignedException('External id ' . $externalId . ' or reference of backend ' . $targetBackendId . ' is already assigned');
			}
		}

		$externalRefHash = $externalRef === null ? null : $this->hashExternalRef($targetBackendId, $externalRef);
		$values = [
			'backend' => $targetBackendId,
			'external_id' => $externalId,
			'external_ref' => $externalRef,
			'external_ref_hash' => $externalRefHash,
		];
		$clearPasswordHash = $targetBackendId !== $entry->backend && !$keepPasswordHash;
		if ($clearPasswordHash) {
			$values['password'] = null;
		}
		$this->update($entry, $values, 'External id ' . $externalId . ' or reference of backend ' . $targetBackendId);
		if ($clearPasswordHash) {
			$entry->passwordHash = null;
		}

		$entry->backend = $targetBackendId;
		$entry->externalId = $externalId;
		$entry->externalRef = $externalRef;
		$entry->externalRefHash = $externalRefHash;
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setLoginName(string $backendId, IDirectoryEntry $entry, string $loginName): DirectoryEntry {
		$entry = $this->getBackendEntry($backendId, $entry);
		if ($loginName === '') {
			throw new \InvalidArgumentException('The login name must not be empty');
		}
		$this->assertAvailable($loginName, $entry);

		$this->update($entry, $this->repository->getLoginNameColumns($loginName), 'Login name ' . $loginName);
		$entry->loginName = $loginName;
		$this->cache($entry);
		return $entry;
	}

	/**
	 * Store the copy of the email address of a user of any backend, called by
	 * {@see \OC\User\User::setSystemEMailAddress()}
	 */
	public function setEmail(string $uid, ?string $email): void {
		$this->repository->updateEmail($uid, $email);
		$this->clearCaches();
	}

	#[Override]
	public function setDisplayName(string $backendId, IDirectoryEntry $entry, ?string $displayName): DirectoryEntry {
		$entry = $this->getBackendEntry($backendId, $entry);
		$this->update($entry, ['display_name' => $displayName]);
		$entry->displayName = $displayName;
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setHome(string $backendId, IDirectoryEntry $entry, ?string $home): DirectoryEntry {
		$entry = $this->getBackendEntry($backendId, $entry);
		$home = $home === '' ? null : $home;
		$this->update($entry, ['home' => $home]);
		$entry->home = $home;
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setPasswordHash(string $backendId, IDirectoryEntry $entry, ?string $hash): DirectoryEntry {
		$entry = $this->getBackendEntry($backendId, $entry);
		$hash = $hash === '' ? null : $hash;
		$this->update($entry, ['password' => $hash]);
		$entry->passwordHash = $hash;
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function unassign(string $backendId, IDirectoryEntry $entry): void {
		$entry = $this->getBackendEntry($backendId, $entry);
		$this->repository->delete($entry);
		$this->clearCaches();
	}

	#[Override]
	public function unassignAll(string $backendId): int {
		$count = $this->repository->deleteByBackend($backendId);
		$this->clearCaches();
		return $count;
	}

	#[Override]
	public function getByBackend(string $backendId, ?int $limit = null, ?int $offset = null, ?string $externalIdPrefix = null): array {
		return array_values($this->repository->findByBackend($backendId, $limit, $offset, $externalIdPrefix));
	}

	#[Override]
	public function search(string $backendId, string $pattern, ?int $limit = null, ?int $offset = null, bool $matchEmail = true): array {
		return array_values($this->repository->search($backendId, $pattern, $limit, $offset, $matchEmail));
	}

	#[Override]
	public function searchKnownUsers(string $backendId, string $searcher, string $pattern, ?int $limit = null, ?int $offset = null): array {
		return array_values($this->repository->searchKnownUsers($backendId, $searcher, $pattern, $limit, $offset));
	}

	#[Override]
	public function count(string $backendId, ?string $externalIdPrefix = null): int {
		return $this->repository->countByBackend($backendId, $externalIdPrefix);
	}

	/**
	 * Store only the changed columns, so concurrent changes to the other columns of the entry are kept
	 *
	 * @param non-empty-array<string, ?string> $values values by column name
	 * @param ?string $unique what the update may conflict on, for the exception message
	 * @throws AlreadyAssignedException
	 */
	private function update(DirectoryEntry $entry, array $values, ?string $unique = null): void {
		try {
			$this->repository->updateColumns($entry->getId(), $values);
		} catch (Exception $exception) {
			if ($unique !== null && $exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException($unique . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}
		// Other instances of the entry may be cached under other keys, like the old login name
		$this->clearCaches();
	}

	/**
	 * Uids and login names share one namespace, so a user can never log in as,
	 * or be mistaken for, another user
	 *
	 * @throws AlreadyAssignedException
	 */
	private function assertAvailable(string $value, ?DirectoryEntry $owner): void {
		foreach ($this->repository->findByUidOrLoginName($value) as $existing) {
			if (!$owner instanceof DirectoryEntry || $existing->getId() !== $owner->getId()) {
				throw new AlreadyAssignedException($value . ' is already assigned to another user');
			}
		}
	}

	/**
	 * External references are unique per backend, so the backend is part of the hash
	 */
	private function hashExternalRef(string $backendId, string $externalRef): string {
		return hash('sha256', $backendId . "\0" . $externalRef);
	}

	private function clearCaches(): void {
		$this->byUid->clear();
		$this->byLoginName->clear();
		$this->byExternalId->clear();
	}

	/**
	 * Cache a user that was looked up under all its keys, as the next lookup often uses another one
	 *
	 * @return DirectoryEntry|false false when no user was found
	 */
	private function found(?DirectoryEntry $entry): DirectoryEntry|false {
		if (!$entry instanceof DirectoryEntry) {
			return false;
		}
		$this->cache($entry);
		return $entry;
	}

	private function cache(DirectoryEntry $entry): void {
		$this->byUid[$entry->uid] = $entry;
		$this->byLoginName[mb_strtolower($entry->loginName)] = $entry;
		$this->byExternalId[$this->externalIdKey($entry->backend, $entry->externalId)] = $entry;
	}

	private function externalIdKey(string $backendId, string $externalId): string {
		return $backendId . "\0" . $externalId;
	}

	private function getBackendEntry(string $backendId, IDirectoryEntry $entry): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		if ($entry->backend !== $backendId) {
			throw new \InvalidArgumentException('User ' . $entry->uid . ' does not belong to backend ' . $backendId);
		}
		return $entry;
	}

	private function getOwnEntry(IDirectoryEntry $entry): DirectoryEntry {
		if (!$entry instanceof DirectoryEntry) {
			throw new \InvalidArgumentException('Entry was not provided by the user directory');
		}
		return $entry;
	}
}
