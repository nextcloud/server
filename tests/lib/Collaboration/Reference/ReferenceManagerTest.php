<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Collaboration\Reference;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OC\AppFramework\Bootstrap\ServiceRegistration;
use OC\Collaboration\Reference\File\FileReferenceProvider;
use OC\Collaboration\Reference\LinkReferenceProvider;
use OC\Collaboration\Reference\ReferenceManager;
use OC\Memcache\ArrayCache;
use OCP\Collaboration\Reference\IPublicReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ReferenceManagerTest extends TestCase {
	private const FILE_LINK = 'https://cloud.example.com/f/23';
	private const FIRST_LINK = 'https://cloud.example.com/apps/first/23';
	private const SECOND_LINK = 'https://cloud.example.com/apps/second/23';
	private const WEB_LINK = 'https://example.org/page';

	private LinkReferenceProvider&MockObject $linkProvider;
	private ReferenceManager $manager;

	protected function setUp(): void {
		parent::setUp();

		// Every provider returns the same prefix and key
		$fileProvider = $this->createMock(FileReferenceProvider::class);
		$firstProvider = $this->createMock(IPublicReferenceProvider::class);
		// JsonSerializable only gives this provider a class of its own
		$secondProvider = $this->createMockForIntersectionOfInterfaces([IPublicReferenceProvider::class, \JsonSerializable::class]);
		$providers = [self::FILE_LINK => $fileProvider, self::FIRST_LINK => $firstProvider, self::SECOND_LINK => $secondProvider];
		foreach ($providers as $link => $provider) {
			$provider->method('matchReference')->willReturnCallback(fn (string $id): bool => $id === $link);
			$provider->method('getCachePrefix')->willReturn('prefix');
			$provider->method('getCacheKey')->willReturn('key');
			$provider->method('resolveReference')->willReturn(new Reference($link));
		}
		foreach ([self::FIRST_LINK => $firstProvider, self::SECOND_LINK => $secondProvider] as $link => $provider) {
			$provider->method('getCacheKeyPublic')->willReturn('key');
			$provider->method('resolveReferencePublic')->willReturn(new Reference($link));
		}

		$this->linkProvider = $this->createMock(LinkReferenceProvider::class);
		$this->linkProvider->method('matchReference')->willReturn(true);
		$this->linkProvider->method('getCachePrefix')->willReturnArgument(0);
		$this->linkProvider->method('getCacheKey')->willReturn(null);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->with('reference')->willReturn(new ArrayCache());

		$context = $this->createMock(RegistrationContext::class);
		$context->method('getReferenceProviders')->willReturn([
			new ServiceRegistration('first', 'FirstProvider'),
			new ServiceRegistration('second', 'SecondProvider'),
		]);
		$coordinator = $this->createMock(Coordinator::class);
		$coordinator->method('getRegistrationContext')->willReturn($context);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			['FirstProvider', $firstProvider],
			['SecondProvider', $secondProvider],
			[FileReferenceProvider::class, $fileProvider],
		]);

		$this->manager = new ReferenceManager(
			$this->linkProvider,
			$cacheFactory,
			$coordinator,
			$container,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IConfig::class),
			$this->createMock(IUserSession::class),
		);
	}

	public static function dataProvidersDoNotShareCacheEntries(): array {
		return [
			'app and file provider' => [self::FIRST_LINK, self::FILE_LINK, false],
			'two app providers, public' => [self::FIRST_LINK, self::SECOND_LINK, true],
		];
	}

	#[DataProvider('dataProvidersDoNotShareCacheEntries')]
	public function testProvidersDoNotShareCacheEntries(string $firstLink, string $secondLink, bool $public): void {
		$this->assertSame($firstLink, $this->manager->resolveReference($firstLink, $public)?->getId());

		$this->assertNull($this->manager->getReferenceFromCache($secondLink, $public));
		$this->assertSame($secondLink, $this->manager->resolveReference($secondLink, $public)?->getId());
		$this->assertSame($firstLink, $this->manager->getReferenceFromCache($firstLink, $public)?->getId());
	}

	public static function dataInvalidateCache(): array {
		return [
			'file provider, prefix' => [self::FILE_LINK, ['prefix'], false],
			'file provider, prefix and key' => [self::FILE_LINK, ['prefix', 'key'], false],
			'file provider, other prefix' => [self::FILE_LINK, ['other'], true],
			'file provider, other key' => [self::FILE_LINK, ['prefix', 'other'], true],
			'app provider, prefix' => [self::FIRST_LINK, ['prefix'], false],
			'app provider, prefix and key' => [self::FIRST_LINK, ['prefix', 'key'], false],
			'app provider, other key' => [self::FIRST_LINK, ['prefix', 'other'], true],
		];
	}

	#[DataProvider('dataInvalidateCache')]
	public function testInvalidateCache(string $link, array $arguments, bool $kept): void {
		$this->manager->resolveReference($link);

		$this->manager->invalidateCache(...$arguments);

		$this->assertSame($kept, $this->manager->getReferenceFromCache($link) !== null);
	}

	public function testReferenceWithoutKeyIsCachedByPrefix(): void {
		$this->linkProvider->expects($this->once())->method('resolveReference')->willReturn(new Reference(self::WEB_LINK));
		$this->manager->resolveReference(self::WEB_LINK);

		// The preview endpoint looks a link reference up by this key
		$this->assertSame(self::WEB_LINK, $this->manager->getReferenceByCacheKey(md5(self::WEB_LINK))?->getId());
	}
}
