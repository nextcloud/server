<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\User_LDAP\Mapping;

use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OCP\HintException;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\Support\Subscription\IAssertion;
use Psr\Log\LoggerInterface;

/**
 * Maps LDAP users to Nextcloud users, stored in the user directory: the LDAP
 * UUID is the external id, the DN the external reference.
 */
class UserMapping extends AbstractMapping {
	public const string BACKEND_ID = 'ldap';

	/** Prefix of the external id of users whose UUID was invalidated because it was not unique */
	private const string INVALIDATED_UUID_PREFIX = 'invalidated_';

	private const int PAGE_SIZE = 1000;

	/**
	 * Directory cursors by listing filter and offset: the id of the user before that offset,
	 * so that paging through {@see self::getList()} continues where the last page ended
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $listCursors = [];

	protected const string PROV_API_REGEX = '/\/ocs\/v[1-9].php\/cloud\/(groups|users)/';

	public function __construct(
		IDBConnection $dbc,
		ICacheFactory $cacheFactory,
		IAppConfig $config,
		bool $isCLI,
		private readonly IAssertion $assertion,
		private readonly IRequest $request,
		private readonly IUserDirectory $directory,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($dbc, $cacheFactory, $config, $isCLI);
	}

	#[\Override]
	protected function useCacheByUserCount(): bool {
		$cache = $this->localNameToDnCache;
		if ($cache === null) {
			return false;
		}
		$use = $cache->get('use');
		if (is_bool($use)) {
			return $use;
		}

		$use = $this->directory->count(self::BACKEND_ID) <= self::LOCAL_CACHE_OBJECT_THRESHOLD;
		$cache->set('use', $use, self::LOCAL_USER_COUNT_TTL);
		return $use;
	}

	/**
	 * Supports looking up by owncloud_name and directory_uuid; DN lookups go
	 * through {@see self::getEntryByDN()}
	 */
	#[\Override]
	protected function getXbyY($fetchCol, $compareCol, $search) {
		if (!$this->isColNameValid($fetchCol)) {
			throw new \Exception('Invalid Column Name');
		}
		$entry = match ($compareCol) {
			'owncloud_name' => $this->getEntryByName($search),
			'directory_uuid' => $this->directory->getByExternalId(self::BACKEND_ID, $search),
			default => throw new \Exception('Invalid Column Name'),
		};
		if ($entry === null) {
			return false;
		}
		$dn = $entry->getExternalRef();
		return match ($fetchCol) {
			'ldap_dn' => $dn ?? false,
			'ldap_dn_hash' => $dn === null ? false : $this->getDNHash($dn),
			'owncloud_name' => $entry->getUid(),
			default => $entry->getExternalId(),
		};
	}

	#[\Override]
	public function setDNbyUUID($fdn, $uuid) {
		$entry = $this->directory->getByExternalId(self::BACKEND_ID, $uuid);
		if ($entry === null) {
			return false;
		}
		$oldDn = $entry->getExternalRef();
		try {
			$this->directory->reassign(self::BACKEND_ID, $entry, self::BACKEND_ID, $entry->getExternalId(), $fdn);
		} catch (AlreadyAssignedException) {
			return false;
		}

		if ($oldDn !== null) {
			unset($this->cache[$oldDn]);
		}
		$this->cache[$fdn] = $entry->getUid();
		$this->localNameToDnCache?->set($entry->getUid(), $fdn, self::LOCAL_CACHE_TTL);
		return true;
	}

	#[\Override]
	public function setUUIDbyDN($uuid, $fdn): bool {
		unset($this->cache[$fdn]);
		$entry = $this->getEntryByDN($fdn);
		if (!$entry instanceof IDirectoryEntry) {
			return false;
		}
		try {
			$this->directory->reassign(self::BACKEND_ID, $entry, self::BACKEND_ID, $uuid, $entry->getExternalRef());
		} catch (AlreadyAssignedException) {
			return false;
		}
		return true;
	}

	#[\Override]
	public function getNameByDN($fdn) {
		$this->cache[$fdn] ??= $this->getEntryByDN($fdn)?->getUid() ?? false;
		return $this->cache[$fdn];
	}

	#[\Override]
	public function getUUIDByDN($dn) {
		return $this->getEntryByDN($dn)?->getExternalId() ?? false;
	}

	#[\Override]
	public function getListOfIdsByDn(array $fdns): array {
		$results = [];
		foreach ($this->directory->getByExternalRefs(self::BACKEND_ID, array_values($fdns)) as $dn => $entry) {
			$results[$dn] = $entry->getUid();
			$this->cache[$dn] = $entry->getUid();
		}
		return $results;
	}

	/**
	 * Matches the names as SQL LIKE would, with $prefixMatch and $postfixMatch
	 * as wildcard patterns around the literal $search
	 */
	#[\Override]
	public function getNamesBySearch(string $search, string $prefixMatch = '', string $postfixMatch = ''): array {
		$regex = '/^' . $this->likeToRegex($prefixMatch) . preg_quote($search, '/') . $this->likeToRegex($postfixMatch) . '$/su';
		$names = [];
		foreach ($this->directory->search(self::BACKEND_ID, $search, matchEmail: false) as $entry) {
			if (preg_match($regex, $entry->getUid()) === 1) {
				$names[] = $entry->getUid();
			}
		}
		return $names;
	}

