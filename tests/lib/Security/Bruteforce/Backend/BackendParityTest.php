<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Security\Bruteforce\Backend;

use OC\Memcache\ArrayCache;
use OC\Security\Bruteforce\Backend\DatabaseBackend;
use OC\Security\Bruteforce\Backend\IBackend;
use OC\Security\Bruteforce\Backend\MemoryCacheBackend;
use OC\Security\Bruteforce\Throttler;
use OC\Security\Crypto;
use OC\Security\Ip\BruteforceAllowList;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Test\TestCase;

#[Group('DB')]
class BackendParityTest extends TestCase {
	private const IP = '192.0.2.147';
	private const SUBNET = self::IP . '/32';
	private const NOW = 200000;

	public static function backends(): array {
		return [
			'database' => [true],
			'memory cache' => [false],
		];
	}

	private function makeBackend(bool $database, ITimeFactory $clock): IBackend {
		if ($database) {
			return new DatabaseBackend(Server::get(IDBConnection::class), new NullLogger());
		}

		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn(new ArrayCache());
		return new MemoryCacheBackend($factory, $clock, new NullLogger());
	}

	#[DataProvider('backends')]
	public function testUniqueAttemptsAndUserReset(bool $database): void {
		$now = self::NOW;
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturnCallback(static function () use (&$now): int {
			return $now;
		});
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->with('auth.bruteforce.protection.enabled', true)->willReturn(true);
		$config->method('getSystemValueString')->with('secret')->willReturn('test-secret');
		$allowList = $this->createMock(BruteforceAllowList::class);
		$allowList->method('isBypassListed')->willReturn(false);
		$backend = $this->makeBackend($database, $clock);
		$crypto = new Crypto($config);
		$throttler = new Throttler(
			$clock,
			$this->createMock(LoggerInterface::class),
			$config,
			$backend,
			$allowList,
			$this->createMock(IEventDispatcher::class),
			$crypto,
		);
		$alice = ['user' => 'alice'];
		$credentials = ['alice', 'wrong-password'];
		// Ensure the fixture exercises the former binary JSON failure.
		$this->assertFalse(json_encode($crypto->calculateHMAC(json_encode($credentials, JSON_THROW_ON_ERROR))));

		try {
			$throttler->registerUniqueAttempt('login', self::IP, $credentials, $alice);
			$throttler->registerUniqueAttempt('login', self::IP, $credentials, $alice);
			$this->assertSame(1, $throttler->getAttempts(self::IP, 'login'));

			$now += 13 * 3600;
			$this->assertSame(0, $throttler->getAttempts(self::IP, 'login'));
			// A write to the same subnet must not prune the older attempt.
			$throttler->registerAttempt('login', self::IP, ['user' => 'bob']);
			$throttler->registerUniqueAttempt('login', self::IP, $credentials, $alice);
			$this->assertSame(1, $throttler->getAttempts(self::IP, 'login'));
			$this->assertSame(2, $throttler->getAttempts(self::IP, 'login', 48));

			$now = self::NOW + 48 * 3600;
			$throttler->registerUniqueAttempt('login', self::IP, $credentials, $alice);
			$this->assertSame(1, $throttler->getAttempts(self::IP, 'login'));
			$throttler->registerUniqueAttempt('login', self::IP, ['alice', 'other-password'], $alice);
			$this->assertSame(2, $backend->getAttempts(self::SUBNET, self::NOW, 'login', $alice));

			$throttler->resetDelay(self::IP, 'login', $alice);
			$this->assertSame(0, $backend->getAttempts(self::SUBNET, 0, 'login', $alice));
			$this->assertSame(1, $backend->getAttempts(self::SUBNET, 0, 'login', ['user' => 'bob']));
		} finally {
			$backend->resetAttempts(self::SUBNET);
		}
	}

	#[DataProvider('backends')]
	public function testMetadataFilters(bool $database): void {
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturn(self::NOW);
		$backend = $this->makeBackend($database, $clock);
		$prefix = str_repeat('a', 300);
		$first = ['user' => $prefix . '1'];
		$second = ['user' => $prefix . '2'];
		$invalid = ['user' => "\xff"];

		try {
			foreach ([$first, $second, $invalid] as $metadata) {
				$backend->registerAttempt(self::IP, self::SUBNET, self::NOW, 'login', $metadata);
			}
			$this->assertSame(3, $backend->getAttempts(self::SUBNET, 0, null, $invalid));
			$this->assertSame(0, $backend->getAttempts(self::SUBNET, 0, 'login', $invalid));
			$this->assertSame(1, $backend->getAttempts(self::SUBNET, 0, 'login', $first));

			$backend->resetAttempts(self::SUBNET, 'login', $invalid);
			$backend->resetAttempts(self::SUBNET, 'login', $first);
			$this->assertSame(2, $backend->getAttempts(self::SUBNET, 0, 'login'));
			$this->assertSame(1, $backend->getAttempts(self::SUBNET, 0, 'login', $second));
		} finally {
			$backend->resetAttempts(self::SUBNET);
		}
	}
}
