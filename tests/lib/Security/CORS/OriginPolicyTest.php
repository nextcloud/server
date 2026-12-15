<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Security\CORS;

use OC\Security\CORS\OriginPolicy;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class OriginPolicyTest extends TestCase {
	private function policy(array $origins, bool $publicShares = false): OriginPolicy {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueArray')
			->with('core', OriginPolicy::CONFIG_ALLOWED_ORIGINS)
			->willReturn($origins);
		$appConfig->method('getValueBool')
			->with('core', OriginPolicy::CONFIG_PUBLIC_SHARES)
			->willReturn($publicShares);
		return new OriginPolicy($appConfig);
	}

	public static function dataIsAllowed(): array {
		return [
			'nothing configured' => [[], 'https://app.example.com', false],
			'exact' => [['https://app.example.com'], 'https://app.example.com', true],
			'entry case and trailing slash' => [['HTTPS://App.Example.com/'], 'https://app.example.com', true],
			'origin case' => [['https://app.example.com'], 'https://APP.example.com', true],
			'other scheme' => [['https://app.example.com'], 'http://app.example.com', false],
			'other port' => [['https://app.example.com'], 'https://app.example.com:8443', false],
			'listed port' => [['https://app.example.com:8443'], 'https://app.example.com:8443', true],
			'other host' => [['https://app.example.com'], 'https://other.example.com', false],
			'entry as prefix of the host' => [['https://app.example.com'], 'https://app.example.com.evil.test', false],
			'several entries' => [['https://a.test', 'https://b.test'], 'https://b.test', true],
			'non-string entry' => [[['https://app.example.com'], 1, null, 'https://b.test'], 'https://b.test', true],
			'wildcard subdomain' => [['https://*.example.com'], 'https://app.example.com', true],
			'wildcard nested subdomain' => [['https://*.example.com'], 'https://a.b.example.com', true],
			'wildcard parent domain' => [['https://*.example.com'], 'https://example.com', false],
			'wildcard suffix-sharing domain' => [['https://*.example.com'], 'https://evilexample.com', false],
			'wildcard other scheme' => [['https://*.example.com'], 'http://app.example.com', false],
			'wildcard with port' => [['https://*.example.com:8443'], 'https://app.example.com:8443', true],
			'wildcard other port' => [['https://*.example.com'], 'https://app.example.com:8443', false],
			'wildcard missing listed port' => [['https://*.example.com:8443'], 'https://app.example.com', false],
			'wildcard with port-like label' => [['https://*.example.com'], 'https://evil.test:1.example.com', false],
			'wildcard in the middle of the host' => [['https://app.*.example.com'], 'https://app.a.example.com', false],
			'any' => [['*'], 'https://app.example.com', true],
			'any with http and port' => [['*'], 'http://localhost:8090', true],
			'any with IPv6' => [['*'], 'http://[::1]:8090', true],
			'any and null' => [['*'], 'null', false],
			'listed null' => [['null'], 'null', false],
			'any and extension' => [['*'], 'moz-extension://abc', false],
			'listed extension' => [['moz-extension://abc'], 'moz-extension://abc', false],
			'origin with path' => [['*'], 'https://app.example.com/path', false],
		];
	}

	#[DataProvider('dataIsAllowed')]
	public function testIsAllowed(array $origins, string $origin, bool $expected): void {
		$this->assertSame($expected, $this->policy($origins)->isAllowed($origin));
	}

	public static function dataIsAllowedForPublicShares(): array {
		return [
			'off, listed' => [false, ['https://app.example.com'], 'https://app.example.com', false],
			'on, nothing listed' => [true, [], 'https://app.example.com', true],
			'on, nothing listed, http with port' => [true, [], 'http://localhost:8090', true],
			'on, nothing listed, null' => [true, [], 'null', false],
			'on, nothing listed, extension' => [true, [], 'moz-extension://abc', false],
			'on, listed' => [true, ['https://app.example.com'], 'https://app.example.com', true],
			'on, unlisted' => [true, ['https://app.example.com'], 'https://evil.test', false],
		];
	}

	#[DataProvider('dataIsAllowedForPublicShares')]
	public function testIsAllowedForPublicShares(bool $publicShares, array $origins, string $origin, bool $expected): void {
		$this->assertSame($expected, $this->policy($origins, $publicShares)->isAllowedForPublicShares($origin));
	}

	public static function dataCrossOrigin(): array {
		return [
			'no header' => ['', null],
			'same origin' => ['https://cloud.example.com', null],
			'same origin, other case' => ['https://Cloud.Example.com', null],
			'other host' => ['https://app.example.com', 'https://app.example.com'],
			'same host, other scheme (TLS proxy without overwriteprotocol)' => ['http://cloud.example.com', null],
			'host header other than overwritehost' => ['https://alias.example.com', null],
			'other port' => ['https://cloud.example.com:8443', 'https://cloud.example.com:8443'],
			'null' => ['null', 'null'],
		];
	}

	#[DataProvider('dataCrossOrigin')]
	public function testCrossOrigin(string $header, ?string $expected): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Origin')->willReturn($header);
		$request->method('getServerHost')->willReturn('cloud.example.com');
		$request->method('getInsecureServerHost')->willReturn('alias.example.com');

		$this->assertSame($expected, $this->policy([])->crossOrigin($request));
	}
}
