<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\User\Directory;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;

/**
 * Central directory of the users of all user backends.
 *
 * User backends store the identity of their users here instead of in their own
 * tables. The directory guarantees that a user id, the id returned by
 * {@see \OCP\IUser::getUID()}, is assigned to a single backend, and that each
 * backend's external id maps to a single user id.
 *
 * Each user also has a login name. It defaults to the
 * user id and can be changed later, while the user id stays the same.
 * A user id or a login name is never used by two different users,
 * neither as user id nor as login name, case-insensitively.
 *
 * @experimental 36.0.0
 */
interface IUserDirectory {
	/**
	 * Look up a user by user id, case-insensitively, regardless of the backend owning it
	 *
	 * @experimental 36.0.0
	 */
	public function getByUid(string $uid): ?IDirectoryEntry;

	/**
	 * Look up a user by login name, case-insensitively, regardless of the backend owning it
	 *
	 * @experimental 36.0.0
	 */
	public function getByLoginName(string $loginName): ?IDirectoryEntry;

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
	 * @return array<array-key, IDirectoryEntry> the users found, by external id; numeric ones are integer keys
	 * @experimental 36.0.0
	 */
	public function getByExternalIds(string $backendId, array $externalIds): array;

	/**
	 * Look up users of a backend by their external references, compared exactly
	 *
	 * @param list<string> $externalRefs
	 * @return array<array-key, IDirectoryEntry> the users found, by external reference; numeric ones are integer keys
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
	 * Assign a user id to a user of a backend
	 *
	 * @param ?string $loginName The user id when null
	 * @param ?string $externalRef Locator of the user within the backend, see {@see IDirectoryEntry::getExternalRef()}
	 * @param ?string $home Home folder, the default location in the data directory when null
	 * @param ?string $passwordHash Password hash, see {@see self::setPasswordHash()}
	 * @throws AlreadyAssignedException if the user id or login name is taken, or the external id or reference is already assigned within the backend
	 * @experimental 36.0.0
	 */
	public function assign(string $backendId, string $externalId, string $uid, ?string $displayName = null, ?string $loginName = null, ?string $externalRef = null, ?string $home = null, ?string $passwordHash = null): IDirectoryEntry;

	/**
	 * Move a user to another backend, keeping its id, user id and login name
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
	 * Change the login name of a user
	 *
	 * @throws AlreadyAssignedException if the login name is taken by another user
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setLoginName(string $backendId, IDirectoryEntry $entry, string $loginName): IDirectoryEntry;

	/**
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setDisplayName(string $backendId, IDirectoryEntry $entry, ?string $displayName): IDirectoryEntry;

	/**
	 * Store the password hash of a user of the backend, created with
	 * {@see \OCP\Security\IHasher}, or null to remove it
	 *
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setPasswordHash(string $backendId, IDirectoryEntry $entry, ?string $hash): IDirectoryEntry;

	/**
	 * Set the absolute path of the user's home directory, or null for the default location
	 *
	 * @throws \InvalidArgumentException if the user belongs to another backend
	 * @experimental 36.0.0
	 */
	public function setHome(string $backendId, IDirectoryEntry $entry, ?string $home): IDirectoryEntry;

	/**
	 * Remove a user from the directory, freeing its user id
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
	 * Copy the users of a table to the directory within the database, for backends moving
	 * from their own table. Running it again only adds the users missing in the directory.
	 *
	 * Users whose user id, external id or external reference is taken are skipped, also when
	 * the user id only differs by case. {@see self::getUnassigned()} lists them.
	 *
	 * @param IQueryBuilder $source query with the table and conditions but no selected column; can't be used again
	 * @param string|IQueryFunction $uid column or expression holding the user id, which is also the login name
	 * @param string|IQueryFunction|null $externalRefHash lowercase hexadecimal SHA-256 hash of $externalRef, required with it
	 * @return int number of users added
	 * @experimental 36.0.0
	 */
	public function importFrom(
		string $backendId,
		IQueryBuilder $source,
		string|IQueryFunction $uid,
		string|IQueryFunction $externalId,
		string|IQueryFunction|null $displayName = null,
		string|IQueryFunction|null $home = null,
		string|IQueryFunction|null $passwordHash = null,
		string|IQueryFunction|null $externalRef = null,
		string|IQueryFunction|null $externalRefHash = null,
	): int;

	/**
	 * User ids of a table that don't belong to a user of the backend in the directory,
	 * like those skipped by {@see self::importFrom()}
	 *
	 * @param IQueryBuilder $source query with the table and conditions but no selected column; can't be used again
	 * @param string|IQueryFunction $uid column or expression holding the user id
	 * @return iterable<string, ?IDirectoryEntry> the user having this user id or login name, case-insensitively, by user id
	 * @experimental 36.0.0
	 */
	public function getUnassigned(string $backendId, IQueryBuilder $source, string|IQueryFunction $uid): iterable;

	/**
	 * Search the users of a backend by user id, login name, display name and,
	 * unless $matchEmail is false, email address, ordered by display name
	 *
	 * @return list<IDirectoryEntry>
	 * @experimental 36.0.0
	 */
	public function search(string $backendId, string $pattern, ?int $limit = null, ?int $offset = null, bool $matchEmail = true): array;

	/**
	 * Search the users of a backend known to $searcher by user id, login name or display name,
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
