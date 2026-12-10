<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\User\Directory;

/**
 * Status of a user account in the user directory
 *
 * @experimental 36.0.0
 */
enum AccountStatus: int {
	/**
	 * The user can log in
	 *
	 * @experimental 36.0.0
	 */
	case Enabled = 1;

	/**
	 * The user was disabled by an administrator and cannot log in
	 *
	 * @experimental 36.0.0
	 */
	case Disabled = 2;
}
