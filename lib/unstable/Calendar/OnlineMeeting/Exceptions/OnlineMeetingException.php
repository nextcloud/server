<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\OnlineMeeting\Exceptions;

use OCP\HintException;

/**
 * The hint is shown to the organizer, e.g. that they have no account at the provider.
 *
 * @experimental 36.0.0
 */
final class OnlineMeetingException extends HintException {
}
