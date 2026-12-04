<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Tests\Controller;

use OC\Core\Controller\ClientFlowLoginController;
use OCA\OAuth2\Controller\LoginRedirectorController;
use OCA\OAuth2\Db\Client;
use OCA\OAuth2\Db\ClientMapper;
use OCA\OAuth2\Exceptions\ClientNotFoundException;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class LoginRedirectorControllerTest extends TestCase {
	private IRequest&MockObject $request;

	private IURLGenerator&MockObject $urlGenerator;

	private ClientMapper&MockObject $clientMapper;

	private ISession&MockObject $session;

	private IL10N&MockObject $l;

	private ISecureRandom&MockObject $random;

	private IAppConfig&MockObject $appConfig;

	private IConfig&MockObject $config;

	private LoginRedirectorController $loginRedirectorController;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->clientMapper = $this->createMock(ClientMapper::class);
		$this->session = $this->createMock(ISession::class);
		$this->l = $this->createMock(IL10N::class);
		$this->random = $this->createMock(ISecureRandom::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->config = $this->createMock(IConfig::class);

		$this->loginRedirectorController = new LoginRedirectorController(
			'oauth2',
			$this->request,
			$this->urlGenerator,
			$this->clientMapper,
			$this->session,
			$this->l,
			$this->random,
			$this->appConfig,
			$this->config,
		);
	}

	public function testAuthorize(): void {
		$client = new Client();
		$client->name = 'MyClientName';
		$client->clientIdentifier = 'MyClientIdentifier';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->exactly(3))
			->method('set')
			->willReturnCallback(function (string $key, string|array $value): void {
				switch ([$key, $value]) {
					case ['oauth.state', ['clientIdentifier' => 'MyClientIdentifier', 'state' => 'MyState']]:
					case ['oauth.code_challenge', '']:
					case ['oauth.code_challenge_method', '']:
						break;
					default:
						throw new \LogicException();
				}
			});
		$this->urlGenerator
			->expects($this->once())
			->method('linkToRouteAbsolute')
			->with(
				'core.ClientFlowLogin.showAuthPickerPage',
				[
					'clientIdentifier' => 'MyClientIdentifier',
					'providedRedirectUri' => '',
				]
			)
			->willReturn('https://example.com/?clientIdentifier=foo');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('https://example.com/?clientIdentifier=foo');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code'));
	}

	public function testAuthorizeSkipPicker(): void {
		$client = new Client();
		$client->name = 'MyClientName';
		$client->clientIdentifier = 'MyClientIdentifier';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects(static::exactly(4))
			->method('set')
			->willReturnCallback(function (string $key, string|array $value): void {
				switch ([$key, $value]) {
					case ['oauth.state', ['clientIdentifier' => 'MyClientIdentifier', 'state' => 'MyState']]:
					case ['oauth.code_challenge', '']:
					case ['oauth.code_challenge_method', '']:
					case [ClientFlowLoginController::STATE_NAME, 'MyStateToken']:
						/* Expected */
						break;
					default:
						throw new \LogicException();
				}
			});
		$this->appConfig
			->expects(static::once())
			->method('getValueArray')
			->with('oauth2', 'skipAuthPickerApplications', [])
			->willReturn(['MyClientName']);
		$this->random
			->expects(static::once())
			->method('generate')
			->willReturn('MyStateToken');
		$this->urlGenerator
			->expects($this->once())
			->method('linkToRouteAbsolute')
			->with(
				'core.ClientFlowLogin.grantPage',
				[
					'stateToken' => 'MyStateToken',
					'clientIdentifier' => 'MyClientIdentifier',
					'providedRedirectUri' => '',
				]
			)
			->willReturn('https://example.com/?clientIdentifier=foo');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('https://example.com/?clientIdentifier=foo');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code'));
	}

	public function testAuthorizeWrongResponseType(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');

		$expected = new RedirectResponse('http://foo.bar?error=unsupported_response_type&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'wrongcode'));
	}

	public function testAuthorizeWrongResponseTypePreservesExistingQuery(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar?hello=world';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('http://foo.bar?hello=world&error=unsupported_response_type&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'wrongcode'));
	}

	public function testAuthorizeRejectsCodeChallengeMethodWithoutChallenge(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');

		$expected = new RedirectResponse('http://foo.bar?error=invalid_request&error_description=code_challenge+required&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', '', '', 'S256'));
	}

	public function testAuthorizeRejectsPkceWithoutMethodBecausePlainIsUnsupported(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');

		$codeChallenge = str_repeat('a', 43);
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);
		$expected = new RedirectResponse('http://foo.bar?error=invalid_request&error_description=Transform+algorithm+not+supported&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', '', $codeChallenge));
	}

	public function testAuthorizeRejectsPkceWithoutMethodForLegacyOcClientUsingProvidedRedirectUri(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://localhost:*';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(true);

		$codeChallenge = str_repeat('a', 43);
		$expected = new RedirectResponse('http://localhost:30000?error=invalid_request&error_description=Transform+algorithm+not+supported&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', 'http://localhost:30000', $codeChallenge));
	}

	public function testAuthorizeRejectsUnsupportedCodeChallengeMethod(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');

		$codeChallenge = str_repeat('a', 43);
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);
		$expected = new RedirectResponse('http://foo.bar?error=invalid_request&error_description=Transform+algorithm+not+supported&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', '', $codeChallenge, 'plain'));
	}

	public function testAuthorizeRejectsInvalidCodeChallengeFormat(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('http://foo.bar?error=invalid_request&error_description=Invalid+code_challenge&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', '', 'short', 'S256'));
	}

	public function testAuthorizeRejectsCodeChallengeWithTrailingNewline(): void {
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('http://foo.bar?error=invalid_request&error_description=Invalid+code_challenge&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', '', str_repeat('a', 43) . "\n", 'S256'));
	}

	public function testAuthorizeRejectsCodeChallengeThatIsNotASha256Hash(): void {
		// 44 characters of the right alphabet can never be the S256 transform of a verifier
		$client = new Client();
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->never())
			->method('set');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('http://foo.bar?error=invalid_request&error_description=Invalid+code_challenge&state=MyState');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', '', str_repeat('a', 44), 'S256'));
	}

	public function testAuthorizeStoresChallengeAndDropsPendingFlowToken(): void {
		$codeChallenge = str_repeat('a', 43);
		$client = new Client();
		$client->name = 'MyClientName';
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://foo.bar';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$stored = [];
		$this->session
			->expects($this->exactly(3))
			->method('set')
			->willReturnCallback(function (string $key, string|array $value) use (&$stored): void {
				$stored[$key] = $value;
			});
		// A consent page of an earlier request must not complete with the values of this one
		$this->session
			->expects($this->once())
			->method('remove')
			->with(ClientFlowLoginController::STATE_NAME);
		$this->urlGenerator
			->expects($this->once())
			->method('linkToRouteAbsolute')
			->with(
				'core.ClientFlowLogin.showAuthPickerPage',
				[
					'clientIdentifier' => 'MyClientIdentifier',
					'providedRedirectUri' => '',
				]
			)
			->willReturn('https://example.com/?clientIdentifier=foo');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('https://example.com/?clientIdentifier=foo');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', '', $codeChallenge, 'S256'));
		$this->assertSame([
			'oauth.state' => ['clientIdentifier' => 'MyClientIdentifier', 'state' => 'MyState'],
			'oauth.code_challenge' => $codeChallenge,
			'oauth.code_challenge_method' => 'S256',
		], $stored);
	}

	public function testAuthorizeWithLegacyOcClient(): void {
		$client = new Client();
		$client->name = 'MyClientName';
		$client->clientIdentifier = 'MyClientIdentifier';
		$client->redirectUri = 'http://localhost:*';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->exactly(3))
			->method('set')
			->willReturnCallback(function (string $key, string|array $value): void {
				switch ([$key, $value]) {
					case ['oauth.state', ['clientIdentifier' => 'MyClientIdentifier', 'state' => 'MyState']]:
					case ['oauth.code_challenge', '']:
					case ['oauth.code_challenge_method', '']:
						break;
					default:
						throw new \LogicException();
				}
			});
		$this->urlGenerator
			->expects($this->once())
			->method('linkToRouteAbsolute')
			->with(
				'core.ClientFlowLogin.showAuthPickerPage',
				[
					'clientIdentifier' => 'MyClientIdentifier',
					'providedRedirectUri' => 'http://localhost:30000',
				]
			)
			->willReturn('https://example.com/?clientIdentifier=foo&providedRedirectUri=http://localhost:30000');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(true);

		$expected = new RedirectResponse('https://example.com/?clientIdentifier=foo&providedRedirectUri=http://localhost:30000');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', 'http://localhost:30000'));
	}

	public function testAuthorizeNotForwardingUntrustedURIs(): void {
		$client = new Client();
		$client->name = 'MyClientName';
		$client->clientIdentifier = 'MyClientIdentifier';
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->with('MyClientId')
			->willReturn($client);
		$this->session
			->expects($this->exactly(3))
			->method('set')
			->willReturnCallback(function (string $key, string|array $value): void {
				switch ([$key, $value]) {
					case ['oauth.state', ['clientIdentifier' => 'MyClientIdentifier', 'state' => 'MyState']]:
					case ['oauth.code_challenge', '']:
					case ['oauth.code_challenge_method', '']:
						break;
					default:
						throw new \LogicException();
				}
			});
		$this->urlGenerator
			->expects($this->once())
			->method('linkToRouteAbsolute')
			->with(
				'core.ClientFlowLogin.showAuthPickerPage',
				[
					'clientIdentifier' => 'MyClientIdentifier',
					'providedRedirectUri' => '',
				]
			)
			->willReturn('https://example.com/?clientIdentifier=foo');
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('oauth2.enable_oc_clients', false)
			->willReturn(false);

		$expected = new RedirectResponse('https://example.com/?clientIdentifier=foo');
		$this->assertEquals($expected, $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'code', 'http://untrusted-uri.com'));
	}

	public function testClientNotFound(): void {
		$clientNotFound = new ClientNotFoundException('could not find client test123', 0);
		$this->clientMapper
			->expects($this->once())
			->method('getByIdentifier')
			->willThrowException($clientNotFound);
		$this->session
			->expects($this->never())
			->method('set');

		$response = $this->loginRedirectorController->authorize('MyClientId', 'MyState', 'wrongcode');
		$this->assertInstanceOf(TemplateResponse::class, $response);

		/** @var TemplateResponse $response */
		$this->assertEquals('404', $response->getTemplateName());
		$this->assertEquals('guest', $response->getRenderAs());
	}
}
