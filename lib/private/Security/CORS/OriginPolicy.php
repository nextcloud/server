<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\CORS;

use OCP\IAppConfig;
use OCP\IRequest;

/**
 * Decides which foreign origins may access the instance cross-origin
 */
class OriginPolicy {
	public const CONFIG_ALLOWED_ORIGINS = 'cors_allowed_origins';

	private const ORIGIN_PATTERN = '#^https?://([a-z0-9.-]+|\[[0-9a-f:.]+\])(:\d{1,5})?$#';
	private const SUBDOMAIN_PATTERN = '#^[a-z0-9-]+(\.[a-z0-9-]+)*$#';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function isConfigured(): bool {
		return $this->appConfig->getValueArray('core', self::CONFIG_ALLOWED_ORIGINS) !== [];
	}

	/**
	 * The request's origin, or null for same-origin requests and requests without one
	 */
	public function crossOrigin(IRequest $request): ?string {
		$origin = $request->getHeader('Origin');
		if ($origin === '') {
			return null;
		}
		// Compared without the scheme, which is wrong behind proxies without overwriteprotocol.
		// Taking a request as same-origin only withholds the CORS headers, so this never grants access.
		$host = strtolower((string)preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $origin));
		$serverHosts = [strtolower($request->getServerHost()), strtolower($request->getInsecureServerHost())];
		return in_array($host, $serverHosts, true) ? null : $origin;
	}

	public function isAllowed(string $origin): bool {
		$origin = strtolower($origin);
		// Also keeps `null` and browser extension origins out of `*`
		if (!preg_match(self::ORIGIN_PATTERN, $origin)) {
			return false;
		}

		foreach ($this->appConfig->getValueArray('core', self::CONFIG_ALLOWED_ORIGINS) as $entry) {
			if (!is_string($entry)) {
				continue;
			}
			$entry = rtrim(strtolower($entry), '/');
			if ($entry === '*' || $entry === $origin || $this->matchesWildcard($entry, $origin)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * `https://*.example.com` matches any subdomain of example.com at any depth, with the same scheme and port
	 */
	private function matchesWildcard(string $entry, string $origin): bool {
		$parts = explode('://*.', $entry);
		if (count($parts) !== 2) {
			return false;
		}
		[$scheme, $domain] = $parts;
		$prefix = $scheme . '://';
		$suffix = '.' . $domain;
		if (!str_starts_with($origin, $prefix) || !str_ends_with($origin, $suffix)) {
			return false;
		}
		$subdomain = substr($origin, strlen($prefix), -strlen($suffix));
		return preg_match(self::SUBDOMAIN_PATTERN, $subdomain) === 1;
	}
}
