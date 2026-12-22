<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Dashboard;

use OCP\AppFramework\Attribute\Consumable;
use OCP\AppFramework\Attribute\Implementable;
use OCP\Dashboard\Model\WidgetItems;

/**
 * A dashboard widget that can also be shown in a team's scope.
 *
 * In team scope, buttons from {@see IButtonWidget} are not shown.
 *
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
#[Implementable(since: '36.0.0')]
interface ITeamWidget extends IAPIWidgetV2 {
	/**
	 * Whether the team has resources the user can access; must not fetch items.
	 *
	 * @since 36.0.0
	 */
	public function isEnabledForTeam(string $teamId, string $userId): bool;

	/**
	 * Team-specific destination the user can access, or null to fall back to getUrl().
	 *
	 * @since 36.0.0
	 */
	public function getTeamUrl(string $teamId, string $userId): ?string;

	/**
	 * The dashboard only calls this method for members of the team, so
	 * implementations don't need to check team membership. They only need to
	 * apply restrictions their app adds on top of it, e.g. a team resource
	 * where some items are hidden from part of the team.
	 *
	 * @since 36.0.0
	 */
	public function getTeamItems(string $teamId, string $userId, ?string $since = null, int $limit = 7): WidgetItems;
}
