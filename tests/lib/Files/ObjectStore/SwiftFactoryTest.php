<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use OC\Files\ObjectStore\SwiftFactory;
use OCP\ICache;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class SwiftFactoryTest extends TestCase {
	public static function dataProjectScope(): array {
		return [
			'tenantName' => [['tenantName' => 'project']],
			'legacy tenant' => [['tenant' => 'project']],
			'tenantName takes precedence' => [['tenantName' => 'project', 'tenant' => 'legacy']],
		];
	}

	#[DataProvider('dataProjectScope')]
	public function testProjectScopeWithDomain(array $tenantParams): void {
		$cache = $this->createMock(ICache::class);
		// A valid cached token avoids the authentication request
		$cache->method('get')
			->willReturn(json_encode([
				'id' => 'token',
				'expires_at' => (new \DateTimeImmutable('+1 hour'))->format('c'),
				'catalog' => [],
			]));

		$factory = new SwiftFactory($cache, [
			'url' => 'https://keystone.example.com/v3',
			'user' => ['name' => 'user', 'password' => 'password', 'domain' => ['name' => 'default']],
			'domain' => 'default',
			...$tenantParams,
		], $this->createMock(LoggerInterface::class));

		self::invokePrivate($factory, 'getClient');

		$this->assertSame(
			['project' => ['name' => 'project', 'domain' => ['name' => 'default']]],
			self::invokePrivate($factory, 'params')['scope'],
		);
	}
}
