<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Template;

use OC\Template\AssetsManifest;
use OC\Template\JSCombiner;
use OC\Template\JSResourceLocator;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\Files\IAppData;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class JSResourceLocatorTest extends \Test\TestCase {
	private IAppData&MockObject $appData;
	private IURLGenerator&MockObject $urlGenerator;
	private IConfig&MockObject $config;
	private ICacheFactory&MockObject $cacheFactory;
	private LoggerInterface&MockObject $logger;
	private IAppManager&MockObject $appManager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->appData = $this->createMock(IAppData::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->config = $this->createMock(IConfig::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
	}

	private function jsResourceLocator(): JSResourceLocator {
		$jsCombiner = new JSCombiner(
			$this->appData,
			$this->urlGenerator,
			$this->cacheFactory,
			$this->config,
			$this->logger
		);
		$assetsManifest = new AssetsManifest($this->cacheFactory, $this->config);
		return new JSResourceLocator(
			$this->logger,
			$this->config,
			$jsCombiner,
			$this->appManager,
			$assetsManifest,
		);
	}

	private function rrmdir($directory) {
		$files = array_diff(scandir($directory), ['.','..']);
		foreach ($files as $file) {
			if (is_dir($directory . '/' . $file)) {
				$this->rrmdir($directory . '/' . $file);
			} else {
				unlink($directory . '/' . $file);
			}
		}
		return rmdir($directory);
	}

	private function randomString(): string {
		return sha1(random_bytes(10));
	}

	public function testFindWithAppPathSymlink(): void {
		$appName = 'test-js-app';

		// First create new apps path, and a symlink to it
		$apps_dirname = $this->randomString();
		$new_apps_path = sys_get_temp_dir() . '/' . $apps_dirname;
		$new_apps_path_symlink = $new_apps_path . '_link';
		$this->assertTrue((
			mkdir($new_apps_path) && symlink($apps_dirname, $new_apps_path_symlink)
		), 'Setup of apps path failed');

		// Create an app within that path
		$this->assertTrue((
			mkdir($new_apps_path . '/' . $appName) && touch($new_apps_path . '/' . $appName . '/' . 'test-file.js')
		), 'Setup of app within the new apps path failed');

		// Use the symlink as the app path
		$this->appManager->expects($this->once())
			->method('getAppPath')
			->with($appName)
			->willReturn("$new_apps_path_symlink/$appName");
		$this->appManager->expects($this->once())
			->method('getAppWebPath')
			->with($appName)
			->willReturn("/js-apps-test/$appName");

		// Run the tests
		$locator = $this->jsResourceLocator();
		$locator->find(["$appName/test-file"]);

		$resources = $locator->getResources();
		$this->assertCount(1, $resources);
		$resource = $resources[0];
		$this->assertCount(3, $resource);
		$root = $resource[0];
		$webRoot = $resource[1];
		$file = $resource[2];

		$expectedRoot = $new_apps_path;
		$expectedWebRoot = \OC::$WEBROOT . '/js-apps-test';
		$expectedFile = $appName . '/test-file.js';

		$this->assertEquals($expectedRoot, $root,
			'Ensure the app path symlink is resolved into the real path');
		$this->assertEquals($expectedWebRoot, $webRoot);
		$this->assertEquals($expectedFile, $file);

		unlink($new_apps_path_symlink);
		$this->rrmdir($new_apps_path);
	}

	public function testNotExistingTranslationHandledSilent(): void {
		$this->appManager->expects($this->once())
			->method('getAppPath')
			->with('core')
			->willThrowException(new AppPathNotFoundException());
		$this->appManager->expects($this->atMost(1))
			->method('getAppWebPath')
			->with('core')
			->willThrowException(new AppPathNotFoundException());
		// Assert logger is not called
		$this->logger->expects($this->never())
			->method('error');

		// Run the tests
		$locator = $this->jsResourceLocator();
		$locator->find(['core/l10n/en.js']);

		$resources = $locator->getResources();
		$this->assertCount(0, $resources);
	}

	public function testFindModuleJSWithFallback(): void {
		// First create new apps path, and a symlink to it
		$apps_dirname = $this->randomString();
		$new_apps_path = sys_get_temp_dir() . '/' . $apps_dirname;
		mkdir($new_apps_path);

		// Create an app within that path
		mkdir("$new_apps_path/test-js-app");
		touch("$new_apps_path/test-js-app/module.mjs");
		touch("$new_apps_path/test-js-app/both.mjs");
		touch("$new_apps_path/test-js-app/both.js");
		touch("$new_apps_path/test-js-app/plain.js");

		// Use the app path
		$this->appManager->expects($this->any())
			->method('getAppPath')
			->with('test-js-app')
			->willReturn("$new_apps_path/test-js-app");

		$locator = $this->jsResourceLocator();
		$locator->find(['test-js-app/module', 'test-js-app/both', 'test-js-app/plain']);

		$resources = $locator->getResources();
		$this->assertCount(3, $resources);

		$expectedWebRoot = \OC::$WEBROOT . '/js-apps-test/test-js-app';
		$expectedFiles = ['module.mjs', 'both.mjs', 'plain.js'];

		for ($idx = 0; $idx++; $idx < 3) {
			$this->assertEquals($expectedWebRoot, $resources[$idx][1]);
			$this->assertEquals($expectedFiles[$idx], $resources[$idx][2]);
		}

		$this->rrmdir($new_apps_path);
	}

	private function manifestLocator(string $fixture): JSResourceLocator {
		$this->appManager->method('getAppPath')->willThrowException(new AppPathNotFoundException());
		$this->appManager->method('getAppWebPath')->willThrowException(new AppPathNotFoundException());
		$this->cacheFactory->method('createLocal')->willReturn($this->createMock(ICache::class));

		$jsCombiner = $this->createMock(JSCombiner::class);
		$assetsManifest = new AssetsManifest($this->cacheFactory, $this->config);
		$fixturePath = \OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest/' . $fixture;

		return new class($this->logger, $this->config, $jsCombiner, $this->appManager, $assetsManifest, $fixturePath, ) extends JSResourceLocator {
			public function __construct(
				$logger,
				$config,
				$jsCombiner,
				$appManager,
				$assetsManifest,
				private string $fixturePath,
			) {
				parent::__construct($logger, $config, $jsCombiner, $appManager, $assetsManifest);
			}

			#[\Override]
			protected function getAssetsManifestPath(): string {
				return $this->fixturePath;
			}
		};
	}

	public function testFindDistEntryViaManifest(): void {
		$locator = $this->manifestLocator('manifest.json');
		$locator->find(['app/js/main']);

		$resources = $locator->getResources();
		$this->assertCount(1, $resources);
		$this->assertSame('dist/app-main.mjs', $resources[0][2]);

		// the first-level imports of the entry, not the transitively imported base chunk
		$this->assertSame([\OC::$WEBROOT . '/dist/shared-abc.chunk.mjs', \OC::$WEBROOT . '/dist/lazy-def.chunk.mjs'], $locator->getManifestPreloads());
	}

	public function testImportedEntryIsPreloadedUnlessItIsAPageScript(): void {
		$locator = $this->manifestLocator('hoisted.json');
		$locator->find(['app/js/main']);
		$this->assertSame(
			[\OC::$WEBROOT . '/dist/component-abc.chunk.mjs', \OC::$WEBROOT . '/dist/library-def.chunk.mjs', \OC::$WEBROOT . '/dist/lib-entry.mjs'],
			$locator->getManifestPreloads(),
		);

		// as a page script it is loaded by its own script tag
		$locator = $this->manifestLocator('hoisted.json');
		$locator->find(['app/js/main', 'lib/js/entry']);
		$this->assertSame(
			[\OC::$WEBROOT . '/dist/component-abc.chunk.mjs', \OC::$WEBROOT . '/dist/library-def.chunk.mjs'],
			$locator->getManifestPreloads(),
		);
	}

	public function testFindDistEntryFallsBackToProbesWithoutManifest(): void {
		$this->appManager->method('getAppPath')->willThrowException(new AppPathNotFoundException());
		$this->appManager->method('getAppWebPath')->willThrowException(new AppPathNotFoundException());

		$jsCombiner = $this->createMock(JSCombiner::class);
		$assetsManifest = new AssetsManifest($this->cacheFactory, $this->config);
		$this->cacheFactory->method('createLocal')->willReturn($this->createMock(ICache::class));

		$locator = new class($this->logger, $this->config, $jsCombiner, $this->appManager, $assetsManifest, ) extends JSResourceLocator {
			#[\Override]
			protected function getAssetsManifestPath(): string {
				return \OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest/nope.json';
			}
		};

		// no manifest entry: the regular dist file probes still apply as fallback
		$locator->find(['app/js/main']);
		$resources = $locator->getResources();
		$this->assertCount(1, $resources);
		$this->assertSame('dist/core-main.mjs', $resources[0][2]);
		$this->assertSame([], $locator->getManifestPreloads());
	}

	public function testFindAppEntryViaAppManifest(): void {
		$appsPath = realpath(\OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest/apps');
		$this->appManager->method('getAppPath')->with('myapp')->willReturn($appsPath . '/myapp');
		$this->appManager->method('getAppWebPath')->with('myapp')->willReturn('/custom_apps/myapp');
		$this->cacheFactory->method('createLocal')->willReturn($this->createMock(ICache::class));

		$locator = new JSResourceLocator(
			$this->logger,
			$this->config,
			$this->createMock(JSCombiner::class),
			$this->appManager,
			new AssetsManifest($this->cacheFactory, $this->config),
		);
		$locator->find(['myapp/js/myapp-main']);

		$this->assertSame([[$appsPath, '/custom_apps', 'myapp/js/myapp-main.mjs']], $locator->getResources());
		$this->assertSame(['/custom_apps/myapp/js/shared-abc.chunk.mjs'], $locator->getManifestPreloads());
	}
}
