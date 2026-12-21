<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Authentication\Token;

use OCP\AppFramework\Attribute\Implementable;

/**
 * @since 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface ITokenScopeProvider {
	/**
	 * Get the scope list for this provider, with short ids. It’s on the caller to prefix them by the appid.
	 * A scope `cards:read` from the app `deck` becomes `deck:cards:read`, the value `#[TokenScope]` has to name.
	 * The names should be localized for current request.
	 *
	 * @since 36.0.0
	 * @return list<array{id:string,name:string}>
	 */
	public function getScopes(): array;
}
