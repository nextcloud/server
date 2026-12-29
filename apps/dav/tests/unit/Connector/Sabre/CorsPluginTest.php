<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\TokenScopes;
use OC\Lockdown\LockdownManager;
use OC\Security\CORS\OriginPolicy;
use OCA\DAV\Connector\Sabre\CorsPlugin;
use OCP\Authentication\Token\IToken;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\HTTP\Response;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;
use Test\TestCase;

class CorsPluginTest extends TestCase {
	private const LISTED = 'https://app.example.com';

	private const SCOPED = [TokenScopes::KEY => ['files']];

	/**
	 * @param array|false|null $tokenScope the token's scope blob, null for a browser session, false when not logged in
	 */
	private function send(string $origin, array|false|null $tokenScope, string $method = 'PROPFIND', array $headers = [], bool $publicShares = false, bool $publicSharesEnabled = true): Response {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueArray')->willReturn([self::LISTED]);
		$appConfig->method('getValueBool')->willReturn($publicSharesEnabled);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Origin')->willReturn($origin);
		$request->method('getServerHost')->willReturn('cloud.example.com');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('isLoggedIn')->willReturn($tokenScope !== false);
		$lockdownManager = new LockdownManager(fn () => $this->createMock(ISession::class), new TokenScopes());
		if (is_array($tokenScope)) {
			$token = new PublicKeyToken();
			$token->setScope($tokenScope);
			$lockdownManager->setToken($token);
		}

		$server = new Server(new SimpleCollection('root'));
		$server->sapi = new class extends Sapi {
			public static function sendResponse(ResponseInterface $response): void {
			}
		};
		$server->addPlugin(new CorsPlugin(new OriginPolicy($appConfig), $request, $userSession, $lockdownManager, $publicShares));
		$server->httpRequest->setMethod($method);
		$server->httpRequest->setUrl('/');
		$server->httpRequest->setHeaders(['Origin' => $origin, ...$headers]);
		$server->exec();
		return $server->httpResponse;
	}

	public static function dataNotCrossOriginFromListedOrigin(): array {
		return [
			'no origin' => [''],
			'same origin' => ['https://cloud.example.com'],
			'unlisted origin' => ['https://evil.test'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataNotCrossOriginFromListedOrigin')]
	public function testRequestUnchanged(string $origin): void {
		$response = $this->send($origin, null);

		$this->assertSame(207, $response->getStatus());
		$this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
		$this->assertFalse($response->hasHeader('Access-Control-Expose-Headers'));
	}

	public function testPreflight(): void {
		$response = $this->send(self::LISTED, null, 'OPTIONS', [
			'Access-Control-Request-Method' => 'PROPFIND',
			'Access-Control-Request-Headers' => 'authorization, depth',
		]);

		// Answered before authentication, so the full-access session is not refused here
		$this->assertSame(204, $response->getStatus());
		$this->assertSame(self::LISTED, $response->getHeader('Access-Control-Allow-Origin'));
		$this->assertSame('PROPFIND', $response->getHeader('Access-Control-Allow-Methods'));
		$this->assertSame('authorization, depth', $response->getHeader('Access-Control-Allow-Headers'));
		$this->assertSame('7200', $response->getHeader('Access-Control-Max-Age'));
		$this->assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
	}

	public function testPlainOptionsIsNoPreflight(): void {
		$response = $this->send(self::LISTED, self::SCOPED, 'OPTIONS');

		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->hasHeader('DAV'));
		$this->assertFalse($response->hasHeader('Access-Control-Allow-Methods'));
	}

	public function testScopedToken(): void {
		$response = $this->send(self::LISTED, self::SCOPED);

		$this->assertSame(207, $response->getStatus());
		$this->assertSame(self::LISTED, $response->getHeader('Access-Control-Allow-Origin'));
		$this->assertContains('Origin', $response->getHeaderAsArray('Vary'));
		$this->assertStringContainsString('OC-FileId', $response->getHeader('Access-Control-Expose-Headers'));
		$this->assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
	}

	public static function dataUnscoped(): array {
		return [
			'browser session' => [null],
			'full-access token' => [[IToken::SCOPE_FILESYSTEM => true]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataUnscoped')]
	public function testUnscopedIsRefused(?array $tokenScope): void {
		$response = $this->send(self::LISTED, $tokenScope);

		$this->assertSame(403, $response->getStatus());
		// Lets the foreign page read the error
		$this->assertSame(self::LISTED, $response->getHeader('Access-Control-Allow-Origin'));
	}

	public function testNotLoggedIn(): void {
		$response = $this->send(self::LISTED, false);

		$this->assertSame(207, $response->getStatus());
		$this->assertSame(self::LISTED, $response->getHeader('Access-Control-Allow-Origin'));
	}

	public function testPublicSharesNeedNoScopedToken(): void {
		$response = $this->send(self::LISTED, null, publicShares: true);

		$this->assertSame(207, $response->getStatus());
		$this->assertSame(self::LISTED, $response->getHeader('Access-Control-Allow-Origin'));
	}

	public function testPublicSharesPreflight(): void {
		$response = $this->send(self::LISTED, false, 'OPTIONS', ['Access-Control-Request-Method' => 'PUT'], publicShares: true);

		$this->assertSame(204, $response->getStatus());
		$this->assertSame('PUT', $response->getHeader('Access-Control-Allow-Methods'));
	}

	public function testPublicSharesSwitchedOff(): void {
		$response = $this->send(self::LISTED, false, publicShares: true, publicSharesEnabled: false);

		$this->assertSame(207, $response->getStatus());
		$this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
	}
}
