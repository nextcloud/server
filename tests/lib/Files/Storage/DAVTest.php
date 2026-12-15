<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\DAV;
use OCP\Files\Cache\ICache;
use OCP\Files\Storage\IStorage;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\ITempManager;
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

	public static function etagProvider(): array {
		$max = str_repeat('a', 40);
		$tooLong = str_repeat('a', 41);
		$sha256 = str_repeat('a', 64);
		return [
			'strong' => ['"abc123"', 'abc123'],
			'weak' => ['W/"abc123"', 'abc123'],
			'unquoted' => ['abc123', 'abc123'],
			'40 characters' => ['"' . $max . '"', $max],
			'weak 40 characters' => ['W/"' . $max . '"', $max],
			'41 characters' => ['"' . $tooLong . '"', md5($tooLong)],
			'weak 41 characters' => ['W/"' . $tooLong . '"', md5($tooLong)],
			'64 characters' => ['"' . $sha256 . '"', md5($sha256)],
			'weak 64 characters' => ['W/"' . $sha256 . '"', md5($sha256)],
		];
	}

	#[DataProvider(methodName: 'etagProvider')]
	public function testStatNormalizesEtag(string $remoteEtag, string $expected): void {
		$storage = $this->createStorage();
		$storage->propfindResponse = ['{DAV:}getetag' => $remoteEtag];

		$this->assertSame($expected, $storage->stat('file.txt')['etag']);
	}

	#[DataProvider(methodName: 'etagProvider')]
	public function testHasUpdatedIgnoresUnchangedEtag(string $remoteEtag, string $expected): void {
		$storage = $this->createStorage();
		$storage->propfindResponse = ['{DAV:}getetag' => $remoteEtag];
		$storage->mockCache = $this->createCacheWithEtag($expected);

		$this->assertFalse($storage->hasUpdated('file.txt', 0));
	}

	public static function changedEtagProvider(): array {
		return [
			'strong' => ['"abc123"', '"def456"'],
			'weak' => ['W/"abc123"', 'W/"def456"'],
			'weak to strong' => ['W/"abc123"', '"def456"'],
			'40 characters' => ['"' . str_repeat('a', 40) . '"', '"' . str_repeat('a', 39) . 'b"'],
			'41 characters' => ['"' . str_repeat('a', 41) . '"', '"' . str_repeat('a', 40) . 'b"'],
			'64 characters' => ['"' . str_repeat('a', 64) . '"', '"' . str_repeat('a', 63) . 'b"'],
			'weak 64 characters' => ['W/"' . str_repeat('a', 64) . '"', 'W/"' . str_repeat('a', 63) . 'b"'],
		];
	}

	#[DataProvider(methodName: 'changedEtagProvider')]
	public function testHasUpdatedDetectsChangedEtag(string $cachedRemoteEtag, string $newRemoteEtag): void {
		$storage = $this->createStorage();
		$storage->propfindResponse = ['{DAV:}getetag' => $cachedRemoteEtag];
		$storage->mockCache = $this->createCacheWithEtag($storage->stat('file.txt')['etag']);

		$storage->propfindResponse = ['{DAV:}getetag' => $newRemoteEtag];

		$this->assertTrue($storage->hasUpdated('file.txt', 0));
	}

	private function createCacheWithEtag(string $etag): ICache&MockObject {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')
			->with('file.txt')
			->willReturn(['etag' => $etag, 'permissions' => 1]);
		return $cache;
	}
}

class TestDAVStorage extends DAV {
	public array|false|null $propfindResponse = null;
	public ?ICache $mockCache = null;

	public function callUploadFile(string $path, string $target): void {
		$this->uploadFile($path, $target);
	}

	#[\Override]
	protected function propfind(string $path): array|false {
		return $this->propfindResponse ?? parent::propfind($path);
	}

	#[\Override]
	public function getCache(string $path = '', ?IStorage $storage = null): ICache {
		return $this->mockCache ?? parent::getCache($path, $storage);
	}

	#[\Override]
	protected function removeCachedFile(string $path): void {
	}
}
