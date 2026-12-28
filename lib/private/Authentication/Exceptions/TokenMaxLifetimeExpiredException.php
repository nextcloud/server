<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Exceptions;

/**
 * The token is past the hard expiration date set by token_auth_max_lifetime.
 * Unlike a plain expired token, it can't be renewed.
 */
class TokenMaxLifetimeExpiredException extends ExpiredTokenException {
}
