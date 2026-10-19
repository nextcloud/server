<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV;

use OCA\DAV\CalDAV\CalDavBackend;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class CalDavBackendSubscriptionCredentialsTest extends TestCase {
	public static function sourceWithPasswordProvider(): array {
		return [
			'plain' => ['https://user:pass@example.com/cal.ics', 'https://user@example.com/cal.ics', 'pass'],
			'webcal' => ['webcal://user:pass@example.com/cal.ics', 'webcal://user@example.com/cal.ics', 'pass'],
			'port, query and fragment' => ['https://user:pass@example.com:8443/cal.ics?a=b@c#frag', 'https://user@example.com:8443/cal.ics?a=b@c#frag', 'pass'],
			'percent-encoded' => ['https://us%40er:p%23ss%3Aw%2Frd%25@example.com/cal.ics', 'https://us%40er@example.com/cal.ics', 'p#ss:w/rd%'],
			'utf-8' => ['https://user:p%C3%A4ss@example.com/cal.ics', 'https://user@example.com/cal.ics', 'päss'],
			'not utf-8' => ['https://user:p%E4ss@example.com/cal.ics', 'https://user@example.com/cal.ics', "p\xE4ss"],
			'unencoded at sign in username' => ['https://user@domain.tld:pass@example.com/cal.ics', 'https://user@domain.tld@example.com/cal.ics', 'pass'],
			'password only' => ['https://:pass@example.com/cal.ics', 'https://example.com/cal.ics', 'pass'],
		];
	}

	#[DataProvider('sourceWithPasswordProvider')]
	public function testSplitAndJoin(string $source, string $expectedSource, string $expectedPassword): void {
		$this->assertSame([$expectedSource, $expectedPassword], CalDavBackend::splitSubscriptionSource($source));
		$this->assertSame($source, CalDavBackend::joinSubscriptionSource($expectedSource, $expectedPassword));
	}

	public static function unencodedPasswordProvider(): array {
		return [
			'plus is literal' => ['https://user:pa+ss@example.com/cal.ics', 'pa+ss'],
			'colon' => ['https://user:pa:ss@example.com/cal.ics', 'pa:ss'],
			'at sign' => ['https://user:pa@ss@example.com/cal.ics', 'pa@ss'],
		];
	}

	#[DataProvider('unencodedPasswordProvider')]
	public function testSplitUnencodedPassword(string $source, string $expectedPassword): void {
		$this->assertSame(['https://user@example.com/cal.ics', $expectedPassword], CalDavBackend::splitSubscriptionSource($source));
	}

	public static function sourceWithoutPasswordProvider(): array {
		return [
			'no user info' => ['https://example.com/cal.ics', 'https://example.com/cal.ics'],
			'port' => ['https://example.com:8443/cal.ics', 'https://example.com:8443/cal.ics'],
			'at sign in path' => ['https://example.com:8443/user@domain/cal.ics', 'https://example.com:8443/user@domain/cal.ics'],
			'at sign in query' => ['https://example.com/cal.ics?user=a:b@c', 'https://example.com/cal.ics?user=a:b@c'],
			'username only' => ['https://user@example.com/cal.ics', 'https://user@example.com/cal.ics'],
			'empty password' => ['https://user:@example.com/cal.ics', 'https://user@example.com/cal.ics'],
			'empty username and password' => ['https://:@example.com/cal.ics', 'https://example.com/cal.ics'],
			'no scheme' => ['user:pass@example.com/cal.ics', 'user:pass@example.com/cal.ics'],
		];
	}

	#[DataProvider('sourceWithoutPasswordProvider')]
	public function testSplitWithoutPassword(string $source, string $expectedSource): void {
		$this->assertSame([$expectedSource, null], CalDavBackend::splitSubscriptionSource($source));
		$this->assertSame($expectedSource, CalDavBackend::joinSubscriptionSource($expectedSource, null));
	}
}
