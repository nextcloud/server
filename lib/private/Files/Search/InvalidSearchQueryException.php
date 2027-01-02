<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\Search;

/**
 * Thrown when a search query is invalid or uses an unsupported
 * operation, property or value.
 *
 * It extends InvalidArgumentException so existing callers catching
 * that type keep working.
 */
class InvalidSearchQueryException extends \InvalidArgumentException {
}
