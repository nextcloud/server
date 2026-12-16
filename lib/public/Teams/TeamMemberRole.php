<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Teams;

use OCP\AppFramework\Attribute\Consumable;

/**
 * Effective role of a member in a team, ordered from least to most privileged.
 *
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
enum TeamMemberRole: int {
	/** @since 36.0.0 */
	case Member = 1;
	/** @since 36.0.0 */
	case Moderator = 4;
	/** @since 36.0.0 */
	case Admin = 8;
	/** @since 36.0.0 */
	case Owner = 9;

	/**
	 * Whether this role has at least the privileges of the given role.
	 *
	 * @since 36.0.0
	 */
	public function isAtLeast(TeamMemberRole $role): bool {
		return $this->value >= $role->value;
	}
}
