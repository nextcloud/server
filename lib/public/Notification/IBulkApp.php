<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Notification;

use OCP\AppFramework\Attribute\Implementable;

/**
 * Notification app that can store the same notification for many users at once
 *
 * @since 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface IBulkApp extends IApp {
	/**
	 * Send the same notification to many users
	 *
	 * The user of the given notification is ignored.
	 *
	 * @param INotification $notification
	 * @param list<string> $userIds Without duplicates
	 * @throws IncompleteNotificationException When the notification does not have all required fields set
	 * @since 36.0.0
	 */
	public function notifyUsers(INotification $notification, array $userIds): void;
}
