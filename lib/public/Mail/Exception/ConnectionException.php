<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Mail\Exception;

use OCP\AppFramework\Attribute\Catchable;

/**
 * The mail server could not be reached, or the connection to it was lost
 *
 * @since 36.0.0
 */
#[Catchable(since: '36.0.0')]
class ConnectionException extends \Exception {
}
