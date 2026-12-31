<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\Memcache\ArrayCache;
use OC\Route\Router;
use OC\URLGenerator;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Class UrlGeneratorTest
 *
 * @package Test
 */
class UrlGeneratorTest extends \Test\TestCase {
	private bool $originalRedirectUrlExists;
	private mixed $originalRedirectUrl;
	private string|false $originalFrontControllerActive;

	/** @var \PHPUnit\Framework\MockObject\MockObject|IConfig */
	private $config;
	/** @var \PHPUnit\Framework\MockObject\MockObject|IUserSession */
	private $userSession;
	/** @var \PHPUnit\Framework\MockObject\MockObject|ICacheFactory */
	private $cacheFactory;
	/** @var \PHPUnit\Framework\MockObject\MockObject|IRequest */
	private $request;
	/** @var \PHPUnit\Framework\MockObject\MockObject|Router */
	private $router;
	/** @var IURLGenerator */
	private $urlGenerator;
	/** @var string */
	private $originalWebRoot;
	private bool $originalCli;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->originalRedirectUrlExists = array_key_exists('redirect_url', $_REQUEST);
		$this->originalRedirectUrl = $_REQUEST['redirect_url'] ?? null;
		$this->originalFrontControllerActive = getenv('front_controller_active');

		$this->config = $this->createMock(IConfig::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->request = $this->createMock(IRequest::class);
		$this->router = $this->createMock(Router::class);
		$this->urlGenerator = new URLGenerator(
			$this->config,
			$this->userSession,
			$this->cacheFactory,
			$this->request,
			$this->router
		);
		$this->originalWebRoot = \OC::$WEBROOT;
		$this->originalCli = \OC::$CLI;
	}

	#[\Override]
	protected function tearDown(): void {
		\OC::$WEBROOT = $this->originalWebRoot;
		\OC::$CLI = $this->originalCli;
		if ($this->originalRedirectUrlExists) {
			$_REQUEST['redirect_url'] = $this->originalRedirectUrl;
		} else {
			unset($_REQUEST['redirect_url']);
		}
		if ($this->originalFrontControllerActive === false) {
			putenv('front_controller_active');
		} else {
			putenv('front_controller_active=' . $this->originalFrontControllerActive);
		}

		parent::tearDown();
	}

	private function mockBaseUrl() {
		$this->request->expects($this->once())
			->method('getServerProtocol')
			->willReturn('http');
		$this->request->expects($this->once())
			->method('getServerHost')
			->willReturn('localhost');
	}

