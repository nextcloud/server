<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Events;

use OCP\AppFramework\Attribute\Consumable;

/**
 * Why a version of a file is deleted
 *
 * The values are the triggers passed to the legacy \OCP\Versions hooks.
 *
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
enum VersionDeletionTrigger: int {
	/** The version or the file it belongs to was deleted */
	case Deleted = 0;
	/** The version was older than the retention period */
	case Retention = 1;
	/** The version was deleted to free space for newer versions */
	case Quota = 2;
}
