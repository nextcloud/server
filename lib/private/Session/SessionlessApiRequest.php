<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Session;

use OCP\IRequest;

/**
 * Decides whether a request can run on an in-memory session instead of a PHP session.
 *
 * An API client that authenticates every request with an Authorization header
 * and sends no session or remember-me cookie never reuses a session, so
 * starting one only creates an orphan in the session handler. WebDAV
 * (remote.php) and every other entry point keep the PHP session, as CalDAV and
 * CardDAV clients rely on it (see #37277).
 */
class SessionlessApiRequest {
	private const AUTH_COOKIES = ['nc_token', 'nc_username', 'nc_session_id'];

	public function matches(IRequest $request, string $sessionName): bool {
		$authorization = $request->getHeader('Authorization');
		if (!str_starts_with($authorization, 'Basic ') && !str_starts_with($authorization, 'Bearer ')) {
			return false;
		}

		foreach ([$sessionName, ...self::AUTH_COOKIES] as $cookie) {
			if ($request->getCookie($cookie) !== null) {
				return false;
			}
		}

		return $this->isApiEndpoint($request);
	}

	private function isApiEndpoint(IRequest $request): bool {
		$scriptName = $request->getScriptName();
		if (str_ends_with($scriptName, '/ocs/v1.php') || str_ends_with($scriptName, '/ocs/v2.php')) {
			return true;
		}

		if (!str_ends_with($scriptName, '/index.php')) {
			return false;
		}

		try {
			$pathInfo = $request->getRawPathInfo();
		} catch (\Exception) {
			return false;
		}

		return preg_match('#^/apps/[^/]+/api/#', $pathInfo) === 1;
	}
}
