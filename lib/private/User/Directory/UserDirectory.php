<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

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

final class UserDirectory implements IUserDirectory {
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
			$this->byUid[$legacyUid] = $this->found($this->repository->findByUid($legacyUid));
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
			$this->byIdentifier[$key] = $this->found($this->repository->findByIdentifier($identifier));
		}
		return $this->byIdentifier[$key] ?: null;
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
		return $this->repository->findByEmail($backendId, $email);
	}

	#[Override]
	public function assign(string $backendId, string $externalId, string $legacyUid, ?string $displayName = null, ?string $identifier = null, ?string $externalRef = null, ?string $home = null, ?string $passwordHash = null): DirectoryEntry {
		$result = $this->add($backendId, [new NewDirectoryEntry($externalId, $legacyUid, $displayName, $identifier, $externalRef, $home, $passwordHash)], false);
		$entry = $result->getImported()[$externalId] ?? null;
		if (!$entry instanceof DirectoryEntry) {
			throw new AlreadyAssignedException('User id ' . $legacyUid . ', identifier ' . ($identifier ?? $legacyUid) . ', external id ' . $externalId . ' or reference of backend ' . $backendId . ' is already assigned');
		}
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
	public function setIdentifier(string $backendId, IDirectoryEntry $entry, string $identifier): DirectoryEntry {
		$entry = $this->getBackendEntry($backendId, $entry);
		if ($identifier === '') {
			throw new \InvalidArgumentException('The identifier must not be empty');
		}
		$this->assertAvailable($identifier, $entry);

		$identifierLower = mb_strtolower($identifier);
		$this->update($entry, ['identifier' => $identifier, 'identifier_lower' => $identifierLower], 'Identifier ' . $identifier);
		$entry->identifier = $identifier;
		$entry->identifierLower = $identifierLower;
		$this->cache($entry);
		return $entry;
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
	public function getByBackend(string $backendId, int $limit, ?string $afterId = null, ?string $externalIdPrefix = null): array {
		return $this->repository->findByBackend($backendId, $limit, $afterId, $externalIdPrefix);
	}

	/**
	 * @param list<NewDirectoryEntry> $entries
	 */
	#[Override]
	public function import(string $backendId, array $entries): ImportResult {
		return $this->add($backendId, $entries, true);
	}

	/**
	 * Insert new users in batches, the single path for assign() and import()
	 *
	 * @param list<NewDirectoryEntry> $entries
	 * @param bool $renameCaseDuplicates whether a user id differing by case from another user's
	 *                                   user id gets a suffixed identifier instead of a conflict
	 */
	private function add(string $backendId, array $entries, bool $renameCaseDuplicates): ImportResult {
		$externalIds = array_map(static fn (NewDirectoryEntry $entry): string => $entry->externalId, $entries);
		if (count(array_unique($externalIds)) !== count($externalIds)) {
			throw new \InvalidArgumentException('External ids of imported users must be unique');
		}

		$imported = [];
		$renamed = [];
		$conflicts = [];
		foreach (array_chunk($entries, IQueryBuilder::MAX_IN_PARAMETERS) as $batch) {
			$this->addBatch($backendId, $batch, $renameCaseDuplicates, $imported, $renamed, $conflicts);
		}

		$this->clearCaches();
		return new ImportResult($imported, $conflicts, $renamed);
	}

	/**
	 * @param non-empty-list<NewDirectoryEntry> $batch
	 * @param array<string, DirectoryEntry> $imported
	 * @param array<string, DirectoryEntry> $renamed
	 * @param array<string, ?DirectoryEntry> $conflicts
	 * @param bool $retry whether the batch is checked again after users were added concurrently
	 */
	private function addBatch(string $backendId, array $batch, bool $renameCaseDuplicates, array &$imported, array &$renamed, array &$conflicts, bool $retry = false): void {
		$entries = array_map(fn (NewDirectoryEntry $new): DirectoryEntry => $this->newEntry($backendId, $new), $batch);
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
		$byUidLower = [];
		$byIdentifierLower = [];
		$byExternalId = [];
		$byRefHash = [];
		foreach ($this->repository->findByUids($uids) as $existing) {
			$byUid[$existing->uid] = $existing;
		}
		foreach ($this->repository->findByUidsOrIdentifiers(array_keys($names)) as $existing) {
			$byUidLower[$existing->uidLower] = $byIdentifierLower[$existing->identifierLower] = $existing;
		}
		foreach ($this->repository->findByExternalIds($backendId, $externalIds) as $existing) {
			$byExternalId[$existing->externalId] = $existing;
		}
		foreach ($this->repository->findByExternalRefHashes(array_keys($refHashes)) as $existing) {
			$byRefHash[(string)$existing->externalRefHash] = $existing;
		}

		$available = [];
		$batchRenamed = [];
		$batchConflicts = [];
		$inBatch = [];
		foreach ($entries as $entry) {
			// Only a user id differing by case from another user's user id is renamed
			$renamable = $renameCaseDuplicates && $entry->identifier === $entry->uid;
			$loginHolder = $byIdentifierLower[$entry->identifierLower] ?? null;
			$holder = $byExternalId[$entry->externalId] ?? $byUid[$entry->uid]
				?? ($entry->externalRefHash === null ? null : $byRefHash[$entry->externalRefHash] ?? null)
				?? ($renamable
					? ($loginHolder !== null && $loginHolder->uidLower !== $entry->uidLower ? $loginHolder : null)
					: $byUidLower[$entry->uidLower] ?? $byIdentifierLower[$entry->uidLower] ?? $byUidLower[$entry->identifierLower] ?? $loginHolder);
			if ($holder !== null) {
				$batchConflicts[$entry->externalId] = isset($inBatch[spl_object_id($holder)]) ? null : $holder;
				continue;
			}
			if (isset($byUidLower[$entry->uidLower])) {
				$entry->identifier = $this->getFreeIdentifier($entry->uid, $byUidLower + $byIdentifierLower + $names);
				$entry->identifierLower = mb_strtolower($entry->identifier);
				$batchRenamed[$entry->externalId] = $entry;
			}
			$byUid[$entry->uid] = $byUidLower[$entry->uidLower] = $byIdentifierLower[$entry->identifierLower] = $entry;
			if ($entry->externalRefHash !== null) {
				$byRefHash[$entry->externalRefHash] = $entry;
			}
			$inBatch[spl_object_id($entry)] = true;
			$available[] = $entry;
		}
		if ($available !== []) {
			try {
				$this->insertBatch($available);
			} catch (Exception $exception) {
				if ($retry || $exception->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $exception;
				}
				$this->addBatch($backendId, $batch, $renameCaseDuplicates, $imported, $renamed, $conflicts, true);
				return;
			}
		}

		foreach ($available as $entry) {
			$imported[$entry->externalId] = $entry;
		}
		$renamed += $batchRenamed;
		$conflicts += $batchConflicts;
	}

	/**
	 * @param non-empty-list<DirectoryEntry> $available
	 * @throws Exception
	 */
	private function insertBatch(array $available): void {
		$uids = array_map(static fn (DirectoryEntry $entry): string => $entry->uid, $available);
		$emails = $this->userConfig->getValuesByUsers('settings', 'email', ValueType::STRING, $uids);
		$rows = [];
		foreach ($available as $entry) {
			$entry->id = $this->snowflakeGenerator->nextId();
			$rows[] = [
				'entry' => $entry,
				'email' => $emails[$entry->uid] ?? null,
			];
		}

		$this->repository->insertAll($rows);
	}

	/**
	 * First identifier of the form "<uid>_<n>" no other user holds as user id or identifier, case-insensitively
	 *
	 * @param array<string, mixed> $taken lowercased names held by other users, or requested by users of the batch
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
		$entry->passwordHash = $new->passwordHash === '' ? null : $new->passwordHash;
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
		// Other instances of the entry may be cached under other keys, like the old identifier
		$this->clearCaches();
	}

	/**
	 * Uids and identifiers share one namespace, so a user can never log in as,
	 * or be mistaken for, another user
	 *
	 * @throws AlreadyAssignedException
	 */
	private function assertAvailable(string $value, DirectoryEntry $owner): void {
		foreach ($this->repository->findByUidOrIdentifier($value) as $existing) {
			if ($existing->getId() !== $owner->getId()) {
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
		$this->byIdentifier->clear();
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
		$this->byIdentifier[$entry->identifierLower] = $entry;
		$this->byExternalId[$this->externalIdKey($entry->backend, $entry->externalId)] = $entry;
	}

	private function externalIdKey(string $backendId, string $externalId): string {
		return $backendId . "\0" . $externalId;
	}

	private function getBackendEntry(string $backendId, IDirectoryEntry $entry): DirectoryEntry {
		if (!$entry instanceof DirectoryEntry) {
			throw new \InvalidArgumentException('Entry was not provided by the user directory');
		}
		if ($entry->backend !== $backendId) {
			throw new \InvalidArgumentException('User ' . $entry->uid . ' does not belong to backend ' . $backendId);
		}
		return $entry;
	}
}
