<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

use NCU\User\Directory\AccountStatus;
use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\ImportResult;
use NCU\User\Directory\IUserDirectory;
use NCU\User\Directory\NewDirectoryEntry;
use OCP\Cache\CappedMemoryCache;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Snowflake\ISnowflakeGenerator;
use Override;

class UserDirectory implements IUserDirectory {
	/** @var CappedMemoryCache<DirectoryEntry|false> entries by uid */
	private CappedMemoryCache $byUid;

	/** @var CappedMemoryCache<DirectoryEntry|false> entries by lowercased identifier */
	private CappedMemoryCache $byIdentifier;

	/** @var CappedMemoryCache<DirectoryEntry|false> entries by backend and external id */
	private CappedMemoryCache $byExternalId;

	public function __construct(
		private readonly DirectoryEntryRepository $repository,
		private readonly IUserConfig $userConfig,
		private readonly ISnowflakeGenerator $snowflakeGenerator,
	) {
		$this->byUid = new CappedMemoryCache();
		$this->byIdentifier = new CappedMemoryCache();
		$this->byExternalId = new CappedMemoryCache();
	}

	#[Override]
	public function getByLegacyUid(string $legacyUid): ?DirectoryEntry {
		if ($legacyUid === '') {
			return null;
		}

		if (!$this->byUid->hasKey($legacyUid)) {
			$this->byUid[$legacyUid] = $this->repository->findByUid($legacyUid) ?? false;
		}
		return $this->byUid[$legacyUid] ?: null;
	}

	#[Override]
	public function getByIdentifier(string $identifier): ?DirectoryEntry {
		if ($identifier === '') {
			return null;
		}

		$key = mb_strtolower($identifier);
		if (!$this->byIdentifier->hasKey($key)) {
			$this->byIdentifier[$key] = $this->repository->findByIdentifier($identifier) ?? false;
		}
		return $this->byIdentifier[$key] ?: null;
	}

	#[Override]
	public function getByExternalId(string $backendId, string $externalId): ?DirectoryEntry {
		$key = $this->externalIdKey($backendId, $externalId);
		if (!$this->byExternalId->hasKey($key)) {
			$this->byExternalId[$key] = $this->repository->findByExternalId($backendId, $externalId) ?? false;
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
		return $this->repository->findByEmail($backendId, $email);
	}

	#[Override]
	public function assign(string $backendId, string $externalId, string $legacyUid, ?string $displayName = null, ?string $identifier = null, ?string $externalRef = null, ?string $home = null): DirectoryEntry {
		$identifier ??= $legacyUid;
		$this->assertAvailable($legacyUid, null);
		if (mb_strtolower($identifier) !== mb_strtolower($legacyUid)) {
			$this->assertAvailable($identifier, null);
		}
		if ($this->getByExternalId($backendId, $externalId) instanceof DirectoryEntry) {
			throw new AlreadyAssignedException('External id ' . $externalId . ' of backend ' . $backendId . ' is already assigned');
		}
		$externalRef = $externalRef === '' ? null : $externalRef;
		if ($externalRef !== null && $this->getByExternalRef($backendId, $externalRef) instanceof DirectoryEntry) {
			throw new AlreadyAssignedException('External reference ' . $externalRef . ' of backend ' . $backendId . ' is already assigned');
		}

		$entry = $this->newEntry($backendId, new NewDirectoryEntry($externalId, $legacyUid, $displayName, $identifier, $externalRef, $home));

		try {
			$this->repository->insert($entry);
		} catch (Exception $exception) {
			if ($exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException('User id ' . $legacyUid . ' or identifier ' . $identifier . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}

		$email = $this->userConfig->getValueString($legacyUid, 'settings', 'email');
		if ($email !== '') {
			$this->repository->updateEmail($legacyUid, $email);
		}
		if (!$this->userConfig->getValueBool($legacyUid, 'core', 'enabled', true)) {
			$this->repository->updateStatus($legacyUid, AccountStatus::Disabled);
		}
		$this->byUid->clear();
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setExternalId(IDirectoryEntry $entry, string $externalId): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		return $this->reassign($entry, $entry->backend, $externalId, $entry->externalRef);
	}

	#[Override]
	public function reassign(IDirectoryEntry $entry, string $backendId, string $externalId, ?string $externalRef = null, bool $keepPasswordHash = false): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$externalRef = $externalRef === '' ? null : $externalRef;
		foreach ([$this->getByExternalId($backendId, $externalId), $externalRef === null ? null : $this->getByExternalRef($backendId, $externalRef)] as $holder) {
			if ($holder instanceof DirectoryEntry && $holder->getId() !== $entry->getId()) {
				throw new AlreadyAssignedException('External id ' . $externalId . ' or reference of backend ' . $backendId . ' is already assigned');
			}
		}

		$previousBackend = $entry->backend;
		$this->byExternalId->remove($this->externalIdKey($entry->backend, $entry->externalId));
		$entry->backend = $backendId;
		$entry->externalId = $externalId;
		$entry->externalRef = $externalRef;
		$entry->externalRefHash = $externalRef === null ? null : $this->hashExternalRef($backendId, $externalRef);
		$this->save($entry, 'External id ' . $externalId . ' or reference of backend ' . $backendId);

		if ($backendId !== $previousBackend && !$keepPasswordHash) {
			$this->repository->updatePasswordHash($entry->getId(), null);
		}
		return $entry;
	}

	#[Override]
	public function setIdentifier(IDirectoryEntry $entry, string $identifier): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		if ($identifier === '') {
			throw new \InvalidArgumentException('The identifier must not be empty');
		}
		$this->assertAvailable($identifier, $entry);

		$this->byIdentifier->remove($entry->identifierLower);
		$entry->identifier = $identifier;
		$entry->identifierLower = mb_strtolower($identifier);
		return $this->save($entry, 'Identifier ' . $identifier);
	}

	#[Override]
	public function setExternalRef(IDirectoryEntry $entry, ?string $externalRef): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		return $this->reassign($entry, $entry->backend, $entry->externalId, $externalRef);
	}

