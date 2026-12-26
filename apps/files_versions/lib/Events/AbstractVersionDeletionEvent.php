<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Events;

use OCP\EventDispatcher\Event;

/**
 * Base class for the events about the deletion of a version of a file
 *
 * @since 36.0.0
 */
abstract class AbstractVersionDeletionEvent extends Event {
	public function __construct(
		private readonly string $userId,
		private readonly string $path,
		private readonly int $revision,
		private readonly VersionDeletionTrigger $trigger,
	) {
		parent::__construct();
	}

	/**
	 * User storing the version, the owner of the file
	 */
	public function getUserId(): string {
		return $this->userId;
	}

	/**
	 * Path of the versioned file, relative to the files folder of the user
	 */
	public function getPath(): string {
		return $this->path;
	}

	public function getRevision(): int {
		return $this->revision;
	}

	/**
	 * Why the version is deleted
	 */
	public function getTrigger(): VersionDeletionTrigger {
		return $this->trigger;
	}
}
