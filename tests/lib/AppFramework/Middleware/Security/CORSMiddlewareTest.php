<?php

/**
 * SPDX-FileCopyrightText: 2016-2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2014-2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\AppFramework\Middleware\Security;

use OC\AppFramework\Http\Request;
use OC\AppFramework\Middleware\Security\CORSMiddleware;
use OC\AppFramework\Middleware\Security\Exceptions\SecurityException;
use OC\AppFramework\Utility\ControllerMethodReflector;
use OC\Authentication\Exceptions\PasswordLoginForbiddenException;
use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\TokenScopes;
use OC\Lockdown\LockdownManager;
use OC\Security\CORS\OriginPolicy;
use OC\User\Session;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\ISession;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\AppFramework\Middleware\Security\Mock\CORSMiddlewareController;

class CORSMiddlewareTest extends \Test\TestCase {
	private ControllerMethodReflector $reflector;
	private Session&MockObject $session;
	private IThrottler&MockObject $throttler;
	private CORSMiddlewareController $controller;
	private LoggerInterface $logger;

	private const LISTED = 'https://app.example.com';

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->reflector = new ControllerMethodReflector(Server::get(LoggerInterface::class));
		$this->session = $this->createMock(Session::class);
		$this->throttler = $this->createMock(IThrottler::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->controller = new CORSMiddlewareController(
			'test',
			$this->createMock(IRequest::class)
		);
	}

	/**
	 * @param list<string> $origins the allowed origins
	 * @param array|null $tokenScope the token's scope blob, null for a browser session or no login
	 */
	private function middleware(Request $request, array $origins = [], ?array $tokenScope = null): CORSMiddleware {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueArray')->willReturn($origins);
		$lockdownManager = new LockdownManager(fn () => $this->createMock(ISession::class), new TokenScopes());
		if ($tokenScope !== null) {
			$token = new PublicKeyToken();
			$token->setScope($tokenScope);
			$lockdownManager->setToken($token);
		}
		return new CORSMiddleware($request, $this->reflector, $this->session, $this->throttler, new OriginPolicy($appConfig), $lockdownManager);
	}

	private function crossOriginRequest(string $origin): Request {
		return new Request(
			['server' => [
				'HTTP_ORIGIN' => $origin,
				'HTTP_HOST' => 'cloud.example.com',
				'HTTPS' => 'on',
				'PHP_AUTH_USER' => 'user',
				'PHP_AUTH_PW' => 'app-password',
			]],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
	}

	public static function dataSetCORSAPIHeader(): array {
		return [
			['testSetCORSAPIHeader'],
			['testSetCORSAPIHeaderAttribute'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataSetCORSAPIHeader')]
	public function testSetCORSAPIHeader(string $method): void {
		$request = new Request(
			[
				'server' => [
					'HTTP_ORIGIN' => 'test'
				]
			],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);

		$response = $middleware->afterController($this->controller, $method, new Response());
		$headers = $response->getHeaders();
		$this->assertEquals('test', $headers['Access-Control-Allow-Origin']);
	}

	public function testNoAnnotationNoCORSHEADER(): void {
		$request = new Request(
			[
				'server' => [
					'HTTP_ORIGIN' => 'test'
				]
			],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, __FUNCTION__);
		$middleware = $this->middleware($request);

		$response = $middleware->afterController($this->controller, __FUNCTION__, new Response());
		$headers = $response->getHeaders();
		$this->assertFalse(array_key_exists('Access-Control-Allow-Origin', $headers));
	}

	public static function dataNoOriginHeaderNoCORSHEADER(): array {
		return [
			['testNoOriginHeaderNoCORSHEADER'],
			['testNoOriginHeaderNoCORSHEADERAttribute'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataNoOriginHeaderNoCORSHEADER')]
	public function testNoOriginHeaderNoCORSHEADER(string $method): void {
		$request = new Request(
			[],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);

		$response = $middleware->afterController($this->controller, $method, new Response());
		$headers = $response->getHeaders();
		$this->assertFalse(array_key_exists('Access-Control-Allow-Origin', $headers));
	}

	public static function dataCorsIgnoredIfWithCredentialsHeaderPresent(): array {
		return [
			['testCorsIgnoredIfWithCredentialsHeaderPresent'],
			['testCorsAttributeIgnoredIfWithCredentialsHeaderPresent'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataCorsIgnoredIfWithCredentialsHeaderPresent')]
	public function testCorsIgnoredIfWithCredentialsHeaderPresent(string $method): void {
		$this->expectException(SecurityException::class);

		$request = new Request(
			[
				'server' => [
					'HTTP_ORIGIN' => 'test'
				]
			],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);

		$response = new Response();
		$response->addHeader('AcCess-control-Allow-Credentials ', 'TRUE');
		$middleware->afterController($this->controller, $method, $response);
	}

	public static function dataNoCORSOnAnonymousPublicPage(): array {
		return [
			['testNoCORSOnAnonymousPublicPage'],
			['testNoCORSOnAnonymousPublicPageAttribute'],
			['testNoCORSAttributeOnAnonymousPublicPage'],
			['testNoCORSAttributeOnAnonymousPublicPageAttribute'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataNoCORSOnAnonymousPublicPage')]
	public function testNoCORSOnAnonymousPublicPage(string $method): void {
		$request = new Request(
			[],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);
		$this->session->expects($this->once())
			->method('isLoggedIn')
			->willReturn(false);
		$this->session->expects($this->never())
			->method('logout');
		$this->session->expects($this->never())
			->method('logClientIn')
			->with($this->equalTo('user'), $this->equalTo('pass'))
			->willReturn(true);
		$this->reflector->reflect($this->controller, $method);

		$middleware->beforeController($this->controller, $method);
	}

	public static function dataCORSShouldNeverAllowCookieAuth(): array {
		return [
			['testCORSShouldNeverAllowCookieAuth'],
			['testCORSShouldNeverAllowCookieAuthAttribute'],
			['testCORSAttributeShouldNeverAllowCookieAuth'],
			['testCORSAttributeShouldNeverAllowCookieAuthAttribute'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataCORSShouldNeverAllowCookieAuth')]
	public function testCORSShouldNeverAllowCookieAuth(string $method): void {
		$request = new Request(
			[],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);
		$this->session->expects($this->once())
			->method('isLoggedIn')
			->willReturn(true);
		$this->session->expects($this->once())
			->method('logout');
		$this->session->expects($this->never())
			->method('logClientIn')
			->with($this->equalTo('user'), $this->equalTo('pass'))
			->willReturn(true);

		$this->expectException(SecurityException::class);
		$middleware->beforeController($this->controller, $method);
	}

	public static function dataCORSShouldRelogin(): array {
		return [
			['testCORSShouldRelogin'],
			['testCORSAttributeShouldRelogin'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataCORSShouldRelogin')]
	public function testCORSShouldRelogin(string $method): void {
		$request = new Request(
			['server' => [
				'PHP_AUTH_USER' => 'user',
				'PHP_AUTH_PW' => 'pass'
			]],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->session->expects($this->once())
			->method('logout');
		$this->session->expects($this->once())
			->method('logClientIn')
			->with($this->equalTo('user'), $this->equalTo('pass'))
			->willReturn(true);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);

		$middleware->beforeController($this->controller, $method);
	}

	public static function dataCORSShouldFailIfPasswordLoginIsForbidden(): array {
		return [
			['testCORSShouldFailIfPasswordLoginIsForbidden'],
			['testCORSAttributeShouldFailIfPasswordLoginIsForbidden'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataCORSShouldFailIfPasswordLoginIsForbidden')]
	public function testCORSShouldFailIfPasswordLoginIsForbidden(string $method): void {
		$this->expectException(SecurityException::class);

		$request = new Request(
			['server' => [
				'PHP_AUTH_USER' => 'user',
				'PHP_AUTH_PW' => 'pass'
			]],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->session->expects($this->once())
			->method('logout');
		$this->session->expects($this->once())
			->method('logClientIn')
			->with($this->equalTo('user'), $this->equalTo('pass'))
			->willThrowException(new PasswordLoginForbiddenException);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);

		$middleware->beforeController($this->controller, $method);
	}

	public static function dataCORSShouldNotAllowCookieAuth(): array {
		return [
			['testCORSShouldNotAllowCookieAuth'],
			['testCORSAttributeShouldNotAllowCookieAuth'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataCORSShouldNotAllowCookieAuth')]
	public function testCORSShouldNotAllowCookieAuth(string $method): void {
		$this->expectException(SecurityException::class);

		$request = new Request(
			['server' => [
				'PHP_AUTH_USER' => 'user',
				'PHP_AUTH_PW' => 'pass'
			]],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->session->expects($this->once())
			->method('logout');
		$this->session->expects($this->once())
			->method('logClientIn')
			->with($this->equalTo('user'), $this->equalTo('pass'))
			->willReturn(false);
		$this->reflector->reflect($this->controller, $method);
		$middleware = $this->middleware($request);

		$middleware->beforeController($this->controller, $method);
	}

	public function testAfterExceptionWithSecurityExceptionNoStatus(): void {
		$request = new Request(
			['server' => [
				'PHP_AUTH_USER' => 'user',
				'PHP_AUTH_PW' => 'pass'
			]],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, __FUNCTION__);
		$middleware = $this->middleware($request);
		$response = $middleware->afterException($this->controller, __FUNCTION__, new SecurityException('A security exception'));

		$expected = new JSONResponse(['message' => 'A security exception'], 500);
		$this->assertEquals($expected, $response);
	}

	public function testAfterExceptionWithSecurityExceptionWithStatus(): void {
		$request = new Request(
			['server' => [
				'PHP_AUTH_USER' => 'user',
				'PHP_AUTH_PW' => 'pass'
			]],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, __FUNCTION__);
		$middleware = $this->middleware($request);
		$response = $middleware->afterException($this->controller, __FUNCTION__, new SecurityException('A security exception', 501));

		$expected = new JSONResponse(['message' => 'A security exception'], 501);
		$this->assertEquals($expected, $response);
	}

	public function testAfterExceptionWithRegularException(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('A regular exception');

		$request = new Request(
			['server' => [
				'PHP_AUTH_USER' => 'user',
				'PHP_AUTH_PW' => 'pass'
			]],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		);
		$this->reflector->reflect($this->controller, __FUNCTION__);
		$middleware = $this->middleware($request);
		$middleware->afterException($this->controller, __FUNCTION__, new \Exception('A regular exception'));
	}

	public static function dataListedOrigin(): array {
		return [
			'scoped token' => [[TokenScopes::KEY => ['files']], null],
			'full-access token' => [[], 403],
			'browser session' => [null, 403],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataListedOrigin')]
	public function testListedOriginNeedsScopedToken(?array $tokenScope, ?int $refusedWith): void {
		$this->session->method('isLoggedIn')->willReturn(true);
		$this->session->method('logClientIn')->willReturn(true);
		$this->reflector->reflect($this->controller, 'testSetCORSAPIHeaderAttribute');
		$middleware = $this->middleware($this->crossOriginRequest(self::LISTED), [self::LISTED], $tokenScope);

		if ($refusedWith !== null) {
			$this->expectException(SecurityException::class);
			$this->expectExceptionCode($refusedWith);
		}
		$middleware->beforeController($this->controller, 'testSetCORSAPIHeaderAttribute');

		$headers = $middleware->afterController($this->controller, 'testSetCORSAPIHeaderAttribute', new Response())->getHeaders();
		$this->assertSame(self::LISTED, $headers['Access-Control-Allow-Origin']);
		$this->assertSame('Origin', $headers['Vary']);
		$this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $headers);
	}

	public function testUnlistedOriginIsProcessedWithoutHeader(): void {
		$this->session->method('isLoggedIn')->willReturn(true);
		$this->session->method('logClientIn')->willReturn(true);
		$this->reflector->reflect($this->controller, 'testSetCORSAPIHeaderAttribute');
		$middleware = $this->middleware($this->crossOriginRequest('https://evil.test'), [self::LISTED]);

		$middleware->beforeController($this->controller, 'testSetCORSAPIHeaderAttribute');

		$headers = $middleware->afterController($this->controller, 'testSetCORSAPIHeaderAttribute', new Response())->getHeaders();
		$this->assertArrayNotHasKey('Access-Control-Allow-Origin', $headers);
		$this->assertSame('Origin', $headers['Vary']);
	}

	public function testAnonymousPublicPageFromListedOrigin(): void {
		$this->session->method('isLoggedIn')->willReturn(false);
		$this->session->expects($this->never())->method('logClientIn');
		$this->reflector->reflect($this->controller, 'testNoCORSAttributeOnAnonymousPublicPageAttribute');
		$middleware = $this->middleware($this->crossOriginRequest(self::LISTED), [self::LISTED]);

		$middleware->beforeController($this->controller, 'testNoCORSAttributeOnAnonymousPublicPageAttribute');

		$headers = $middleware->afterController($this->controller, 'testNoCORSAttributeOnAnonymousPublicPageAttribute', new Response())->getHeaders();
		$this->assertSame(self::LISTED, $headers['Access-Control-Allow-Origin']);
	}

	public function testErrorResponseCarriesHeader(): void {
		$this->reflector->reflect($this->controller, 'testSetCORSAPIHeaderAttribute');
		$middleware = $this->middleware($this->crossOriginRequest(self::LISTED), [self::LISTED]);

		// The dispatcher passes responses from afterException through afterController
		$response = $middleware->afterException($this->controller, 'testSetCORSAPIHeaderAttribute', new SecurityException('denied', 403));
		$headers = $middleware->afterController($this->controller, 'testSetCORSAPIHeaderAttribute', $response)->getHeaders();
		$this->assertSame(self::LISTED, $headers['Access-Control-Allow-Origin']);
	}

	public static function dataPreflightOfApiController(): array {
		return [
			'nothing listed' => [[], 'https://evil.test', true],
			'listed' => [[self::LISTED], self::LISTED, true],
			'unlisted' => [[self::LISTED], 'https://evil.test', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataPreflightOfApiController')]
	public function testPreflightOfApiController(array $origins, string $origin, bool $keepsHeader): void {
		$this->reflector->reflect($this->controller, 'testNoAnnotationNoCORSHEADER');
		$middleware = $this->middleware($this->crossOriginRequest($origin), $origins);
		// What ApiController::preflightedCors() returns
		$response = new Response();
		$response->addHeader('Access-Control-Allow-Origin', $origin);

		$headers = $middleware->afterController($this->controller, 'testNoAnnotationNoCORSHEADER', $response)->getHeaders();
		$this->assertSame($keepsHeader, isset($headers['Access-Control-Allow-Origin']));
	}
}
