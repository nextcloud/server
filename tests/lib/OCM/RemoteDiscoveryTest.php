<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\OCM;

use OC\Memcache\ArrayCache;
use OC\OCM\OCMDiscoveryService;
use OC\OCM\OCMSignatoryManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\Security\Signature\ISignatureManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class RemoteDiscoveryTest extends TestCase {
	private const REMOTE = 'https://remote.example.org';

	private IClient&MockObject $client;
	private ArrayCache $cache;
	private OCMDiscoveryService $discoveryService;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$this->cache = new ArrayCache('');
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);

		$this->discoveryService = new OCMDiscoveryService(
			$cacheFactory,
			$clientService,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(IConfig::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(ISignatureManager::class),
			$this->createMock(OCMSignatoryManager::class),
			$this->createMock(ICloudIdManager::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function respondWith(array $document): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(json_encode($document, JSON_THROW_ON_ERROR));
		$this->client->method('get')->willReturn($response);
	}

	private function discoveryDocument(array $extra = []): array {
		return [
			'enabled' => true,
			'apiVersion' => '1.1.0',
			'endPoint' => self::REMOTE . '/ocm',
			'resourceTypes' => [],
		] + $extra;
	}

	public function testDiscoverAcceptsAndCachesDocument(): void {
		$this->respondWith($this->discoveryDocument());

		$provider = $this->discoveryService->discover(self::REMOTE);

		$this->assertSame(self::REMOTE . '/ocm', $provider->getEndPoint());
		$this->assertIsString($this->cache->get(self::REMOTE));
	}

	public function testDiscoverRejectsOversizedDocument(): void {
		$this->respondWith($this->discoveryDocument(['padding' => str_repeat('a', 64 * 1024)]));

		try {
			$this->discoveryService->discover(self::REMOTE);
			$this->fail('Expected OCMProviderException');
		} catch (OCMProviderException) {
		}

		$this->assertFalse($this->cache->get(self::REMOTE));
	}
}
