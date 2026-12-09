<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\User\Directory;

/**
 * Thrown when a user id, a login name, or a backend's external id is already assigned to a user
 *
 * @experimental 36.0.0
 */
final class AlreadyAssignedException extends \Exception {
}
