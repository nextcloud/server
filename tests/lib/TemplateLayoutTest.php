<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\App\AppStore\AppStoreLinkVisibility;
use OC\Icons\IconManager;
use OC\InitialStateService;
use OC\TemplateLayout;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\ServerVersion;
use OCP\Template\ITemplate;
use OCP\Template\ITemplateManager;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;

class TemplateLayoutTest extends \Test\TestCase {
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private IAppManager&MockObject $appManager;
	private InitialStateService&MockObject $initialState;
	private INavigationManager&MockObject $navigationManager;
	private ITemplateManager&MockObject $templateManager;
	private ServerVersion&MockObject $serverVersion;
	private IRequest&MockObject $request;
	private IconManager&MockObject $iconManager;

	private TemplateLayout $templateLayout;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->initialState = $this->createMock(InitialStateService::class);
		$this->navigationManager = $this->createMock(INavigationManager::class);
		$this->templateManager = $this->createMock(ITemplateManager::class);
		$this->serverVersion = $this->createMock(ServerVersion::class);
		$this->request = $this->createMock(IRequest::class);
		$this->iconManager = $this->createMock(IconManager::class);
	}

	#[\Override]
	protected function tearDown(): void {
		\OC_Util::$styles = [];
		self::invokePrivate(Util::class, 'scripts', [[]]);
		parent::tearDown();
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataVersionHash')]
	public function testVersionHash(
		string $path,
		string $file,
		bool $installed,
		bool $debug,
		string $expected,
	): void {
		$this->appManager->expects(self::any())
			->method('getAppVersion')
			->willReturnCallback(fn ($appId) => match ($appId) {
				'shipped' => 'shipped_1',
				'other' => 'other_2',
				default => "$appId",
			});
		$this->appManager->expects(self::any())
			->method('isShipped')
			->willReturnCallback(fn (string $app) => $app === 'shipped');

		$this->config->expects(self::atLeastOnce())
			->method('getSystemValueBool')
			->willReturnMap([
				['installed', $installed],
				['debug', $debug],
			]);
		$this->config->expects(self::any())
			->method('getAppValue')
			->with('theming', 'cachebuster', '0')
			->willReturn('42');

		$this->request->method('getPathInfo')
			->willReturn('/' . $path);

		$this->templateLayout = $this->createTemplateLayout();

		$layout = $this->templateLayout->getPageTemplate(TemplateResponse::RENDER_AS_ERROR, '');

		self::invokePrivate($this->templateLayout, 'versionHash', ['version_hash']);

		$hash = self::invokePrivate($this->templateLayout, 'getVersionHashSuffix', [$path, $file]);
		self::assertEquals($expected, $hash);
	}

	public static function dataProvidesIcons(): array {
		return [
			'sprite' => [['close', 'star'], '/core/img/icons.svg?v=abc#i-close'],
			'empty sprite' => [[], null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataProvidesIcons')]
	public function testProvidesIcons(array $spriteIcons, ?string $expectedSpriteHref): void {
		$icons = [
			'iconUrl' => '/core/img/icons/{name}.svg?v=abc',
			'spriteUrl' => '/core/img/icons.svg?v=abc',
			'spriteIcons' => $spriteIcons,
		];
		$this->iconManager->method('getInitialState')
			->willReturn($icons);

		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $app, string $key, mixed $data) use (&$provided): void {
				$provided[$app . '/' . $key] = $data;
			});

		$assigned = [];
		$page = $this->createMock(ITemplate::class);
		$page->method('assign')
			->willReturnCallback(function (string $key, mixed $value) use (&$assigned): void {
				$assigned[$key] = $value;
			});
		$this->templateManager->method('getTemplate')
			->willReturn($page);

		$this->createTemplateLayout()->getPageTemplate(TemplateResponse::RENDER_AS_ERROR, '');

		self::assertSame($icons, $provided['core/icons'] ?? null);
		self::assertArrayHasKey('iconSpriteHref', $assigned);
		self::assertSame($expectedSpriteHref, $assigned['iconSpriteHref']);
	}

	private function createTemplateLayout(): TemplateLayout {
		return new TemplateLayout(
			$this->config,
			$this->appConfig,
			$this->appManager,
			$this->initialState,
			$this->navigationManager,
			$this->templateManager,
			$this->serverVersion,
			$this->request,
			$this->iconManager,
		);
	}

	public static function dataVersionHash() {
		return [
			'no hash if in debug mode' => ['apps/shipped', 'style.css', true, true, ''],
			'only version hash if not installed' => ['apps/shipped', 'style.css', false, false, '?v=version_hash'],
			'version hash with cache buster if neither path nor file provided' => ['', '', true, false, '?v=version_hash-42'],
			'app version hash if external app' => ['apps/other', 'app.css', true, false, '?v=' . substr(md5('other_2'), 0, 8) . '-42'],
			'app version and version hash if shipped app' => ['apps/shipped', 'style.css', true, false, '?v=' . substr(md5('shipped_1-version_hash'), 0, 8) . '-42'],
			'prefer path over file' => ['apps/shipped', 'other/app.css', true, false, '?v=' . substr(md5('shipped_1-version_hash'), 0, 8) . '-42'],
		];
	}

	public static function dataUserLayoutLoadsUnifiedSearch(): array {
		return [
			'default configuration' => [[]],
			'non-accessible features disabled' => [['enable_non-accessible_features' => false]],
			'removed legacy switch still set' => [['unified_search.enabled' => true]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataUserLayoutLoadsUnifiedSearch')]
	public function testUserLayoutLoadsUnifiedSearch(array $systemConfig): void {
		\OC_Util::$styles = [];
		self::invokePrivate(Util::class, 'scripts', [[]]);

		$this->overwriteService(AppStoreLinkVisibility::class, $this->createMock(AppStoreLinkVisibility::class));
		$this->overwriteService(IUserSession::class, $this->createMock(IUserSession::class));

		$this->config->method('getSystemValueBool')
			->willReturnCallback(fn (string $key, bool $default) => $systemConfig[$key] ?? ($key === 'installed' ? false : $default));
		$this->config->method('getSystemValueString')
			->willReturnArgument(1);
		$this->request->method('getPathInfo')
			->willReturn('/apps/files/');
		$this->navigationManager->method('getAll')
			->willReturn([]);
		$this->templateManager->method('getTemplate')
			->willReturn($this->createMock(ITemplate::class));

		$this->createTemplateLayout()->getPageTemplate(TemplateResponse::RENDER_AS_USER, '');

		$scripts = Util::getScripts();
		self::assertContains('core/js/unified-search', $scripts);
		self::assertNotContains('core/js/legacy-unified-search', $scripts);
		// the entry's stylesheets are emitted at the style slot of its script
		self::assertContains('core/js/unified-search', \OC_Util::$styles);
		self::assertNotContains('core/css/unified-search', \OC_Util::$styles);
		self::assertNotContains('core/css/legacy-unified-search', \OC_Util::$styles);
	}

	public static function dataUserLayoutProvidesHasCustomAppOrder(): array {
		return [
			'no saved order' => ['[]', false],
			'custom order' => ['{"files":{"order":0,"app":"files"}}', true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataUserLayoutProvidesHasCustomAppOrder')]
	public function testUserLayoutProvidesHasCustomAppOrder(string $appOrder, bool $expected): void {
		\OC_Util::$styles = [];
		self::invokePrivate(Util::class, 'scripts', [[]]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getDisplayName')->willReturn('Alice');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$this->overwriteService(AppStoreLinkVisibility::class, $this->createMock(AppStoreLinkVisibility::class));
		$this->overwriteService(IUserSession::class, $userSession);

		$this->config->method('getSystemValueBool')
			->willReturnCallback(fn (string $key, bool $default) => $key === 'installed' ? false : $default);
		$this->config->method('getSystemValueString')
			->willReturnArgument(1);
		$this->config->method('getUserValue')
			->willReturnCallback(fn (string $uid, string $app, string $key, mixed $default) => $key === 'apporder' ? $appOrder : $default);
		$this->request->method('getPathInfo')
			->willReturn('/apps/files/');
		$this->navigationManager->method('getAll')
			->willReturn([]);
		$this->templateManager->method('getTemplate')
			->willReturn($this->createMock(ITemplate::class));

		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $app, string $key, mixed $data) use (&$provided): void {
				$provided[$app . '/' . $key] = $data;
			});

		$this->createTemplateLayout()->getPageTemplate(TemplateResponse::RENDER_AS_USER, '');

		self::assertSame($expected, $provided['core/hasCustomAppOrder'] ?? null);
	}
}