	#[Override]
	public function setDisplayName(IDirectoryEntry $entry, ?string $displayName): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$entry->displayName = $displayName;
		return $this->save($entry);
	}

	#[Override]
	public function setHome(IDirectoryEntry $entry, ?string $home): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$entry->home = $home === '' ? null : $home;
		return $this->save($entry);
	}

	#[Override]
	public function getPasswordHash(string $backendId, IDirectoryEntry $entry): ?string {
		return $this->repository->findPasswordHash($this->getBackendEntry($backendId, $entry)->getId());
	}

	#[Override]
	public function setPasswordHash(string $backendId, IDirectoryEntry $entry, ?string $hash): void {
		$this->repository->updatePasswordHash($this->getBackendEntry($backendId, $entry)->getId(), $hash === '' ? null : $hash);
	}

	#[Override]
	public function unassign(IDirectoryEntry $entry): void {
		$entry = $this->getOwnEntry($entry);
		$this->repository->delete($entry);
		$this->byUid->clear();
		$this->byIdentifier->remove($entry->identifierLower);
		$this->byExternalId->remove($this->externalIdKey($entry->backend, $entry->externalId));
	}

	#[Override]
	public function unassignAll(string $backendId): int {
		$count = $this->repository->deleteByBackend($backendId);
		$this->byUid->clear();
		$this->byIdentifier->clear();
		$this->byExternalId->clear();
		return $count;
	}

	#[Override]
	public function getByBackend(string $backendId, int $limit, ?string $afterId = null, ?string $externalIdPrefix = null): array {
		return $this->repository->findByBackend($backendId, $limit, $afterId, $externalIdPrefix);
	}

	/**
	 * @param \NCU\User\Directory\NewDirectoryEntry[] $entries
	 */
	#[Override]
	public function import(string $backendId, array $entries): ImportResult {
		$externalIds = array_map(static fn (NewDirectoryEntry $entry): string => $entry->externalId, $entries);
		if (count(array_unique($externalIds)) !== count($externalIds)) {
			throw new \InvalidArgumentException('External ids of imported users must be unique');
		}

		$imported = [];
		$renamed = [];
		$conflicts = [];
		foreach (array_chunk($entries, IQueryBuilder::MAX_IN_PARAMETERS) as $batch) {
			$this->importBatch($backendId, $batch, $imported, $renamed, $conflicts);
		}

		$this->byUid->clear();
		$this->byIdentifier->clear();
		$this->byExternalId->clear();
		return new ImportResult($imported, $conflicts, $renamed);
	}

	/**
	 * @param non-empty-list<NewDirectoryEntry> $batch
	 * @param array<string, DirectoryEntry> $imported
	 * @param array<string, DirectoryEntry> $renamed
	 * @param array<string, ?DirectoryEntry> $conflicts
	 */
	private function importBatch(string $backendId, array $batch, array &$imported, array &$renamed, array &$conflicts): void {
		$entries = array_map(fn (NewDirectoryEntry $new): DirectoryEntry => $this->newEntry($backendId, $new), $batch);
		$passwordHashes = [];
		foreach ($batch as $new) {
			$passwordHashes[$new->externalId] = $new->passwordHash === '' ? null : $new->passwordHash;
		}
		$uids = [];
		$names = [];
		$externalIds = [];
		$refHashes = [];
		foreach ($entries as $entry) {
			$uids[] = $entry->uid;
			$names[$entry->uidLower] = $names[$entry->identifierLower] = true;
			$externalIds[] = $entry->externalId;
			if ($entry->externalRefHash !== null) {
				$refHashes[$entry->externalRefHash] = true;
			}
		}

		// Users of this batch join these maps once accepted, so they block later ones like stored users do
		$byUid = [];
		$byName = [];
		$byExternalId = [];
		$byRefHash = [];
		foreach ($this->repository->findByUids($uids) as $existing) {
			$byUid[$existing->uid] = $existing;
		}
		foreach ($this->repository->findByUidsOrIdentifiers(array_keys($names)) as $existing) {
			$byName[$existing->uidLower] = $byName[$existing->identifierLower] = $existing;
		}
		foreach ($this->repository->findByExternalIds($backendId, $externalIds) as $existing) {
			$byExternalId[$existing->externalId] = $existing;
		}
		foreach ($this->repository->findByExternalRefHashes(array_keys($refHashes)) as $existing) {
			$byRefHash[(string)$existing->externalRefHash] = $existing;
		}

		$available = [];
		$inBatch = [];
		foreach ($entries as $entry) {
			$renamable = $entry->identifier === $entry->uid;
			$holder = $byExternalId[$entry->externalId] ?? $byUid[$entry->uid]
				?? ($entry->externalRefHash === null ? null : $byRefHash[$entry->externalRefHash] ?? null)
				?? ($renamable ? null : $byName[$entry->uidLower] ?? $byName[$entry->identifierLower] ?? null);
			if ($holder !== null) {
				$conflicts[$entry->externalId] = isset($inBatch[spl_object_id($holder)]) ? null : $holder;
				continue;
			}
			if (isset($byName[$entry->uidLower])) {
				$entry->identifier = $this->getFreeIdentifier($entry->uid, $byName);
				$entry->identifierLower = mb_strtolower($entry->identifier);
				$entry->uidLower = $entry->identifierLower;
				$renamed[$entry->externalId] = $entry;
			}
			$byUid[$entry->uid] = $byName[$entry->uidLower] = $byName[$entry->identifierLower] = $entry;
			if ($entry->externalRefHash !== null) {
				$byRefHash[$entry->externalRefHash] = $entry;
			}
			$inBatch[spl_object_id($entry)] = true;
			$available[] = $entry;
		}
		if ($available === []) {
			return;
		}

		$uids = array_map(static fn (DirectoryEntry $entry): string => $entry->uid, $available);
		$emails = $this->userConfig->getValuesByUsers('settings', 'email', ValueType::STRING, $uids);
		$enabled = $this->userConfig->getValuesByUsers('core', 'enabled', ValueType::STRING, $uids);
		$rows = [];
		foreach ($available as $entry) {
			$entry->id = $this->snowflakeGenerator->nextId();
			$rows[] = [
				'entry' => $entry,
				'email' => $emails[$entry->uid] ?? null,
				'status' => DirectoryEntryRepository::statusFromPreference($enabled[$entry->uid] ?? null),
				'password' => $passwordHashes[$entry->externalId],
			];
		}

		try {
			$this->repository->insertAll($rows);
		} catch (Exception $exception) {
			if ($exception->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $exception;
			}
			$this->importOneByOne($rows, $imported, $renamed, $conflicts);
			return;
		}

		foreach ($available as $entry) {
			$imported[$entry->externalId] = $entry;
		}
	}

	/**
	 * Insert rows one at a time, when users were added concurrently to a batch
	 *
	 * @param list<array{entry: DirectoryEntry, email: ?string, status: AccountStatus, password: ?string}> $rows
	 * @param array<string, DirectoryEntry> $imported
	 * @param array<string, DirectoryEntry> $renamed
	 * @param array<string, ?DirectoryEntry> $conflicts
	 */
	private function importOneByOne(array $rows, array &$imported, array &$renamed, array &$conflicts): void {
		foreach ($rows as $row) {
			$entry = $row['entry'];
			try {
				$this->repository->insertAll([$row]);
				$imported[$entry->externalId] = $entry;
			} catch (Exception $exception) {
				if ($exception->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $exception;
				}
				unset($renamed[$entry->externalId]);
				$conflicts[$entry->externalId] = $this->repository->findByExternalId($entry->backend, $entry->externalId)
					?? $this->repository->findByUids([$entry->uid])[0]
					?? $this->repository->findByUidOrIdentifier($entry->identifier)[0]
					?? ($entry->externalRefHash === null ? null : $this->repository->findByExternalRefHash($entry->externalRefHash));
			}
		}
	}

	/**
	 * First identifier of the form "<uid>_<n>" no other user holds as user id or identifier, case-insensitively
	 *
	 * @param array<string, DirectoryEntry> $taken users by lowercased name, not all stored yet
	 */
	private function getFreeIdentifier(string $uid, array $taken): string {
		for ($n = 1; ; $n++) {
			$suffix = '_' . $n;
			$candidate = mb_substr($uid, 0, 64 - strlen($suffix)) . $suffix;
			if (!isset($taken[mb_strtolower($candidate)]) && $this->repository->findByUidOrIdentifier($candidate) === []) {
				return $candidate;
			}
		}
	}

	private function newEntry(string $backendId, NewDirectoryEntry $new): DirectoryEntry {
		$identifier = $new->identifier ?? $new->legacyUid;
		$externalRef = $new->externalRef === '' ? null : $new->externalRef;

		$entry = new DirectoryEntry();
		$entry->uid = $new->legacyUid;
		$entry->uidLower = mb_strtolower($new->legacyUid);
		$entry->identifier = $identifier;
		$entry->identifierLower = mb_strtolower($identifier);
		$entry->backend = $backendId;
		$entry->externalId = $new->externalId;
		$entry->externalRef = $externalRef;
		$entry->externalRefHash = $externalRef === null ? null : $this->hashExternalRef($backendId, $externalRef);
		$entry->displayName = $new->displayName;
		$entry->home = $new->home === '' ? null : $new->home;
		return $entry;
	}

	#[Override]
	public function search(string $backendId, string $pattern, ?int $limit = null, ?int $offset = null, bool $matchEmail = true): array {
		return $this->repository->search($backendId, $pattern, $limit, $offset, $matchEmail);
	}

	#[Override]
	public function searchKnownUsers(string $backendId, string $searcher, string $pattern, ?int $limit = null, ?int $offset = null): array {
		return $this->repository->searchKnownUsers($backendId, $searcher, $pattern, $limit, $offset);
	}

	#[Override]
	public function count(string $backendId, ?string $externalIdPrefix = null): int {
		return $this->repository->countByBackend($backendId, $externalIdPrefix);
	}

	/**
	 * Uids and identifiers share one namespace, so a user can never log in as,
	 * or be mistaken for, another user
	 *
	 * @throws AlreadyAssignedException
	 */
	/**
	 * @param ?string $unique what the update may conflict on, for the exception message
	 * @throws AlreadyAssignedException
	 */
	private function save(DirectoryEntry $entry, ?string $unique = null): DirectoryEntry {
		try {
			$this->repository->update($entry);
		} catch (Exception $exception) {
			if ($unique !== null && $exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException($unique . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}

		$this->cache($entry);
		return $entry;
	}

	private function assertAvailable(string $value, ?DirectoryEntry $owner): void {
		foreach ($this->repository->findByUidOrIdentifier($value) as $existing) {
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

	private function cache(DirectoryEntry $entry): void {
		$this->byUid[$entry->uid] = $entry;
		$this->byIdentifier[$entry->identifierLower] = $entry;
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
