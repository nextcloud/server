<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use OC\Files\ObjectStore\HomeObjectStoreStorage;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OCP\IUserManager;

/**
 * Builds the primary object store storage behind a storage id, without setting up a filesystem
 */
class ObjectStoreStorageResolver {
	private const HOME_PREFIX = 'object::user:';
	private const ROOT_PREFIX = 'object::store:';

	public function __construct(
		private readonly PrimaryObjectStoreConfig $objectStoreConfig,
		private readonly IUserManager $userManager,
	) {
	}

	/**
	 * @return ObjectStoreStorage|null null when the storage id isn't a primary object store home or root storage
	 * @throws \Exception when the object store configuration is invalid
	 */
	public function getStorage(string $storageId): ?ObjectStoreStorage {
		if (str_starts_with($storageId, self::HOME_PREFIX)) {
			$user = $this->userManager->get(substr($storageId, strlen(self::HOME_PREFIX)));
			if ($user === null) {
				return null;
			}
			$config = $this->objectStoreConfig->getObjectStoreConfigForUser($user);
			if ($config === null) {
				return null;
			}
			$storage = new HomeObjectStoreStorage(array_merge($config['arguments'], [
				'objectstore' => $this->objectStoreConfig->buildObjectStore($config),
				'user' => $user,
			]));
		} elseif (str_starts_with($storageId, self::ROOT_PREFIX)) {
			$config = $this->objectStoreConfig->getObjectStoreConfigForRoot();
			if ($config === null) {
				return null;
			}
			$storage = new ObjectStoreStorage(array_merge($config['arguments'], [
				'objectstore' => $this->objectStoreConfig->buildObjectStore($config),
			]));
		} else {
			return null;
		}

		// The root storage id depends on the store, make sure it is the one we were asked for
		return $storage->getId() === $storageId ? $storage : null;
	}
}
