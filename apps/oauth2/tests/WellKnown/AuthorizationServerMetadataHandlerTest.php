<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Tests\WellKnown;

use OCA\OAuth2\WellKnown\AuthorizationServerMetadataHandler;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Http\WellKnown\GenericResponse;
use OCP\Http\WellKnown\IRequestContext;
use OCP\Http\WellKnown\IResponse;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class AuthorizationServerMetadataHandlerTest extends TestCase {
	private IURLGenerator&MockObject $urlGenerator;

	private IRequestContext&MockObject $context;

	private AuthorizationServerMetadataHandler $handler;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->context = $this->createMock(IRequestContext::class);
		$this->handler = new AuthorizationServerMetadataHandler($this->urlGenerator);
	}

	public function testOtherServiceIsPassedThrough(): void {
		$previous = $this->createMock(IResponse::class);
		$this->urlGenerator->expects($this->never())->method($this->anything());

		$this->assertSame($previous, $this->handler->handle('openid-configuration', $this->context, $previous));
		$this->assertNull($this->handler->handle('openid-configuration', $this->context, null));
	}

	public function testMetadataIsServed(): void {
		$this->urlGenerator->method('getBaseUrl')
			->willReturn('https://cloud.example.com/nextcloud');
		$this->urlGenerator->expects($this->atLeast(2))->method('linkToRouteAbsolute')
			->willReturnMap([
				['oauth2.LoginRedirector.authorize', [], 'https://cloud.example.com/nextcloud/index.php/apps/oauth2/authorize'],
				['oauth2.OauthApi.getToken', [], 'https://cloud.example.com/nextcloud/index.php/apps/oauth2/api/v1/token'],
			]);

		$response = $this->handler->handle('oauth-authorization-server', $this->context, null);

		$this->assertInstanceOf(GenericResponse::class, $response);
		$httpResponse = $response->toHttpResponse();
		$this->assertInstanceOf(JSONResponse::class, $httpResponse);
		$this->assertSame(Http::STATUS_OK, $httpResponse->getStatus());
		$this->assertSame([
			'issuer' => 'https://cloud.example.com/nextcloud',
			'authorization_endpoint' => 'https://cloud.example.com/nextcloud/index.php/apps/oauth2/authorize',
			'token_endpoint' => 'https://cloud.example.com/nextcloud/index.php/apps/oauth2/api/v1/token',
			'response_types_supported' => ['code'],
			'grant_types_supported' => ['authorization_code', 'refresh_token'],
			'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
			'code_challenge_methods_supported' => ['S256'],
		], $httpResponse->getData());
	}
}
