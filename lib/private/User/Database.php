<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User;

use InvalidArgumentException;
use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OCP\AppFramework\Db\TTransactional;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Security\Events\ValidatePasswordPolicyEvent;
use OCP\Security\IHasher;
use OCP\Server;
use OCP\User\Backend\ABackend;
use OCP\User\Backend\ICheckPasswordBackend;
use OCP\User\Backend\ICreateUserBackend;
use OCP\User\Backend\IGetDisplayNameBackend;
use OCP\User\Backend\IGetHomeBackend;
use OCP\User\Backend\IGetRealUIDBackend;
use OCP\User\Backend\IGetUserNameFromLoginNameBackend;
use OCP\User\Backend\ILimitAwareCountUsersBackend;
use OCP\User\Backend\IPasswordHashBackend;
use OCP\User\Backend\ISearchKnownUsersBackend;
use OCP\User\Backend\ISetDisplayNameBackend;
use OCP\User\Backend\ISetPasswordBackend;
use Override;

/**
 * Class for user management in a SQL Database (e.g. MySQL, SQLite)
 *
 * Users are stored in the user directory, with the user id as external id.
 * They log in with their directory identifier or their email address.
 */
class Database extends ABackend implements
	ICreateUserBackend,
	ISetPasswordBackend,
	ISetDisplayNameBackend,
	IGetDisplayNameBackend,
	ICheckPasswordBackend,
	IGetHomeBackend,
	ILimitAwareCountUsersBackend,
	ISearchKnownUsersBackend,
	IGetRealUIDBackend,
	IPasswordHashBackend,
	IGetUserNameFromLoginNameBackend {
	public const string BACKEND_ID = 'database';

	private IConfig $config;
	private IEventDispatcher $eventDispatcher;

	use TTransactional;

	public function __construct(
		?IEventDispatcher $eventDispatcher = null,
		private ?IUserDirectory $directory = null,
	) {
		$this->eventDispatcher = $eventDispatcher ?? Server::get(IEventDispatcher::class);
		$this->config = Server::get(IConfig::class);
	}

	/**
	 * Resolved lazily, as the backend is created early during bootstrapping
	 */
	private function getDirectory(): IUserDirectory {
		return $this->directory ??= Server::get(IUserDirectory::class);
	}

	/**
	 * Create a new user
	 *
	 * @param string $uid The username of the user to create
	 * @param string $password The password of the new user
	 * @return bool
	 *
	 * Creates a new user. Basic checking of username is done in OC_User
	 * itself, not in its subclasses.
	 */
	#[\Override]
	public function createUser(string $uid, string $password): bool {
		if ($this->getDirectory()->getByLegacyUid($uid) !== null || $this->getDirectory()->getByIdentifier($uid) !== null) {
			return false;
		}

		$this->eventDispatcher->dispatchTyped(new ValidatePasswordPolicyEvent($password));
		$hash = Server::get(IHasher::class)->hash($password);

		try {
			$this->atomic(function () use ($uid, $hash): void {
				$this->getDirectory()->setPasswordHash(self::BACKEND_ID, $this->getDirectory()->assign(self::BACKEND_ID, $uid, $uid), $hash);
			}, Server::get(IDBConnection::class));
		} catch (AlreadyAssignedException) {
			return false;
		}

		return true;
	}

	/**
	 * Deletes a user
	 *
	 * @param string $uid The username of the user to delete
	 * @return bool
	 */
	#[\Override]
	public function deleteUser($uid) {
		$entry = $this->getEntry((string)$uid);
		if ($entry === null) {
			return false;
		}

		$this->getDirectory()->unassign(self::BACKEND_ID, $entry);
		return true;
	}

	/**
	 * Set password
	 *
	 * @param string $uid The username
	 * @param string $password The new password
	 * @return bool
	 *
	 * Change the password of a user
	 */
	#[\Override]
	public function setPassword(string $uid, string $password): bool {
		$entry = $this->getEntry($uid);
		if ($entry === null) {
			return false;
		}

		$this->eventDispatcher->dispatchTyped(new ValidatePasswordPolicyEvent($password));

		$this->getDirectory()->setPasswordHash(self::BACKEND_ID, $entry, Server::get(IHasher::class)->hash($password));
		return true;
	}

	#[\Override]
	public function getPasswordHash(string $userId): ?string {
		$entry = $this->getEntry($userId);
		if ($entry === null) {
			return null;
		}

		return $entry->getPasswordHash();
	}

	#[\Override]
	public function setPasswordHash(string $userId, string $passwordHash): bool {
		if (!Server::get(IHasher::class)->validate($passwordHash)) {
			throw new InvalidArgumentException();
		}

		$entry = $this->getEntry($userId);
		if ($entry === null) {
			return false;
		}

		$this->getDirectory()->setPasswordHash(self::BACKEND_ID, $entry, $passwordHash);
		return true;
	}

	/**
	 * Set display name
	 *
	 * @param string $uid The username
	 * @param string $displayName The new display name
	 * @return bool
	 *
	 * @throws \InvalidArgumentException
	 *
	 * Change the display name of a user
	 */
	#[\Override]
	public function setDisplayName(string $uid, string $displayName): bool {
		if (mb_strlen($displayName) > 64) {
			throw new \InvalidArgumentException('Invalid displayname');
		}

		$entry = $this->getEntry($uid);
		if ($entry === null) {
			return false;
		}

		$this->getDirectory()->setDisplayName(self::BACKEND_ID, $entry, $displayName);
		return true;
	}

	/**
	 * get display name of the user
	 *
	 * @param string $uid user ID of the user
	 * @return string display name
	 */
	#[\Override]
	public function getDisplayName($uid): string {
		$uid = (string)$uid;
		$entry = $this->getEntry($uid) ?? $this->getEntryByEmail($uid);
		return $entry === null ? $uid : (string)$entry->getDisplayName();
	}

	/**
	 * Display name stored in the users table, or an empty string when none is set.
	 */
	public function getDisplayLabel(string $uid): string {
		return (string)$this->getEntry($uid)?->getDisplayName();
	}

	/**
	 * Get a list of all display names and user ids.
	 *
	 * @param string $search
	 * @param int|null $limit
	 * @param int|null $offset
	 * @return array an array of all displayNames (value) and the corresponding uids (key)
	 */
	#[\Override]
	public function getDisplayNames($search = '', $limit = null, $offset = null) {
		return $this->toDisplayNames($this->getDirectory()->search(
			self::BACKEND_ID,
			(string)$search,
			$this->fixLimit($limit),
			$this->fixLimit($offset),
		));
	}

	/**
	 * @param string $searcher
	 * @param string $pattern
	 * @param int|null $limit
	 * @param int|null $offset
	 * @return array
	 * @since 21.0.1
	 */
	#[\Override]
	public function searchKnownUsersByDisplayName(string $searcher, string $pattern, ?int $limit = null, ?int $offset = null): array {
		return $this->toDisplayNames($this->getDirectory()->searchKnownUsers(
			self::BACKEND_ID,
			$searcher,
			$pattern,
			$this->fixLimit($limit),
			$this->fixLimit($offset),
		));
	}

	/**
	 * @param list<IDirectoryEntry> $entries
	 * @return array<string, string>
	 */
	private function toDisplayNames(array $entries): array {
		$displayNames = [];
		foreach ($entries as $entry) {
			$displayNames[$entry->getLegacyUid()] = (string)$entry->getDisplayName();
		}
		return $displayNames;
	}

	/**
	 * Check if the password is correct
	 *
	 * @param string $loginName The login name
	 * @param string $password The password
	 * @return string|false
	 *
	 * Check if the password is correct without logging in the user
	 * returns the user id or false
	 */
	#[\Override]
	public function checkPassword(string $loginName, string $password) {
		$entry = $this->getEntryByLoginName($loginName);
		if ($entry === null) {
			return false;
		}

		$storedHash = $entry->getPasswordHash();
		if ($storedHash === null) {
			return false;
		}

		$newHash = '';
		if (!Server::get(IHasher::class)->verify($password, $storedHash, $newHash)) {
			return false;
		}
		if (!empty($newHash)) {
			$this->getDirectory()->setPasswordHash(self::BACKEND_ID, $entry, $newHash);
		}
		return $entry->getLegacyUid();
	}

	private function getEntry(string $uid): ?IDirectoryEntry {
		return $this->ownEntry($this->getDirectory()->getByLegacyUid($uid));
	}

	private function getEntryByLoginName(string $loginName): ?IDirectoryEntry {
		return $this->ownEntry($this->getDirectory()->getByIdentifier($loginName))
			?? $this->getEntryByEmail($loginName);
	}

	private function getEntryByEmail(string $email): ?IDirectoryEntry {
		return $this->getDirectory()->getByEmail(self::BACKEND_ID, $email)[0] ?? null;
	}

	private function ownEntry(?IDirectoryEntry $entry): ?IDirectoryEntry {
		return $entry?->getBackendId() === self::BACKEND_ID ? $entry : null;
	}

	/**
	 * Get a list of all users
	 *
	 * @param string $search
	 * @param null|int $limit
	 * @param null|int $offset
	 * @return string[] an array of all uids
	 */
	#[\Override]
	public function getUsers($search = '', $limit = null, $offset = null) {
		$users = $this->getDisplayNames($search, $limit, $offset);
		$userIds = array_map(function ($uid) {
			return (string)$uid;
		}, array_keys($users));
		sort($userIds, SORT_STRING | SORT_FLAG_CASE);
		return $userIds;
	}

	/**
	 * check if a user exists
	 *
	 * @param string $uid the username
	 * @return boolean
	 */
	#[\Override]
	public function userExists($uid) {
		return $this->getEntry((string)$uid) !== null;
	}

	/**
	 * get the user's home directory
	 *
	 * @param string $uid the username
	 * @return string|false
	 */
	#[\Override]
	public function getHome(string $uid) {
		$entry = $this->getEntry($uid);
		if ($entry === null) {
			return false;
		}

		return $entry->getHome() ?? $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data') . '/' . $uid;
	}

	/**
	 * @return bool
	 */
	#[\Override]
	public function hasUserListings() {
		return true;
	}

	/**
	 * counts the users in the database
	 */
	#[\Override]
	public function countUsers(int $limit = 0): int|false {
		return $this->getDirectory()->count(self::BACKEND_ID);
	}

	#[Override]
	public function getUserNameFromLoginName(string $loginName): string|false {
		return $this->getEntryByLoginName($loginName)?->getLegacyUid() ?? false;
	}

	/**
	 * Backend name to be shown in user management
	 *
	 * @return string the name of the backend to be shown
	 */
	#[\Override]
	public function getBackendName(): string {
		return 'Database';
	}

	#[\Override]
	public function getRealUID(string $uid): string {
		$entry = $this->getEntry($uid);
		if ($entry === null) {
			throw new \RuntimeException($uid . ' does not exist');
		}

		return $entry->getLegacyUid();
	}

	private function fixLimit($limit): ?int {
		if (is_int($limit) && $limit >= 0) {
			return $limit;
		}

		return null;
	}
}
