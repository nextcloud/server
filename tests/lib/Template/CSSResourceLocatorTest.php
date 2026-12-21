<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Template;

use OC\AppConfig;
use OC\Files\AppData\AppData;
use OC\Files\AppData\Factory;
use OC\Template\AssetsManifest;
use OC\Template\CSSResourceLocator;
use OCA\Theming\ThemingDefaults;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class CSSResourceLocatorTest extends \Test\TestCase {
	private IAppData&MockObject $appData;
	private IURLGenerator&MockObject $urlGenerator;
	private IConfig&MockObject $config;
	private ThemingDefaults&MockObject $themingDefaults;
	private ICacheFactory&MockObject $cacheFactory;
	private LoggerInterface&MockObject $logger;
	private ITimeFactory&MockObject $timeFactory;
	private AppConfig&MockObject $appConfig;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->appData = $this->createMock(AppData::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->config = $this->createMock(IConfig::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->themingDefaults = $this->createMock(ThemingDefaults::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->appConfig = $this->createMock(AppConfig::class);
	}

	private function cssResourceLocator() {
		/** @var Factory|\PHPUnit\Framework\MockObject\MockObject $factory */
		$factory = $this->createMock(Factory::class);
		$factory->method('get')->with('css')->willReturn($this->appData);
		return new CSSResourceLocator(
			$this->logger,
			$this->createMock(IConfig::class),
			Server::get(IAppManager::class),
			new AssetsManifest($this->cacheFactory, $this->config),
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
		// First create new apps path, and a symlink to it
		$apps_dirname = $this->randomString();
		$new_apps_path = sys_get_temp_dir() . '/' . $apps_dirname;
		$new_apps_path_symlink = $new_apps_path . '_link';
		mkdir($new_apps_path);
		symlink($apps_dirname, $new_apps_path_symlink);

		// Create an app within that path
		mkdir($new_apps_path . '/' . 'test_css_app');

		// Use the symlink as the app path
		\OC::$APPSROOTS[] = [
			'path' => $new_apps_path_symlink,
			'url' => '/css-apps-test',
			'writable' => false,
		];

		$locator = $this->cssResourceLocator();
		$locator->find(['test_css_app/test-file']);

		$resources = $locator->getResources();
		$this->assertCount(1, $resources);
		$resource = $resources[0];
		$this->assertCount(3, $resource);
		$root = $resource[0];
		$webRoot = $resource[1];
		$file = $resource[2];

		$expectedRoot = $new_apps_path . '/test_css_app';
		$expectedWebRoot = \OC::$WEBROOT . '/css-apps-test/test_css_app';
		$expectedFile = 'test-file.css';

		$this->assertEquals($expectedRoot, $root,
			'Ensure the app path symlink is resolved into the real path');
		$this->assertEquals($expectedWebRoot, $webRoot);
		$this->assertEquals($expectedFile, $file);

		array_pop(\OC::$APPSROOTS);
		unlink($new_apps_path_symlink);
		$this->rrmdir($new_apps_path);
	}

	private function manifestLocator(string $manifest = 'manifest.json', ?IConfig $config = null): CSSResourceLocator {
		$manifestPath = \OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest/' . $manifest;
		return new class($this->logger, $config ?? $this->createMock(IConfig::class), Server::get(IAppManager::class), new AssetsManifest($this->cacheFactory, $this->config), $manifestPath) extends CSSResourceLocator {
			public function __construct(
				$logger,
				$config,
				$appManager,
				$assetsManifest,
				private string $manifestPath,
			) {
				parent::__construct($logger, $config, $appManager, $assetsManifest);
			}

			#[\Override]
			protected function getAssetsManifestPath(): string {
				return $this->manifestPath;
			}
		};
	}

	private function resourceFiles(CSSResourceLocator $locator): array {
		return array_map(static fn (array $resource) => $resource[2], $locator->getResources());
	}

	public function testStyleOfManifestEntryResolvesClosureCss(): void {
		$locator = $this->manifestLocator();
		$locator->find(['app/css/main']);

		$this->assertSame(
			['dist/base.css', 'dist/shared.css', 'dist/lazy.css', 'dist/app-main.css'],
			$this->resourceFiles($locator),
		);
		$this->assertTrue($locator->isManifestCss(\OC::$SERVERROOT, 'dist/base.css'));
	}

	public function testScriptSlotEmitsEntryCssInPlace(): void {
		$first = \OC::$SERVERROOT . '/dist/testcssapp-first.css';
		$last = \OC::$SERVERROOT . '/dist/testcssapp-last.css';
		touch($first);
		touch($last);
		try {
			$locator = $this->manifestLocator();
			$locator->find(['testcssapp/css/first', 'app/js/main', 'testcssapp/css/last']);

			$this->assertSame(
				['dist/testcssapp-first.css', 'dist/base.css', 'dist/shared.css', 'dist/lazy.css', 'dist/app-main.css', 'dist/testcssapp-last.css'],
				$this->resourceFiles($locator),
			);
			$this->assertFalse($locator->isManifestCss(\OC::$SERVERROOT, 'dist/testcssapp-first.css'));
		} finally {
			unlink($first);
			unlink($last);
		}
	}

	public function testManifestCssIsAppendedOncePerPage(): void {
		$locator = $this->manifestLocator();
		$locator->find(['app/js/main', 'app/css/main', 'other/js/entry']);

		$this->assertSame(
			['dist/base.css', 'dist/shared.css', 'dist/lazy.css', 'dist/app-main.css', 'dist/other.css'],
			$this->resourceFiles($locator),
		);
	}

	public function testScriptSlotWithoutEntryAddsNothing(): void {
		$this->logger->expects($this->never())->method('error');

		$locator = $this->manifestLocator();
		$locator->find(['unknownapp/js/script']);

		$this->assertSame([], $locator->getResources());
	}

	public function testScriptSlotFallsBackToEntryCssWithoutManifest(): void {
		$distFile = \OC::$SERVERROOT . '/dist/testcssapp-test.css';
		touch($distFile);
		try {
			$locator = $this->manifestLocator('nope.json');
			// the style of the same entry resolves to the same file
			$locator->find(['testcssapp/js/test', 'testcssapp/css/test']);

			$this->assertSame(['dist/testcssapp-test.css'], $this->resourceFiles($locator));
			$this->assertFalse($locator->isManifestCss(\OC::$SERVERROOT, 'dist/testcssapp-test.css'));
		} finally {
			unlink($distFile);
		}
	}

	public function testThemeOverridesStyleOfScriptEntry(): void {
		$theme = 'test-theme-' . $this->randomString();
		$themeDir = \OC::$SERVERROOT . '/themes/' . $theme;
		mkdir($themeDir . '/app/css', 0777, true);
		mkdir($themeDir . '/unknownapp/css', 0777, true);
		touch($themeDir . '/app/css/main.css');
		touch($themeDir . '/unknownapp/css/script.css');
		try {
			$config = $this->createMock(IConfig::class);
			$config->method('getSystemValueString')->willReturnMap([['theme', '', $theme]]);

			$locator = $this->manifestLocator('manifest.json', $config);
			$locator->find(['app/js/main', 'app/css/main', 'unknownapp/js/script']);

			// the theme stylesheet of the entry is found once, a script without entry gets none
			$this->assertSame(
				['dist/base.css', 'dist/shared.css', 'dist/lazy.css', 'dist/app-main.css', 'themes/' . $theme . '/app/css/main.css'],
				$this->resourceFiles($locator),
			);
		} finally {
			$this->rrmdir($themeDir);
		}
	}

	private function appManifestLocator(): CSSResourceLocator {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->willReturnCallback(fn (string $app) => $app === 'myapp'
			? \OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest/apps/myapp'
			: throw new AppPathNotFoundException());
		$appManager->method('getAppWebPath')->willReturnCallback(fn (string $app) => $app === 'myapp'
			? '/custom_apps/myapp'
			: throw new AppPathNotFoundException());
		return new CSSResourceLocator(
			$this->logger,
			$this->createMock(IConfig::class),
			$appManager,
			new AssetsManifest($this->cacheFactory, $this->config),
		);
	}

	public function testScriptSlotOfAppEntryEmitsAppManifestCss(): void {
		$appPath = realpath(\OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest/apps/myapp');
		$locator = $this->appManifestLocator();
		$locator->find(['myapp/js/myapp-main', 'myapp/css/myapp-main']);

		// the style of the entry resolves to the same stylesheets, so they are only added once
		$this->assertSame([
			[$appPath, '/custom_apps/myapp', 'css/shared.chunk.css'],
			[$appPath, '/custom_apps/myapp', 'css/main.chunk.css'],
		], $locator->getResources());
		$this->assertTrue($locator->isManifestCss($appPath, 'css/main.chunk.css'));
	}

	public function testAppStyleWithoutManifestEntryIsLoadedFromAppDirectory(): void {
		$appPath = realpath(\OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest/apps/myapp');
		$locator = $this->appManifestLocator();
		$locator->find(['myapp/js/other', 'myapp/css/custom']);

		$this->assertSame([[$appPath, '/custom_apps/myapp', 'css/custom.css']], $locator->getResources());
		$this->assertFalse($locator->isManifestCss($appPath, 'css/custom.css'));
	}
}