	/**
	 * test linkTo URL construction
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('provideDocRootAppUrlParts')]
	public function testLinkToDocRoot($app, $file, $args, $expectedResult): void {
		\OC::$WEBROOT = '';
		$result = $this->urlGenerator->linkTo($app, $file, $args);
		$this->assertEquals($expectedResult, $result);
	}

	/**
	 * test linkTo URL construction in sub directory
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('provideSubDirAppUrlParts')]
	public function testLinkToSubDir($app, $file, $args, $expectedResult): void {
		\OC::$WEBROOT = '/nextcloud';
		$result = $this->urlGenerator->linkTo($app, $file, $args);
		$this->assertEquals($expectedResult, $result);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('provideRoutes')]
	public function testLinkToRouteAbsolute($route, $expected): void {
		$this->mockBaseUrl();
		\OC::$WEBROOT = '/nextcloud';
		$this->router->expects($this->once())
			->method('generate')
			->willReturnCallback(function ($routeName, $parameters) {
				if ($routeName === 'core.Preview.getPreview') {
					return '/index.php/core/preview.png';
				} elseif ($routeName === 'cloud_federation_api.requesthandlercontroller.addShare') {
					return '/index.php/ocm/shares';
				}
			});
		$result = $this->urlGenerator->linkToRouteAbsolute($route);
		$this->assertEquals($expected, $result);
	}

	public static function provideRoutes(): array {
		return [
			['core.Preview.getPreview', 'http://localhost/nextcloud/index.php/core/preview.png'],
			['cloud_federation_api.requesthandlercontroller.addShare', 'http://localhost/nextcloud/index.php/ocm/shares'],
		];
	}

	public static function provideDocRootAppUrlParts(): array {
		return [
			['testing', 'ajax/endpoint.php', [], '/index.php/apps/testing/ajax/endpoint.php'],
			['testing', 'ajax/endpoint.php', ['trut' => 'trat', 'dut' => 'dat'], '/index.php/apps/testing/ajax/endpoint.php?trut=trat&dut=dat'],
			['', 'index.php', ['trut' => 'trat', 'dut' => 'dat'], '/index.php?trut=trat&dut=dat'],
		];
	}

	public static function provideSubDirAppUrlParts(): array {
		return [
			['testing', 'ajax/endpoint.php', [], '/nextcloud/index.php/apps/testing/ajax/endpoint.php'],
			['testing', 'ajax/endpoint.php', ['trut' => 'trat', 'dut' => 'dat'], '/nextcloud/index.php/apps/testing/ajax/endpoint.php?trut=trat&dut=dat'],
			['', 'index.php', ['trut' => 'trat', 'dut' => 'dat'], '/nextcloud/index.php?trut=trat&dut=dat'],
		];
	}

	/**
	 * test absolute URL construction
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('provideDocRootURLs')]
	public function testGetAbsoluteURLDocRoot($url, $expectedResult): void {
		$this->mockBaseUrl();
		\OC::$WEBROOT = '';
		$result = $this->urlGenerator->getAbsoluteURL($url);
		$this->assertEquals($expectedResult, $result);
	}

	/**
	 * test absolute URL construction
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('provideSubDirURLs')]
	public function testGetAbsoluteURLSubDir($url, $expectedResult): void {
		$this->mockBaseUrl();
		\OC::$WEBROOT = '/nextcloud';
		$result = $this->urlGenerator->getAbsoluteURL($url);
		$this->assertEquals($expectedResult, $result);
	}

	public static function provideDocRootURLs(): array {
		return [
			['index.php', 'http://localhost/index.php'],
			['/index.php', 'http://localhost/index.php'],
			['/apps/index.php', 'http://localhost/apps/index.php'],
			['apps/index.php', 'http://localhost/apps/index.php'],
		];
	}

	public static function provideSubDirURLs(): array {
		return [
			['', 'http://localhost/nextcloud/'],
			['/', 'http://localhost/nextcloud/'],
			['index.php', 'http://localhost/nextcloud/index.php'],
			['/index.php', 'http://localhost/nextcloud/index.php'],
			['/apps/index.php', 'http://localhost/nextcloud/apps/index.php'],
			['apps/index.php', 'http://localhost/nextcloud/apps/index.php'],
			['/nextcloud/apps/index.php', 'http://localhost/nextcloud/apps/index.php'],
		];
	}

	public function testGetBaseUrl(): void {
		$this->mockBaseUrl();
		\OC::$WEBROOT = '/nextcloud';
		$actual = $this->urlGenerator->getBaseUrl();
		$expected = 'http://localhost/nextcloud';
		$this->assertEquals($expected, $actual);
	}

	public function testGetWebroot(): void {
		\OC::$WEBROOT = '/nextcloud';
		$actual = $this->urlGenerator->getWebroot();
		$this->assertEquals(\OC::$WEBROOT, $actual);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('provideOCSRoutes')]
	public function testLinkToOCSRouteAbsolute(string $route, bool $ignoreFrontController, string $expected): void {
		$this->mockBaseUrl();
		\OC::$WEBROOT = '/nextcloud';
		$this->router->expects($this->once())
			->method('generate')
			->willReturnCallback(function (string $routeName, array $parameters) use ($ignoreFrontController) {
				if ($routeName === 'ocs.core.OCS.getCapabilities') {
					if (!$ignoreFrontController) {
						return '/nextcloud/index.php/ocsapp/cloud/capabilities';
					}
					return '/nextcloud/ocsapp/cloud/capabilities';
				} elseif ($routeName === 'ocs.core.WhatsNew.dismiss') {
					if (!$ignoreFrontController) {
						return '/nextcloud/index.php/ocsapp/core/whatsnew';
					}
					return '/nextcloud/ocsapp/core/whatsnew';
				}
			});
		$result = $this->urlGenerator->linkToOCSRouteAbsolute($route);
		$this->assertEquals($expected, $result);
	}

	public static function provideOCSRoutes(): array {
		return [
			['core.OCS.getCapabilities', false, 'http://localhost/nextcloud/ocs/v2.php/cloud/capabilities'],
			['core.OCS.getCapabilities', true, 'http://localhost/nextcloud/ocs/v2.php/cloud/capabilities'],
			['core.WhatsNew.dismiss', false, 'http://localhost/nextcloud/ocs/v2.php/core/whatsnew'],
			['core.WhatsNew.dismiss', true, 'http://localhost/nextcloud/ocs/v2.php/core/whatsnew'],
		];
	}

	private function mockLinkToDefaultPageUrl(bool $ignoreFrontControllerConfig = false) {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('core', 'defaultpage')
			->willReturn('');

		$this->config->expects($this->once())
			->method('getSystemValueBool')
			->with('htaccess.IgnoreFrontController', $this->anything())
			->willReturn($ignoreFrontControllerConfig);
	}

	public function testLinkToDefaultPageUrlWithRedirectUrlWithoutFrontController(): void {
		$this->mockBaseUrl();

		$_REQUEST['redirect_url'] = 'myRedirectUrl.com';
		$this->assertSame('http://localhost' . \OC::$WEBROOT . '/myRedirectUrl.com', $this->urlGenerator->linkToDefaultPageUrl());
	}

	public function testLinkToDefaultPageUrlWithRedirectUrlRedirectBypassWithoutFrontController(): void {
		$this->mockBaseUrl();
		$this->mockLinkToDefaultPageUrl();
		putenv('front_controller_active=false');

		$_REQUEST['redirect_url'] = 'myRedirectUrl.com@foo.com:a';
		$this->assertSame('http://localhost' . \OC::$WEBROOT . '/index.php/apps/dashboard/', $this->urlGenerator->linkToDefaultPageUrl());
	}

	public function testLinkToDefaultPageUrlWithRedirectUrlRedirectBypassWithFrontController(): void {
		$this->mockBaseUrl();
		$this->mockLinkToDefaultPageUrl();
		putenv('front_controller_active=true');

		$_REQUEST['redirect_url'] = 'myRedirectUrl.com@foo.com:a';
		$this->assertSame('http://localhost' . \OC::$WEBROOT . '/apps/dashboard/', $this->urlGenerator->linkToDefaultPageUrl());
	}

	public function testLinkToDefaultPageUrlWithRedirectUrlWithIgnoreFrontController(): void {
		$this->mockBaseUrl();
		$this->mockLinkToDefaultPageUrl(true);
		putenv('front_controller_active=false');

		$_REQUEST['redirect_url'] = 'myRedirectUrl.com@foo.com:a';
		$this->assertSame('http://localhost' . \OC::$WEBROOT . '/apps/dashboard/', $this->urlGenerator->linkToDefaultPageUrl());
	}

	public static function imagePathProvider(): array {
		return [
			['core', 'favicon-mask.svg', \OC::$WEBROOT . '/core/img/favicon-mask.svg'],
			['files', 'folder.svg', \OC::$WEBROOT . '/apps/files/img/folder.svg'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('imagePathProvider')]
	public function testImagePath(string $appName, string $file, string $result): void {
		$this->assertSame($result, $this->urlGenerator->imagePath($appName, $file));
	}

	private function createGeneratorWithCache(ArrayCache $cache): URLGenerator {
		$this->request->method('getServerProtocol')->willReturn('http');
		$this->request->method('getServerHost')->willReturn('localhost');
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		return new URLGenerator($this->config, $this->userSession, $cacheFactory, $this->request, $this->router);
	}

	private function fillCache(ArrayCache $cache, array $paths): void {
		$cache->set('key', 'paths-1');
		$cache->set('paths-1', $paths);
	}

	public static function cacheReadsProvider(): array {
		return [
			'web request' => [false, 2],
			'console process' => [true, 4],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('cacheReadsProvider')]
	public function testImagePathsAreReadFromTheCacheOnce(bool $cli, int $expectedReads): void {
		\OC::$CLI = $cli;
		$cache = $this->getMockBuilder(ArrayCache::class)
			->onlyMethods(['get'])
			->getMock();
		$cache->expects($this->exactly($expectedReads))
			->method('get')
			->willReturnMap([
				['key', 'paths-1'],
				['paths-1', [
					'core-favicon-mask.svg' => '/cached/favicon-mask.svg',
					'files-folder.svg' => '/cached/folder.svg',
				]],
			]);
		$urlGenerator = $this->createGeneratorWithCache($cache);

		$this->assertSame('/cached/favicon-mask.svg', $urlGenerator->imagePath('core', 'favicon-mask.svg'));
		$this->assertSame('/cached/folder.svg', $urlGenerator->imagePath('files', 'folder.svg'));
		$this->assertSame('/cached/folder.svg', $urlGenerator->imagePath('files', 'folder.svg'));
	}

	public function testImagePathsAreSharedWithTheNextRequest(): void {
		$cache = new ArrayCache();
		$urlGenerator = $this->createGeneratorWithCache($cache);
		$favicon = $urlGenerator->imagePath('core', 'favicon-mask.svg');
		$folder = $urlGenerator->imagePath('files', 'folder.svg');

		$this->assertEquals([
			'core-favicon-mask.svg' => $favicon,
			'files-folder.svg' => $folder,
		], $cache->get($cache->get('key')));
	}

	public function testClearedImagePathsAreNotRestored(): void {
		\OC::$CLI = false;
		$cache = new ArrayCache();
		$this->fillCache($cache, ['core-favicon-mask.svg' => '/old-theme/favicon-mask.svg']);
		$urlGenerator = $this->createGeneratorWithCache($cache);
		$this->assertSame('/old-theme/favicon-mask.svg', $urlGenerator->imagePath('core', 'favicon-mask.svg'));

		// The theme changes while this request is still running
		$cache->clear();
		$urlGenerator->imagePath('files', 'folder.svg');

		$this->assertSame(
			\OC::$WEBROOT . '/core/img/favicon-mask.svg',
			$this->createGeneratorWithCache($cache)->imagePath('core', 'favicon-mask.svg'),
		);
	}

	public function testImagePathsClearedDuringAWriteAreNotRestored(): void {
		$cache = new class extends ArrayCache {
			public bool $clearBeforeNextWrite = false;

			#[\Override]
			public function set($key, $value, $ttl = 0) {
				if ($this->clearBeforeNextWrite) {
					$this->clearBeforeNextWrite = false;
					$this->clear();
				}
				return parent::set($key, $value, $ttl);
			}
		};
		$this->fillCache($cache, ['core-favicon-mask.svg' => '/old-theme/favicon-mask.svg']);

		$cache->clearBeforeNextWrite = true;
		$this->createGeneratorWithCache($cache)->imagePath('files', 'folder.svg');

		$this->assertSame(
			\OC::$WEBROOT . '/core/img/favicon-mask.svg',
			$this->createGeneratorWithCache($cache)->imagePath('core', 'favicon-mask.svg'),
		);
	}

	public function testLongRunningProcessNoticesClearedImagePaths(): void {
		\OC::$CLI = true;
		$cache = new ArrayCache();
		$this->fillCache($cache, ['core-favicon-mask.svg' => '/old-theme/favicon-mask.svg']);
		$urlGenerator = $this->createGeneratorWithCache($cache);
		$this->assertSame('/old-theme/favicon-mask.svg', $urlGenerator->imagePath('core', 'favicon-mask.svg'));

		$cache->clear();

		$this->assertSame(\OC::$WEBROOT . '/core/img/favicon-mask.svg', $urlGenerator->imagePath('core', 'favicon-mask.svg'));
	}

	public function testClearedImagePathsAreNotKeptWhenReadingTheNewOnesFails(): void {
		\OC::$CLI = true;
		$cache = new class extends ArrayCache {
			public bool $failNextPaths = false;

			#[\Override]
			public function get($key) {
				if ($this->failNextPaths && $key !== 'key') {
					$this->failNextPaths = false;
					throw new \RuntimeException('read error on connection');
				}
				return parent::get($key);
			}
		};
		$this->fillCache($cache, ['core-favicon-mask.svg' => '/old-theme/favicon-mask.svg']);
		$urlGenerator = $this->createGeneratorWithCache($cache);
		$this->assertSame('/old-theme/favicon-mask.svg', $urlGenerator->imagePath('core', 'favicon-mask.svg'));

		$cache->clear();
		$cache->failNextPaths = true;
		try {
			$urlGenerator->imagePath('core', 'favicon-mask.svg');
			$this->fail('Expected the exception of the cache');
		} catch (\RuntimeException $e) {
			$this->assertSame('read error on connection', $e->getMessage());
		}

		$this->assertSame(\OC::$WEBROOT . '/core/img/favicon-mask.svg', $urlGenerator->imagePath('core', 'favicon-mask.svg'));
	}

	public function testImagePathWhenTheCacheIsNotReachable(): void {
		$cache = $this->getMockBuilder(ArrayCache::class)
			->onlyMethods(['get'])
			->getMock();
		// Memcached returns false instead of null when the server does not answer
		$cache->method('get')->willReturn(false);
		$urlGenerator = $this->createGeneratorWithCache($cache);

		$this->assertSame(\OC::$WEBROOT . '/core/img/favicon-mask.svg', $urlGenerator->imagePath('core', 'favicon-mask.svg'));
	}

	public function testMissingImageIsNotRemembered(): void {
		$cache = new ArrayCache();
		$urlGenerator = $this->createGeneratorWithCache($cache);

		foreach ([1, 2] as $attempt) {
			try {
				$urlGenerator->imagePath('files', 'does-not-exist.svg');
				$this->fail('Expected an exception in attempt ' . $attempt);
			} catch (\RuntimeException $e) {
				$this->assertStringStartsWith('image not found: image:does-not-exist.svg', $e->getMessage());
			}
		}
		$this->assertNull($cache->get($cache->get('key')));

		$this->fillCache($cache, ['files-does-not-exist.svg' => '/added/later.svg']);
		$this->assertSame('/added/later.svg', $this->createGeneratorWithCache($cache)->imagePath('files', 'does-not-exist.svg'));
	}
}
