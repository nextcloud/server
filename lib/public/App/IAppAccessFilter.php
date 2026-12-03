<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\App;

use OCP\AppFramework\Attribute\Implementable;
use OCP\IUser;

/**
 * Restricts which enabled apps a user can access, on top of the group
 * restrictions configured by the administrator.
 *
 * Register an implementation with
 * \OCP\AppFramework\Bootstrap\IRegistrationContext::registerAppAccessFilter().
 * It is consulted by IAppManager::isEnabledForUser() and
 * IAppManager::getEnabledAppsForUser(). Always enabled apps and apps that can
 * not be restricted to groups (e.g. filesystem or authentication apps) are
 * never filtered.
 *
 * @since 33.0.10
 */
#[Implementable(since: '33.0.10')]
interface IAppAccessFilter {
	/**
	 * Whether the user may access the given app.
	 *
	 * Implementations must not call IAppManager::isEnabledForUser() or
	 * IAppManager::getEnabledAppsForUser(), as this would recurse.
	 *
	 * @param string $appId app that is enabled for the user
	 * @return bool false to hide the app from the user
	 * @since 33.0.10
	 */
	public function isAppAccessible(string $appId, IUser $user): bool;
}
