<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Teams;

use OCP\AppFramework\Attribute\Consumable;
use OCP\AppFramework\Attribute\Implementable;
use OCP\Files\Folder;

/**
 * Optional capability for resolving a team folder in a user's filesystem.
 *
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
#[Implementable(since: '36.0.0')]
interface ITeamFolderNodeProvider {
	/**
	 * Return the readable root of the folder linked to the team for this user.
	 * The caller must independently verify team membership.
	 *
	 * @since 36.0.0
	 */
	public function getTeamFolderNode(string $teamId, string $userId): ?Folder;
}
