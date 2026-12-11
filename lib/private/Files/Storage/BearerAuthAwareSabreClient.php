<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Storage;

use Sabre\DAV\Client;
use Sabre\HTTP\ClientHttpException;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface as SabreResponseInterface;

/**
 * Sabre HTTP Client extended with Bearer-token authentication and transparent
 * refresh-on-401: when a request fails with HTTP 401 the client invokes a
 * registered refresh callback once, applies the new token, and replays the
 * request. Callers can use the client normally without thinking about token
 * expiry.
 *
 * @package OC\Files\Storage
 */
class BearerAuthAwareSabreClient extends Client {
	/**
	 * Bearer authentication.
	 */
	public const AUTH_BEARER = 8;

	/** @var (\Closure(): ?string)|null returns a fresh bearer token, or null if it cannot be refreshed */
	private ?\Closure $refreshTokenCallback = null;

	/** Guard against re-entry if the replayed request also returns 401. */
	private bool $retrying = false;

	public function __construct(array $settings) {
		parent::__construct($settings);

		if (isset($settings['bearerToken']) && isset($settings['authType']) && ($settings['authType'] & self::AUTH_BEARER)) {
			$this->applyBearerToken((string)$settings['bearerToken']);
		}
	}

	/**
	 * Register a callback invoked when a request comes back with HTTP 401. The
	 * callback should return a fresh bearer token, or null to give up. When a
	 * non-empty token is returned the failing request is replayed once.
	 *
	 * @param (callable(): ?string)|null $callback
	 */
	public function setRefreshTokenCallback(?callable $callback): void {
		$this->refreshTokenCallback = $callback === null ? null : \Closure::fromCallable($callback);
	}

	#[\Override]
	public function send(RequestInterface $request): SabreResponseInterface {
		try {
			return parent::send($request);
		} catch (ClientHttpException $e) {
			if ($e->getHttpStatus() !== 401 || $this->retrying || $this->refreshTokenCallback === null) {
				throw $e;
			}
			$this->retrying = true;
			try {
				$newToken = ($this->refreshTokenCallback)();
				if (!is_string($newToken) || $newToken === '') {
					throw $e;
				}
				$this->applyBearerToken($newToken);
				return parent::send($request);
			} finally {
				$this->retrying = false;
			}
		}
	}

	private function applyBearerToken(string $token): void {
		/** @psalm-suppress InvalidArrayOffset */
		$curlType = $this->curlSettings[CURLOPT_HTTPAUTH] ?? 0;
		$curlType |= CURLAUTH_BEARER;
		$this->addCurlSetting(CURLOPT_HTTPAUTH, $curlType);
		$this->addCurlSetting(CURLOPT_XOAUTH2_BEARER, $token);
	}
}
