<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token;

/**
 * What created a permanent token. Tokens created before this was recorded have none.
 */
enum TokenOrigin: string {
	/** Created by the user in the security settings */
	case AppPassword = 'app_password';
	/** Obtained by a client: Login Flow or an app password request */
	case Client = 'client';
	case OAuth2 = 'oauth2';
	case Occ = 'occ';
	/** Created by an app for its own use */
	case App = 'app';
}
