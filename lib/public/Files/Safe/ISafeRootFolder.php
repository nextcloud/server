<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Files\Safe;

use OCP\Files\Cache\ICacheEntry;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;

interface ISafeRootFolder extends IRootFolder {
	public function getUserFolder(string $userId): ISafeUserFolder;

	/**
	 * @inheritdoc
	 * @return list<ISafeFile>|list<ISafeFolder>
	 */
	public function getByIdInPath(int $id, string $path);

	public function getFirstNodeByIdInPath(int $id, string $path): null|ISafeFile|ISafeFolder;

	public function getNodeFromCacheEntryAndMount(ICacheEntry $cacheEntry, IMountPoint $mountPoint): ISafeFile|ISafeFolder;
}
