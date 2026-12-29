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
	public const CONFIG_PUBLIC_SHARES = 'cors_public_shares';
	public const MAX_ORIGINS = 100;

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
		if (!$this->isValidOrigin($origin)) {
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
	 * Public shares need no login, so without listed origins any origin may access them once enabled
	 */
	public function isAllowedForPublicShares(string $origin): bool {
		if (!$this->appConfig->getValueBool('core', self::CONFIG_PUBLIC_SHARES)) {
			return false;
		}
		return $this->isConfigured() ? $this->isAllowed($origin) : $this->isValidOrigin($origin);
	}

	/**
	 * Validates admin input for the allowed origins: `*`, `http(s)://host[:port]` and `http(s)://*.host[:port]`
	 *
	 * @param array $origins
	 * @return list<string> lowercased, without path and default port, deduplicated and sorted
	 * @throws \InvalidArgumentException for an invalid entry or too many entries
	 */
	public function normalize(array $origins): array {
		$normalized = [];
		foreach ($origins as $entry) {
			$normalized[] = $this->normalizeOrigin($entry);
		}
		$normalized = array_values(array_unique($normalized));
		sort($normalized);
		if (count($normalized) > self::MAX_ORIGINS) {
			throw new \InvalidArgumentException('At most ' . self::MAX_ORIGINS . ' origins can be allowed');
		}
		return $normalized;
	}

	private function normalizeOrigin(mixed $entry): string {
		$entry = is_string($entry) ? strtolower(trim($entry)) : '';
		if ($entry === '*') {
			return $entry;
		}

		$url = parse_url($entry);
		if ($url === false || !isset($url['scheme'], $url['host']) || isset($url['user']) || isset($url['pass'])) {
			throw new \InvalidArgumentException('Invalid origin: ' . $entry);
		}
		$port = $url['port'] ?? null;
		if ($port === ($url['scheme'] === 'https' ? 443 : 80)) {
			$port = null;
		}
		$origin = $url['scheme'] . '://' . $url['host'] . ($port === null ? '' : ':' . $port);

		// The wildcard is only allowed as the first label, and not directly on a top-level domain
		// shortcut: multi-label public suffixes like co.uk still pass, check a public suffix list if that matters
		$wildcard = str_starts_with($url['host'], '*.');
		$host = $wildcard ? substr($url['host'], 2) : $url['host'];
		if (str_contains($host, '*') || ($wildcard && !str_contains($host, '.'))
			|| !$this->isValidOrigin($url['scheme'] . '://' . $host)) {
			throw new \InvalidArgumentException('Invalid origin: ' . $entry);
		}
		return $origin;
	}

	/**
	 * Keeps `null` and browser extension origins out, also for `*`
	 */
	private function isValidOrigin(string $origin): bool {
		return preg_match(self::ORIGIN_PATTERN, strtolower($origin)) === 1;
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
