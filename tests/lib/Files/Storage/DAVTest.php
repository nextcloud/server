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
use Sabre\DAV\Xml\Property\ResourceType;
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

	private const MTIME = 'Mon, 01 Dec 2025 10:00:00 GMT';
	private const OTHER_MTIME = 'Mon, 01 Dec 2025 10:00:01 GMT';

	private static function fileResponse(string $etag, ?string $size = '5', ?string $mtime = self::MTIME): array {
		return array_filter([
			'{DAV:}getetag' => $etag,
			'{DAV:}getcontentlength' => $size,
			'{DAV:}getlastmodified' => $mtime,
		], fn (?string $value): bool => $value !== null);
	}

	public static function strongEtagProvider(): array {
		$max = str_repeat('a', 40);
		$tooLong = str_repeat('a', 41);
		$sha256 = str_repeat('a', 64);
		return [
			'quoted' => ['"abc123"', 'abc123'],
			'unquoted' => ['abc123', 'abc123'],
			'40 characters' => ['"' . $max . '"', $max],
			'41 characters' => ['"' . $tooLong . '"', md5($tooLong)],
			'64 characters' => ['"' . $sha256 . '"', md5($sha256)],
		];
	}

	#[DataProvider(methodName: 'strongEtagProvider')]
	public function testStatKeepsStrongEtag(string $remoteEtag, string $expected): void {
		$storage = $this->createStorage();
		$storage->propfindResponse = self::fileResponse($remoteEtag);

		$this->assertSame($expected, $storage->stat('file.txt')['etag']);
	}

	public static function unchangedResponseProvider(): array {
		return [
			'strong' => [self::fileResponse('"abc123"')],
			'strong 41 characters' => [self::fileResponse('"' . str_repeat('a', 41) . '"')],
			'strong 64 characters' => [self::fileResponse('"' . str_repeat('a', 64) . '"')],
			'weak' => [self::fileResponse('W/"abc123"')],
			'weak 64 characters' => [self::fileResponse('W/"' . str_repeat('a', 64) . '"')],
			'weak collection without content length' => [[
				'{DAV:}getetag' => 'W/"abc123"',
				'{DAV:}getlastmodified' => self::MTIME,
				'{DAV:}resourcetype' => new ResourceType(['{DAV:}collection']),
			]],
		];
	}

	#[DataProvider(methodName: 'unchangedResponseProvider')]
	public function testHasUpdatedIgnoresUnchangedResponse(array $response): void {
		$this->assertFalse($this->hasUpdatedAfter($response, $response));
	}

	public function testStatDoesNotExposeWeakEtagAsIs(): void {
		$storage = $this->createStorage();
		$storage->propfindResponse = self::fileResponse('W/"abc123"');
		$etag = $storage->stat('file.txt')['etag'];

		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $etag);
		$this->assertNotSame(md5('abc123'), $etag);

		$storage->propfindResponse = self::fileResponse('"abc123"');
		$this->assertNotSame($etag, $storage->stat('file.txt')['etag'], 'weak and strong ETag with the same value must not give the same cache ETag');
	}

	public static function changedResponseProvider(): array {
		$weak = 'W/"abc123"';
		$otherWeak = 'W/"def456"';
		return [
			'strong value' => [self::fileResponse('"abc123"'), self::fileResponse('"def456"')],
			'strong 40 characters' => [self::fileResponse('"' . str_repeat('a', 40) . '"'), self::fileResponse('"' . str_repeat('a', 39) . 'b"')],
			'strong 41 characters' => [self::fileResponse('"' . str_repeat('a', 41) . '"'), self::fileResponse('"' . str_repeat('a', 40) . 'b"')],
			'strong 64 characters' => [self::fileResponse('"' . str_repeat('a', 64) . '"'), self::fileResponse('"' . str_repeat('a', 63) . 'b"')],
			'weak to strong' => [self::fileResponse($weak), self::fileResponse('"abc123"')],
			'strong to weak' => [self::fileResponse('"abc123"'), self::fileResponse($weak)],
			'weak value' => [self::fileResponse($weak), self::fileResponse($otherWeak)],
			'weak 64 characters value' => [self::fileResponse('W/"' . str_repeat('a', 64) . '"'), self::fileResponse('W/"' . str_repeat('a', 63) . 'b"')],
			'weak size' => [self::fileResponse($weak), self::fileResponse($weak, '6')],
			'weak mtime' => [self::fileResponse($weak), self::fileResponse($weak, '5', self::OTHER_MTIME)],
			'weak value and size' => [self::fileResponse($weak), self::fileResponse($otherWeak, '6')],
			'weak value and mtime' => [self::fileResponse($weak), self::fileResponse($otherWeak, '5', self::OTHER_MTIME)],
			'weak size and mtime' => [self::fileResponse($weak), self::fileResponse($weak, '6', self::OTHER_MTIME)],
			'weak value, size and mtime' => [self::fileResponse($weak), self::fileResponse($otherWeak, '6', self::OTHER_MTIME)],
		];
	}

	#[DataProvider(methodName: 'changedResponseProvider')]
	public function testHasUpdatedDetectsChangedResponse(array $cachedResponse, array $newResponse): void {
		$this->assertTrue($this->hasUpdatedAfter($cachedResponse, $newResponse));
	}

	public static function unusableWeakEtagProvider(): array {
		return [
			'missing mtime' => [self::fileResponse('W/"abc123"', '5', null)],
			'invalid mtime' => [self::fileResponse('W/"abc123"', '5', 'not a date')],
			'missing size' => [self::fileResponse('W/"abc123"', null)],
			'negative size' => [self::fileResponse('W/"abc123"', '-1')],
			'collection without mtime' => [[
				'{DAV:}getetag' => 'W/"abc123"',
				'{DAV:}resourcetype' => new ResourceType(['{DAV:}collection']),
			]],
		];
	}

	#[DataProvider(methodName: 'unusableWeakEtagProvider')]
	public function testHasUpdatedRevalidatesWeakEtagWithoutValidMetadata(array $response): void {
		$this->assertTrue($this->hasUpdatedAfter($response, $response));
	}

	#[DataProvider(methodName: 'unusableWeakEtagProvider')]
	public function testStatStoresStableLocalEtagForWeakEtagWithoutValidMetadata(array $response): void {
		$storage = $this->createStorage();
		$storage->propfindResponse = $response;
		$etag = $storage->stat('file.txt')['etag'];

		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $etag);
		$this->assertStringNotContainsString('abc123', $etag, 'the weak remote validator must not be stored');
		$this->assertNotSame(md5('abc123'), $etag);
		$this->assertSame($etag, $storage->stat('file.txt')['etag'], 'an unchanged response must give the same ETag on every scan');

		$storage->propfindResponse = ['{DAV:}getetag' => 'W/"def456"'] + $response;
		$this->assertNotSame($etag, $storage->stat('file.txt')['etag'], 'a changed weak value must give a new ETag');
	}

	/**
	 * Cache the entry as stat() returns it for $cachedResponse, then check for updates with $newResponse
	 */
	private function hasUpdatedAfter(array $cachedResponse, array $newResponse): bool {
		$storage = $this->createStorage();
		$storage->propfindResponse = $cachedResponse;
		$cache = $this->createMock(ICache::class);
		$cache->method('get')
			->with('file.txt')
			->willReturn(['etag' => $storage->stat('file.txt')['etag'], 'permissions' => 1]);
		$storage->mockCache = $cache;

		$storage->propfindResponse = $newResponse;
		return $storage->hasUpdated('file.txt', 0);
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