	#[\Override]
	public function getList(int $offset = 0, ?int $limit = null, bool $invalidatedOnly = false): array {
		$prefix = $invalidatedOnly ? self::INVALIDATED_UUID_PREFIX : null;
		$cursors = $this->listCursors[$prefix ?? ''] ?? [];

		// start from the closest known cursor at or before the offset and skip the rest
		$position = 0;
		$afterId = null;
		foreach ($cursors as $cursorOffset => $cursorId) {
			if ($cursorOffset <= $offset && $cursorOffset >= $position) {
				$position = $cursorOffset;
				$afterId = $cursorId;
			}
		}

		$entries = [];
		while ($limit === null || count($entries) < $limit) {
			$pageSize = $limit === null ? self::PAGE_SIZE : max($limit - count($entries), min(self::PAGE_SIZE, $offset - $position));
			$page = $this->directory->getByBackend(self::BACKEND_ID, $pageSize, $afterId, $prefix);
			foreach ($page as $entry) {
				if ($position >= $offset && ($limit === null || count($entries) < $limit)) {
					$entries[] = $entry;
				}
				$position++;
				$afterId = $entry->getId();
			}
			if (count($page) < $pageSize) {
				break;
			}
		}
		if ($afterId !== null && $position === $offset + count($entries)) {
			$this->listCursors[$prefix ?? ''][$position] = $afterId;
		}

		return array_map(static fn (IDirectoryEntry $entry): array => [
			'dn' => $entry->getExternalRef(),
			'name' => $entry->getUid(),
			'uuid' => $entry->getExternalId(),
		], $entries);
	}

	/**
	 * @throws HintException
	 */
	#[\Override]
	public function map($fdn, $name, $uuid): bool {
		try {
			$this->assertion->createUserIsLegit();
		} catch (HintException $hintException) {
			if (\preg_match(self::PROV_API_REGEX, $this->request->getRequestUri()) === 1) {
				// only throw when prov API is being used, since functionality
				// should not break for end users (e.g. when sharing).
				// On direct API usage, e.g. on users page, this is desired.
				throw $hintException;
			}
			return false;
		}

		if (mb_strlen($fdn) > 4000) {
			$this->logger->error('Cannot map, because the DN exceeds 4000 characters: {dn}', [
				'app' => 'user_ldap',
				'dn' => $fdn,
			]);
			return false;
		}

		try {
			$this->directory->assign(self::BACKEND_ID, $uuid, $name, externalRef: $fdn);
		} catch (AlreadyAssignedException) {
			return false;
		}
		$this->cache[$fdn] = $name;
		$this->localNameToDnCache?->set($name, $fdn, self::LOCAL_CACHE_TTL);
		return true;
	}

	#[\Override]
	public function unmap($name) {
		$dn = array_search($name, $this->cache, true);
		if ($dn !== false) {
			unset($this->cache[$dn]);
		}
		$this->localNameToDnCache?->remove($name);

		$entry = $this->getEntryByName($name);
		if (!$entry instanceof IDirectoryEntry) {
			return false;
		}
		$this->directory->unassign(self::BACKEND_ID, $entry);
		return true;
	}

	#[\Override]
	public function clear() {
		$this->directory->unassignAll(self::BACKEND_ID);
		$this->cache = [];
		$this->listCursors = [];
		$this->localNameToDnCache?->clear();
		return true;
	}

	#[\Override]
	public function clearCb(callable $preCallback, callable $postCallback): bool {
		$result = true;
		$afterId = null;
		do {
			$entries = $this->directory->getByBackend(self::BACKEND_ID, self::PAGE_SIZE, $afterId);
			foreach ($entries as $entry) {
				$afterId = $entry->getId();
				$id = $entry->getUid();
				$preCallback($id);
				if ($isUnmapped = $this->unmap($id)) {
					$postCallback($id);
				}
				$result = $result && $isUnmapped;
			}
		} while (count($entries) === self::PAGE_SIZE);
		return $result;
	}

	#[\Override]
	public function count(): int {
		return $this->directory->count(self::BACKEND_ID);
	}

	#[\Override]
	public function countInvalidated(): int {
		return $this->directory->count(self::BACKEND_ID, self::INVALIDATED_UUID_PREFIX);
	}

	/**
	 * The legacy table name, used to tell the user and group local caches apart
	 */
	#[\Override]
	protected function getTableName(bool $includePrefix = true) {
		$p = $includePrefix ? '*PREFIX*' : '';
		return $p . 'ldap_user_mapping';
	}

	/**
	 * The LDAP user with exactly this name; the directory also matches names case-insensitively
	 */
	private function getEntryByName(string $name): ?IDirectoryEntry {
		$entry = $this->directory->getByUid($name);
		if ($entry === null || $entry->getBackendId() !== self::BACKEND_ID || $entry->getUid() !== $name) {
			return null;
		}
		return $entry;
	}

	private function getEntryByDN(string $fdn): ?IDirectoryEntry {
		return $this->directory->getByExternalRef(self::BACKEND_ID, $fdn);
	}

	private function likeToRegex(string $pattern): string {
		return str_replace(['%', '_'], ['.*', '.'], preg_quote($pattern, '/'));
	}
}
