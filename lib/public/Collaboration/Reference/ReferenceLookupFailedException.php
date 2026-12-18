<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Collaboration\Reference;

/**
 * A failed lookup of a security-sensitive reference identifier.
 *
 * Consumers should count this failure as a potential brute-force attempt.
 * Do not use this exception for ordinary inaccessible references or provider errors.
 *
 * @since 36.0.0
 */
class ReferenceLookupFailedException extends \RuntimeException {
}
