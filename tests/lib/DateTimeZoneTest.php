<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\DateTimeZone;
use OC\User\Session;
use OCP\IConfig;
use OCP\ISession;
use Psr\Log\LoggerInterface;

class DateTimeZoneTest extends TestCase {
	public function testGetTimeZoneUsesCurrentSession(): void {
		$config = $this->createMock(IConfig::class);
		$firstSession = $this->createMock(ISession::class);
		$secondSession = $this->createMock(ISession::class);
		$logger = $this->createMock(LoggerInterface::class);
		$userSession = $this->createMock(Session::class);

		$userSession->method('getSession')->willReturnOnConsecutiveCalls($firstSession, $secondSession);
		$firstSession->method('get')->with('user_id')->willReturn('alice');
		$secondSession->method('get')->with('user_id')->willReturn('bob');
		$config->method('getUserValue')->willReturnMap([
			['alice', 'core', 'timezone', '', 'Europe/Berlin'],
			['bob', 'core', 'timezone', '', 'America/New_York'],
		]);

		$dtz = new DateTimeZone($config, $userSession, $logger);
		$this->assertSame('Europe/Berlin', $dtz->getTimeZone()->getName());
		$this->assertSame('America/New_York', $dtz->getTimeZone()->getName());
	}

	public function testGetTimeZoneFallbackToSessionUserId(): void {
		$config = $this->createMock(IConfig::class);
		$session = $this->createMock(ISession::class);
		$logger = $this->createMock(LoggerInterface::class);
		$userSession = $this->createMock(Session::class);

		$userSession->method('getSession')->willReturn($session);
		$session->method('get')->with('user_id')->willReturn('bob');
		$config->method('getUserValue')
			->with('bob', 'core', 'timezone', '')
			->willReturn('America/New_York');

		$dtz = new DateTimeZone($config, $userSession, $logger);
		$this->assertSame('America/New_York', $dtz->getTimeZone()->getName());
	}

	public function testGetTimeZoneExplicitUserIdOverridesSession(): void {
		$config = $this->createMock(IConfig::class);
		$session = $this->createMock(ISession::class);
		$logger = $this->createMock(LoggerInterface::class);
		$userSession = $this->createMock(Session::class);

		$userSession->method('getSession')->willReturn($session);
		$session->method('get')->with('user_id')->willReturn('alice');
		$config->method('getUserValue')
			->with('charlie', 'core', 'timezone', '')
			->willReturn('Asia/Tokyo');

		$dtz = new DateTimeZone($config, $userSession, $logger);
		$this->assertSame('Asia/Tokyo', $dtz->getTimeZone(false, 'charlie')->getName());
	}
}
