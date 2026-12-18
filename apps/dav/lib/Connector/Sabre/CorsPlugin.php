<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Connector\Sabre;

use OC\Lockdown\LockdownManager;
use OC\Security\CORS\OriginPolicy;
use OCP\IRequest;
use OCP\IUserSession;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Answers cross-origin requests from the allowed origins.
 * Logged-in cross-origin requests need an app password with scopes, except on public share endpoints.
 */
class CorsPlugin extends ServerPlugin {
	private const EXPOSED_HEADERS = 'Content-Disposition, Content-Length, Content-Location, Content-Range, DAV, ETag, Last-Modified, Location, '
		. 'OC-Checksum, OC-ETag, OC-FileId, WWW-Authenticate, X-NC-OwnerId, X-NC-Permissions, X-OC-CTime, X-OC-MTime, X-Request-Id';

	private Server $server;
	private string $origin;

	public function __construct(
		private OriginPolicy $originPolicy,
		private IRequest $request,
		private IUserSession $userSession,
		private LockdownManager $lockdownManager,
		private bool $publicShares = false,
	) {
	}

	#[\Override]
	public function initialize(Server $server): void {
		$origin = $this->originPolicy->crossOrigin($this->request);
		if ($origin === null
			|| !($this->publicShares ? $this->originPolicy->isAllowedForPublicShares($origin) : $this->originPolicy->isAllowed($origin))) {
			return;
		}

		$this->server = $server;
		$this->origin = $origin;
		// Before the anonymous OPTIONS plugin (9) and authentication (10), so errors carry the headers too
		$server->on('beforeMethod:*', $this->addHeaders(...), 5);
		if (!$this->publicShares) {
			// After authentication (10), before the token scope plugin (15)
			$server->on('beforeMethod:*', $this->requireScopedToken(...), 12);
		}
		// Handlers like PROPFIND replace the Vary header
		$server->on('afterMethod:*', $this->addVary(...));
	}

	public function addHeaders(RequestInterface $request, ResponseInterface $response): ?bool {
		$response->setHeader('Access-Control-Allow-Origin', $this->origin);
		$this->addVary($request, $response);

		$requestMethod = $request->getHeader('Access-Control-Request-Method');
		if ($request->getMethod() !== 'OPTIONS' || $requestMethod === null) {
			$response->setHeader('Access-Control-Expose-Headers', self::EXPOSED_HEADERS);
			return null;
		}

		// Preflight: the actual request is still checked by authentication, scopes and ACLs
		$response->setHeader('Access-Control-Allow-Methods', $requestMethod);
		$requestHeaders = $request->getHeader('Access-Control-Request-Headers');
		if ($requestHeaders !== null) {
			$response->setHeader('Access-Control-Allow-Headers', $requestHeaders);
		}
		$response->setHeader('Access-Control-Max-Age', '7200');
		$response->setStatus(204);
		$this->server->sapi->sendResponse($response);
		return false;
	}

	public function addVary(RequestInterface $request, ResponseInterface $response): void {
		if (!in_array('Origin', $response->getHeaderAsArray('Vary'), true)) {
			$response->addHeader('Vary', 'Origin');
		}
	}

	public function requireScopedToken(): void {
		// Browser sessions and full-access app passwords must not be usable from other sites
		if ($this->userSession->isLoggedIn() && !$this->lockdownManager->isScoped()) {
			throw new Forbidden('Cross-origin requests need an app password with restricted access');
		}
	}
}
