<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\User\Directory;

/**
 * Central directory of the users of all user backends.
 *
 * User backends store the identity of their users here instead of in their own
 * tables. The directory guarantees that a legacy user id, the id returned by
 * {@see \OCP\IUser::getUID()}, is assigned to a single backend, and that each
 * backend's external id maps to a single legacy user id.
 *
 * Each user also has an identifier to log in with. It defaults to the legacy
 * user id and can be changed later, while the legacy user id stays the same.
 * A legacy user id or an identifier is never used by two different users,
 * neither as legacy user id nor as identifier, case-insensitively.
 *
 * @experimental 36.0.0
 */
interface IUserDirectory {
	/**
	 * Look up a user by legacy user id, case-insensitively, regardless of the backend owning it
	 *
	 * @experimental 36.0.0
	 */
	public function getByLegacyUid(string $legacyUid): ?IDirectoryEntry;

	/**
	 * Look up a user by login identifier, case-insensitively, regardless of the backend owning it
	 *
	 * @experimental 36.0.0
	 */
	public function getByIdentifier(string $identifier): ?IDirectoryEntry;

	/**
	 * @experimental 36.0.0
	 */
	public function getByExternalId(string $backendId, string $externalId): ?IDirectoryEntry;

	/**
	 * Look up a user of a backend by its external reference, compared exactly
	 *
	 * @experimental 36.0.0
	 */
	public function getByExternalRef(string $backendId, string $externalRef): ?IDirectoryEntry;

	/**
	 * Users of a backend by their external ids
	 *
	 * @param list<string> $externalIds
	 * @return array<string, IDirectoryEntry> the users found, by external id
	 * @experimental 36.0.0
	 */
	public function getByExternalIds(string $backendId, array $externalIds): array;

	/**
	 * Look up users of a backend by their external references, compared exactly
	 *
	 * @param list<string> $externalRefs
	 * @return array<string, IDirectoryEntry> the users found, by external reference
	 * @experimental 36.0.0
	 */
	public function getByExternalRefs(string $backendId, array $externalRefs): array;

	/**
	 * Users of a backend whose email address, as set in their user preferences, is $email,
	 * compared case-insensitively
	 *
	 * @return list<IDirectoryEntry>
	 * @experimental 36.0.0
	 */
	public function getByEmail(string $backendId, string $email): array;

	/**
	 * Assign a legacy user id to a user of a backend
	 *
	 * @param ?string $identifier Login identifier, the legacy user id when null
	 * @param ?string $externalRef Locator of the user within the backend, see {@see IDirectoryEntry::getExternalRef()}
	 * @param ?string $home Home folder, the default location in the data directory when null
	 * @param ?string $passwordHash Password hash, see {@see self::setPasswordHash()}
	 * @throws AlreadyAssignedException if the legacy user id or identifier is taken, or the external id or reference is already assigned within the backend
	 * @experimental 36.0.0
	 */
	public function assign(string $backendId, string $externalId, string $legacyUid, ?string $displayName = null, ?string $identifier = null, ?string $externalRef = null, ?string $home = null, ?string $passwordHash = null): IDirectoryEntry;

	/**
	 * Move a user to another backend, keeping its id, legacy user id and identifier
	 *
	 * @param string $backendId the backend the user belongs to now
	 * @param bool $keepPasswordHash whether the target backend takes over the password hash,
	 *                               which is removed otherwise when the backend changes
	 * @throws AlreadyAssignedException if the external id or reference is already assigned within the target backend
	 * @throws \InvalidArgumentException if the user does not belong to $backendId
	 * @experimental 36.0.0
	 */
	public function reassign(string $backendId, IDirectoryEntry $entry, string $targetBackendId, string $externalId, ?string $externalRef = null, bool $keepPasswordHash = false): IDirectoryEntry;

	/**
	 * Change the identifier a user logs in with
	 *
	 * @throws AlreadyAssignedException if the identifier is taken by another user
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setIdentifier(string $backendId, IDirectoryEntry $entry, string $identifier): IDirectoryEntry;

	/**
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setDisplayName(string $backendId, IDirectoryEntry $entry, ?string $displayName): IDirectoryEntry;

	/**
	 * Password hash of a user of the backend, for backends that check passwords themselves
	 *
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function getPasswordHash(string $backendId, IDirectoryEntry $entry): ?string;

	/**
	 * Store the password hash of a user of the backend, created with
	 * {@see \OCP\Security\IHasher}, or null to remove it
	 *
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setPasswordHash(string $backendId, IDirectoryEntry $entry, ?string $hash): void;

	/**
	 * Set the absolute path of the user's home directory, or null for the default location
	 *
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setHome(string $backendId, IDirectoryEntry $entry, ?string $home): IDirectoryEntry;

	/**
	 * Remove a user from the directory, freeing its legacy user id
	 *
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function unassign(string $backendId, IDirectoryEntry $entry): void;

	/**
	 * Remove all users of a backend from the directory
	 *
	 * @return int the number of users removed
	 * @experimental 36.0.0
	 */
	public function unassignAll(string $backendId): int;

	/**
	 * Users of a backend ordered by id, for paging through all of them: pass the id of the
	 * last user of a page as $afterId to get the next page
	 *
	 * @param ?string $externalIdPrefix only the users whose external id starts with this prefix
	 * @return list<IDirectoryEntry>
	 * @experimental 36.0.0
	 */
	public function getByBackend(string $backendId, int $limit, ?string $afterId = null, ?string $externalIdPrefix = null): array;

	/**
	 * Add many users of a backend at once, skipping those whose legacy user id, identifier,
	 * external id or external reference is taken, see {@see self::assign()}
	 *
	 * Unlike assign(), a user whose identifier is its legacy user id, and whose legacy user id only
	 * differs by case from another user's is still added, with an identifier of the form
	 * "<uid>_<n>", see {@see ImportResult::getRenamed()}.
	 *
	 * Meant for migrating or synchronizing users in batches of up to a few thousand.
	 *
	 * @param list<NewDirectoryEntry> $entries
	 * @throws \InvalidArgumentException if two entries have the same external id
	 * @experimental 36.0.0
	 */
	public function import(string $backendId, array $entries): ImportResult;

	/**
	 * Search the users of a backend by legacy user id, identifier, display name and,
	 * unless $matchEmail is false, email address, ordered by display name
	 *
	 * @return list<IDirectoryEntry>
	 * @experimental 36.0.0
	 */
	public function search(string $backendId, string $pattern, ?int $limit = null, ?int $offset = null, bool $matchEmail = true): array;

	/**
	 * Search the users of a backend known to $searcher by legacy user id, identifier or display name,
	 * ordered by display name
	 *
	 * @return list<IDirectoryEntry>
	 * @experimental 36.0.0
	 */
	public function searchKnownUsers(string $backendId, string $searcher, string $pattern, ?int $limit = null, ?int $offset = null): array;

	/**
	 * Number of users owned by a backend
	 *
	 * @param ?string $externalIdPrefix only count the users whose external id starts with this prefix
	 * @experimental 36.0.0
	 */
	public function count(string $backendId, ?string $externalIdPrefix = null): int;
}
