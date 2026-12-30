<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User;

use InvalidArgumentException;
use OCP\AppFramework\Db\TTransactional;
use OCP\Cache\CappedMemoryCache;
use OCP\DB\QueryBuilder\IQueryBuilder;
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
	private CappedMemoryCache $cache;
	private CappedMemoryCache $cacheByEmail;
	private IConfig $config;
	private ?IDBConnection $dbConnection;
	private IEventDispatcher $eventDispatcher;

	use TTransactional;

	public function __construct(
		?IEventDispatcher $eventDispatcher = null,
		private string $table = 'users',
	) {
		$this->cache = new CappedMemoryCache();
		$this->cacheByEmail = new CappedMemoryCache();
		$this->eventDispatcher = $eventDispatcher ?? Server::get(IEventDispatcher::class);
		$this->config = Server::get(IConfig::class);
		$this->dbConnection = null;
	}

	/**
	 * FIXME: This function should not be required!
	 */
	private function getDbConnection() {
		if ($this->dbConnection === null) {
			$this->dbConnection = Server::get(IDBConnection::class);
		}
		return $this->dbConnection;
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
		if ($this->userExists($uid)) {
			return false;
		}

		$this->eventDispatcher->dispatchTyped(new ValidatePasswordPolicyEvent($password));

		$dbConn = $this->getDbConnection();
		return $this->atomic(function () use ($uid, $password, $dbConn) {
			$qb = $dbConn->getQueryBuilder();
			$qb->insert($this->table)
				->values([
					'uid' => $qb->createNamedParameter($uid),
					'password' => $qb->createNamedParameter(Server::get(IHasher::class)->hash($password)),
					'uid_lower' => $qb->createNamedParameter(mb_strtolower($uid)),
				]);

			$result = $qb->executeStatement();

			// Clear cache
			unset($this->cache[$uid]);
			// Repopulate the cache
			$this->getUser($uid, false);

			return (bool)$result;
		}, $dbConn);
	}

	/**
	 * Deletes a user
	 *
	 * @param string $uid The username of the user to delete
	 * @return bool
	 */
	#[\Override]
	public function deleteUser($uid) {
		// Delete user-group-relation
		$dbConn = $this->getDbConnection();
		$query = $dbConn->getQueryBuilder();
		$query->delete($this->table)
			->where($query->expr()->eq('uid_lower', $query->createNamedParameter(mb_strtolower($uid))));
		$result = $query->executeStatement();

		if (isset($this->cache[$uid])) {
			// If the user logged in through email there is a second cache entry, also unset that.
			$email = $this->cache[$uid]['email'] ?? null;
			if ($email !== null) {
				unset($this->cache[$email]);
			}
			// Unset the cache entry
			unset($this->cache[$uid]);
		}

		return $result ? true : false;
	}

	private function updatePassword(string $uid, string $passwordHash): bool {
		$dbConn = $this->getDbConnection();
		$query = $dbConn->getQueryBuilder();
		$query->update($this->table)
			->set('password', $query->createNamedParameter($passwordHash))
			->where($query->expr()->eq('uid_lower', $query->createNamedParameter(mb_strtolower($uid))));
		$result = $query->executeStatement();

		return $result ? true : false;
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
		if (!$this->userExists($uid)) {
			return false;
		}

		$this->eventDispatcher->dispatchTyped(new ValidatePasswordPolicyEvent($password));

		$hasher = Server::get(IHasher::class);
		$hashedPassword = $hasher->hash($password);

		$return = $this->updatePassword($uid, $hashedPassword);

		if ($return) {
			$this->cache[$uid]['password'] = $hashedPassword;
		}

		return $return;
	}

	#[\Override]
	public function getPasswordHash(string $userId): ?string {
		if (!$this->userExists($userId)) {
			return null;
		}
		if (!empty($this->cache[$userId]['password'])) {
			return $this->cache[$userId]['password'];
		}

		$dbConn = $this->getDbConnection();
		$qb = $dbConn->getQueryBuilder();
		$qb->select('password')
			->from($this->table)
			->where($qb->expr()->eq('uid_lower', $qb->createNamedParameter(mb_strtolower($userId))));
		/** @var false|string $hash */
		$hash = $qb->executeQuery()->fetchOne();
		if ($hash === false) {
			return null;
		}

		$this->cache[$userId]['password'] = $hash;
		return $hash;
	}

	#[\Override]
	public function setPasswordHash(string $userId, string $passwordHash): bool {
		if (!Server::get(IHasher::class)->validate($passwordHash)) {
			throw new InvalidArgumentException();
		}

		$result = $this->updatePassword($userId, $passwordHash);
		if (!$result) {
			return false;
		}

		$this->cache[$userId]['password'] = $passwordHash;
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

		if (!$this->userExists($uid)) {
			return false;
		}

		$dbConn = $this->getDbConnection();
		$query = $dbConn->getQueryBuilder();
		$query->update($this->table)
			->set('displayname', $query->createNamedParameter($displayName))
			->where($query->expr()->eq('uid_lower', $query->createNamedParameter(mb_strtolower($uid))));
		$query->executeStatement();

		$this->cache[$uid]['displayname'] = $displayName;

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
		$user = $this->getUser($uid);
		return $user['displayname'] ?? $uid;
	}

	/**
	 * Display name stored in the users table, or an empty string when none is set.
	 */
	public function getDisplayLabel(string $uid): string {
		$user = $this->getUser($uid, false);
		return $user === false ? '' : $user['displayname'];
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
		return $this->fetchDisplayNames($this->getSearchQuery($search, $this->fixLimit($limit), (int)$offset));
	}

	/**
	 * Same as getDisplayNames(), but only for the members of a group.
	 * Only memberships that are stored in the database are known here.
	 *
	 * @return array<array-key, string> Display names as stored, indexed by user id
	 */
	public function getDisplayNamesInGroup(string $gid, string $search, ?int $limit = null): array {
		$query = $this->getSearchQuery($search, $this->fixLimit($limit));
		$query->innerJoin('u', 'group_user', 'g', $query->expr()->eq('g.uid', 'u.uid'))
			->andWhere($query->expr()->eq('g.gid', $query->createNamedParameter($gid)));

		return $this->fetchDisplayNames($query);
	}

	private function getSearchQuery(string $search, ?int $limit, int $offset = 0): IQueryBuilder {
		$dbConn = $this->getDbConnection();
		$query = $dbConn->getQueryBuilder();
		$pattern = '%' . $dbConn->escapeLikeParameter($search) . '%';

		$query->select('u.uid', 'u.displayname')
			->from($this->table, 'u')
			->leftJoin('u', 'preferences', 'p', $query->expr()->andX(
				$query->expr()->eq('p.userid', 'u.uid'),
				$query->expr()->eq('p.appid', $query->expr()->literal('settings')),
				$query->expr()->eq('p.configkey', $query->expr()->literal('email')))
			)
			// sqlite doesn't like re-using a single named parameter here
			->where($query->expr()->orX(
				$query->expr()->iLike('u.uid', $query->createNamedParameter($pattern)),
				$query->expr()->iLike('u.displayname', $query->createNamedParameter($pattern)),
				$query->expr()->iLike('p.configvalue', $query->createNamedParameter($pattern)),
			))
			->orderBy($query->func()->lower('u.displayname'), 'ASC')
			->addOrderBy('u.uid_lower', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset);

		return $query;
	}

	/**
	 * @return array<array-key, string>
	 */
	private function fetchDisplayNames(IQueryBuilder $query): array {
		$result = $query->executeQuery();
		$displayNames = [];
		while ($row = $result->fetchAssociative()) {
			$displayNames[(string)$row['uid']] = (string)$row['displayname'];
		}
		$result->closeCursor();

		return $displayNames;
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
		$limit = $this->fixLimit($limit);

		$dbConn = $this->getDbConnection();
		$query = $dbConn->getQueryBuilder();

		$query->select('u.uid', 'u.displayname')
			->from($this->table, 'u')
			->leftJoin('u', 'known_users', 'k', $query->expr()->andX(
				$query->expr()->eq('k.known_user', 'u.uid'),
				$query->expr()->eq('k.known_to', $query->createNamedParameter($searcher))
			))
			->where($query->expr()->eq('k.known_to', $query->createNamedParameter($searcher)))
			->andWhere($query->expr()->orX(
				$query->expr()->iLike('u.uid', $query->createNamedParameter('%' . $dbConn->escapeLikeParameter($pattern) . '%')),
				$query->expr()->iLike('u.displayname', $query->createNamedParameter('%' . $dbConn->escapeLikeParameter($pattern) . '%'))
			))
			->orderBy('u.displayname', 'ASC')
			->addOrderBy('u.uid_lower', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset);

		$result = $query->executeQuery();
		$displayNames = [];
		while ($row = $result->fetchAssociative()) {
			$displayNames[(string)$row['uid']] = (string)$row['displayname'];
		}

		return $displayNames;
	}

	/**
	 * Check if the password is correct
	 *
	 * @param string $loginName The login name
	 * @param string $password The password
	 * @return string
	 *
	 * Check if the password is correct without logging in the user
	 * returns the user id or false
	 */
	#[\Override]
	public function checkPassword(string $loginName, string $password) {
		$user = $this->getUser($loginName);

		if ($user !== false) {
			$storedHash = $user['password'];
			$newHash = '';
			if (Server::get(IHasher::class)->verify($password, $storedHash, $newHash)) {
				if (!empty($newHash)) {
					$this->updatePassword($loginName, $newHash);
				}
				return (string)$user['uid'];
			}
		}

		return false;
	}

	/**
	 * Load an user in the cache
	 *
	 * @param string $loginName the username or email
	 * @return array|false User if found, false otherwise
	 */
	private function getUser(string $loginName, bool $tryEmail = true): array|false {
		if (isset($this->cache[$loginName]) && ($this->cache[$loginName] !== false || !$tryEmail)) {
			return $this->cache[$loginName];
		}
		if ($tryEmail && $this->cacheByEmail->hasKey($loginName)) {
			return $this->cacheByEmail[$loginName];
		}
		//guests $uid could be NULL or ''
		if ($loginName === '') {
			return $this->cache[$loginName] = false;
		}

		$dbConn = $this->getDbConnection();
		$qb = $dbConn->getQueryBuilder();
		$qb->select('uid', 'displayname', 'password')
			->from($this->table)
			->where(
				$qb->expr()->eq(
					'uid_lower', $qb->createNamedParameter(mb_strtolower($loginName))
				)
			);
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();

		// "uid" is primary key, so there can only be a single result
		if ($row !== false) {
			return $this->cache[$loginName] = [
				'uid' => (string)$row['uid'],
				'displayname' => (string)$row['displayname'],
				'password' => (string)$row['password'],
			];
		}

		// Not found by UID so we try also for email, load uid for email.
		if ($tryEmail) {
			/** @var string|null $uid Psalm does not get the type correct here */
			[$uid] = [...$this->config->getUsersForUserValue('settings', 'email', mb_strtolower($loginName)), null];

			// If found, try loading it
			if ($uid !== null && $uid !== $loginName) {
				$user = $this->getUser($uid, false);
				if ($user !== false) {
					// Also add cache result for the email
					$this->cacheByEmail[$loginName] = $user;
					// Set a reference to the uid cache entry for also delete email entry on user delete
					$this->cache[$uid]['email'] = $loginName;
					return $this->cache[$uid];
				}
			}

			// Not found by email, so cache as not existing
			$this->cacheByEmail[$loginName] = false;
		}

		// Not found by uid nor email, so cache as not existing
		$this->cache[$loginName] = false;
		return false;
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
		$limit = $this->fixLimit($limit);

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
		return $this->getUser($uid, false) !== false;
	}

	/**
	 * get the user's home directory
	 *
	 * @param string $uid the username
	 * @return string|false
	 */
	#[\Override]
	public function getHome(string $uid) {
		if ($this->userExists($uid)) {
			return $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data') . '/' . $uid;
		}

		return false;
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
		$dbConn = $this->getDbConnection();
		$query = $dbConn->getQueryBuilder();
		$query->select($query->func()->count('uid'))
			->from($this->table);
		$result = $query->executeQuery()->fetchOne();
		if ($result === false) {
			return false;
		}

		return (int)$result;
	}

	#[Override]
	public function getUserNameFromLoginName(string $loginName): string|false {
		$user = $this->getUser($loginName);
		return $user === false
			? false
			: $user['uid'];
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
		if (!$this->userExists($uid)) {
			throw new \RuntimeException($uid . ' does not exist');
		}

		return $this->cache[$uid]['uid'];
	}

	private function fixLimit($limit) {
		if (is_int($limit) && $limit >= 0) {
			return $limit;
		}

		return null;
	}
}
