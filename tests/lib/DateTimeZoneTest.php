<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\DateTimeZone;
use OCP\IConfig;
use OCP\ISession;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

class DateTimeZoneTest extends TestCase {
	public static function dataGetTimeZone(): array {
		return [
			'current user without timezone uses the session' => [null, 'alice', '', 2, 'Etc/GMT-2'],
			'current user passed explicitly uses the session' => ['alice', 'alice', '', 2, 'Etc/GMT-2'],
			'other user does not get the timezone of the session' => ['bob', 'alice', '', 2, 'America/New_York'],
			'user without a logged in session gets the default' => ['bob', null, '', 2, 'America/New_York'],
			'current user without session timezone gets the default' => [null, 'alice', '', null, 'America/New_York'],
			'stored timezone wins over the session' => [null, 'alice', 'Asia/Tokyo', 2, 'Asia/Tokyo'],
			'stored timezone of another user is used' => ['bob', 'alice', 'Asia/Tokyo', 2, 'Asia/Tokyo'],
		];
	}

	#[DataProvider('dataGetTimeZone')]
	public function testGetTimeZone(?string $userId, ?string $sessionUserId, string $storedTimezone, ?int $sessionOffset, string $expected): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')
			->with($userId ?? $sessionUserId, 'core', 'timezone', '')
			->willReturn($storedTimezone);
		$config->method('getSystemValueString')
			->with('default_timezone', 'UTC')
			->willReturn('America/New_York');

		$session = $this->createMock(ISession::class);
		$session->method('exists')
			->with('timezone')
			->willReturn($sessionOffset !== null);
		$session->method('get')
			->willReturnMap([
				['user_id', $sessionUserId],
				['timezone', $sessionOffset],
			]);

		$dateTimeZone = new DateTimeZone($config, $session, $this->createMock(LoggerInterface::class));

		$this->assertSame($expected, $dateTimeZone->getTimeZone(userId: $userId)->getName());
	}
}
