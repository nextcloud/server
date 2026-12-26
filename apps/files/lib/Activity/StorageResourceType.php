<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Activity;

use OCP\Activity\IActivityResourceType;

/**
 * Filters file activities by the numeric ID of the storage the file is on.
 */
class StorageResourceType implements IActivityResourceType {
	#[\Override]
	public function getId(): string {
		return 'files_storage';
	}

	#[\Override]
	public function getObjectType(): string {
		return 'files';
	}

	#[\Override]
	public function getJoinTable(): string {
		return 'filecache';
	}

	#[\Override]
	public function getJoinColumn(): string {
		return 'fileid';
	}

	#[\Override]
	public function getFilterColumn(): string {
		return 'storage';
	}
}
