<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\DAV;
use OC\OCM\Rfc9421SignatoryManager;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCM\IOCMProvider;
use OCP\Security\Signature\ISignatureManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class DAVTest extends TestCase {
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();

		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$this->overwriteService(IClientService::class, $clientService);
	}

	protected function tearDown(): void {
		Server::get(IConfig::class)->deleteSystemValue('davstorage_allow_local_address');
		$this->restoreService(IClientService::class);
		parent::tearDown();
	}

	private function createStorage(): TestDAVStorage {
		return new TestDAVStorage([
			'host' => 'nas.local',
			'user' => 'user',
			'password' => 'password',
			'root' => '/',
			'secure' => false,
		]);
	}

	private function createSignedStorage(IOCMProvider $provider): TestDAVStorage {
		$discovery = $this->createMock(IOCMDiscoveryService::class);
		$discovery->method('discover')->willReturn($provider);
		return new TestDAVStorage([
			'host' => 'remote.example.com',
			'user' => 'grant-secret',
			'password' => '',
			'root' => '/',
			'secure' => true,
			'requireSignedTokenExchange' => true,
			'discoveryService' => $discovery,
		]);
	}

	public function testSignedExchangeRequiresCapabilityAndSameOrigin(): void {
		foreach ([['https://remote.example.com/token', false], ['https://other.example.com/token', true]] as [$endpoint, $capability]) {
			$provider = $this->createMock(IOCMProvider::class);
			$provider->method('getTokenEndPoint')->willReturn($endpoint);
			$provider->method('hasCapability')->willReturn($capability);
			$this->client->expects($this->never())->method('post');

			try {
				$this->createSignedStorage($provider)->callExchangeRefreshToken();
				$this->fail('The token exchange must reject this endpoint');
			} catch (StorageNotAvailableException) {
			}
		}
	}

	public function testSignedExchangeUsesRfc9421WithoutRedirects(): void {
		$provider = $this->createMock(IOCMProvider::class);
		$provider->method('getTokenEndPoint')->willReturn('https://remote.example.com/token');
		$provider->method('hasCapability')->with('http-sig')->willReturn(true);
		$signatureManager = $this->createMock(ISignatureManager::class);
		$signatureManager->expects($this->once())->method('signOutgoingRequestIClientPayload')
			->willReturnCallback(function ($signatory, array $options): array {
				$this->assertInstanceOf(Rfc9421SignatoryManager::class, $signatory);
				$this->assertFalse($options['allow_redirects']);
				return $options;
			});
		$this->overwriteService(ISignatureManager::class, $signatureManager);
		try {
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn('{"access_token":"issued","token_type":"Bearer"}');
			$this->client->expects($this->once())->method('post')->willReturn($response);

			$this->assertSame('issued', $this->createSignedStorage($provider)->callExchangeRefreshToken());
		} finally {
			$this->restoreService(ISignatureManager::class);
		}
	}

	public static function allowLocalAddressProvider(): array {
		return [
			'not configured' => [null, false],
			'disabled' => [false, false],
			'enabled' => [true, true],
		];
	}

	#[DataProvider(methodName: 'allowLocalAddressProvider')]
	public function testFopenReadPassesAllowLocalAddress(?bool $configValue, bool $expected): void {
		if ($configValue !== null) {
			Server::get(IConfig::class)->setSystemValue('davstorage_allow_local_address', $configValue);
		}

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(fopen('php://memory', 'r'));

		$this->client->expects($this->once())
			->method('get')
			->with(
				'http://nas.local/file.txt',
				$this->callback(fn (array $options): bool => $options['nextcloud']['allow_local_address'] === $expected),
			)
			->willReturn($response);

		$this->assertIsResource($this->createStorage()->fopen('file.txt', 'r'));
	}

	#[DataProvider(methodName: 'allowLocalAddressProvider')]
	public function testUploadFilePassesAllowLocalAddress(?bool $configValue, bool $expected): void {
		if ($configValue !== null) {
			Server::get(IConfig::class)->setSystemValue('davstorage_allow_local_address', $configValue);
		}

		$this->client->expects($this->once())
			->method('put')
			->with(
				'http://nas.local/file.txt',
				$this->callback(fn (array $options): bool => $options['nextcloud']['allow_local_address'] === $expected),
			);

		$source = Server::get(ITempManager::class)->getTemporaryFile();
		$this->createStorage()->callUploadFile($source, 'file.txt');
	}
}

class TestDAVStorage extends DAV {
	public function callExchangeRefreshToken(): string {
		return $this->exchangeRefreshToken();
	}

	public function callUploadFile(string $path, string $target): void {
		$this->uploadFile($path, $target);
	}

	#[\Override]
	protected function removeCachedFile(string $path): void {
	}
}
