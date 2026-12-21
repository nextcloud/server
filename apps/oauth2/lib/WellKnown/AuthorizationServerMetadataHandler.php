<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\WellKnown;

use OCP\AppFramework\Http\JSONResponse;
use OCP\Http\WellKnown\GenericResponse;
use OCP\Http\WellKnown\IHandler;
use OCP\Http\WellKnown\IRequestContext;
use OCP\Http\WellKnown\IResponse;
use OCP\IURLGenerator;

/**
 * Serves the OAuth 2.0 Authorization Server Metadata (RFC 8414) at
 * /.well-known/oauth-authorization-server, so that clients can discover
 * the endpoints and the features of the OAuth 2.0 server.
 */
final readonly class AuthorizationServerMetadataHandler implements IHandler {
	public function __construct(
		private IURLGenerator $urlGenerator,
	) {
	}

	#[\Override]
	public function handle(string $service, IRequestContext $context, ?IResponse $previousResponse): ?IResponse {
		if ($service !== 'oauth-authorization-server') {
			return $previousResponse;
		}

		return new GenericResponse(new JSONResponse([
			'issuer' => $this->urlGenerator->getBaseUrl(),
			'authorization_endpoint' => $this->urlGenerator->linkToRouteAbsolute('oauth2.LoginRedirector.authorize'),
			'token_endpoint' => $this->urlGenerator->linkToRouteAbsolute('oauth2.OauthApi.getToken'),
			'response_types_supported' => ['code'],
			'grant_types_supported' => ['authorization_code', 'refresh_token'],
			// Every client is confidential: the token endpoint always requires the client secret
			'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
			'code_challenge_methods_supported' => ['S256'],
		]));
	}
}
