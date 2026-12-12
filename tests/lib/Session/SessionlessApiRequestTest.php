<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Session;

use OC\Session\SessionlessApiRequest;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class SessionlessApiRequestTest extends TestCase {
	private const SESSION_NAME = 'ocabcdef123';

	public static function dataMatches(): array {
		$basic = 'Basic dXNlcjphcHBwYXNzd29yZA==';
		$bearer = 'Bearer apppassword';
		return [
			'app password on OCS v2' => ['/ocs/v2.php', '/cloud/user', $basic, [], true],
			'app password on OCS v1' => ['/ocs/v1.php', '/cloud/user', $basic, [], true],
			'bearer token on OCS' => ['/ocs/v2.php', '/cloud/user', $bearer, [], true],
			'app password on an app API' => ['/index.php', '/apps/openregister/api/objects', $basic, [], true],
			'app password on an app API in a subdirectory' => ['/nextcloud/index.php', '/apps/deck/api/v1.0/boards', $basic, [], true],
			'same-site cookies only' => ['/ocs/v2.php', '/cloud/user', $basic, ['nc_sameSiteCookielax' => 'true', '__Host-nc_sameSiteCookiestrict' => 'true'], true],
			'no authorization header' => ['/ocs/v2.php', '/cloud/user', '', [], false],
			'other authorization scheme' => ['/ocs/v2.php', '/cloud/user', 'Negotiate abc', [], false],
			'session cookie' => ['/ocs/v2.php', '/cloud/user', $basic, [self::SESSION_NAME => 'abc'], false],
			'remember-me cookie' => ['/ocs/v2.php', '/cloud/user', $basic, ['nc_token' => 'abc'], false],
			'session id cookie' => ['/ocs/v2.php', '/cloud/user', $basic, ['nc_session_id' => 'abc'], false],
			'WebDAV' => ['/remote.php', '/dav/files/user', $basic, [], false],
			'CalDAV' => ['/remote.php', '/dav/calendars/user/personal', $basic, [], false],
			'public share' => ['/public.php', '/webdav', $basic, [], false],
			'page route' => ['/index.php', '/apps/files/', $basic, [], false],
			'login page' => ['/index.php', '/login', $basic, [], false],
		];
	}

	#[DataProvider('dataMatches')]
	public function testMatches(string $scriptName, string $pathInfo, string $authorization, array $cookies, bool $expected): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getScriptName')->willReturn($scriptName);
		$request->method('getRawPathInfo')->willReturn($pathInfo);
		$request->method('getHeader')->willReturnMap([['Authorization', $authorization]]);
		$request->method('getCookie')->willReturnCallback(fn (string $name) => $cookies[$name] ?? null);

		$this->assertSame($expected, (new SessionlessApiRequest())->matches($request, self::SESSION_NAME));
	}

	public function testUnprocessablePathKeepsTheSession(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getScriptName')->willReturn('/index.php');
		$request->method('getRawPathInfo')->willThrowException(new \Exception('The requested uri cannot be processed'));
		$request->method('getHeader')->willReturnMap([['Authorization', 'Basic dXNlcjphcHBwYXNzd29yZA==']]);
		$request->method('getCookie')->willReturn(null);

		$this->assertFalse((new SessionlessApiRequest())->matches($request, self::SESSION_NAME));
	}
}
