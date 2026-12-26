<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Service;

use OCA\Theming\AppInfo\Application;
use OCA\Theming\ImageManager;
use OCA\Theming\ITheme;
use OCA\Theming\Service\ThemesService;
use OCA\Theming\Themes\DefaultTheme;
use OCA\Theming\Themes\DyslexiaFont;
use OCA\Theming\Themes\ReducedMotion;
use OCA\Theming\ThemingDefaults;
use OCA\Theming\Util;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ThemesServiceTest extends TestCase {
	private IUserSession&MockObject $userSession;
	private IConfig&MockObject $config;
	private IUserConfig&MockObject $userConfig;
	private LoggerInterface&MockObject $logger;

	private ThemingDefaults&MockObject $themingDefaults;
	private ThemesService $themesService;

	/** @var ITheme[] */
	private array $themes;

	protected function setUp(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->config = $this->createMock(IConfig::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->themingDefaults = $this->createMock(ThemingDefaults::class);

		$this->themingDefaults->expects($this->any())
			->method('getColorPrimary')
			->willReturn('#0082c9');

		$this->themingDefaults->expects($this->any())
			->method('getDefaultColorPrimary')
			->willReturn('#0082c9');

		$this->initThemes();

		$this->themesService = new ThemesService(
			$this->userSession,
			$this->config,
			$this->userConfig,
			$this->logger,
			$this->themes['default'],
			$this->themes['opendyslexic'],
			$this->themes['reduced-motion'],
		);

		parent::setUp();
	}

	public function testGetThemes(): void {
		$expected = [
			'default',
			'opendyslexic',
			'reduced-motion',
		];
		$this->assertEquals($expected, array_keys($this->themesService->getThemes()));
	}

	public function testGetThemesEnforced(): void {
		$this->config->expects($this->once())
			->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn('opendyslexic');
		$this->logger->expects($this->never())
			->method('error');

		$expected = [
			'default',
			'opendyslexic',
		];

		$this->assertEquals($expected, array_keys($this->themesService->getThemes()));
	}

	public function testGetThemesEnforcedInvalid(): void {
		$this->config->expects($this->once())
			->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn('invalid');
		$this->logger->expects($this->never())
			->method('error');

		$expected = [
			'default',
		];

		$this->assertEquals($expected, array_keys($this->themesService->getThemes()));
	}

	public static function dataTestEnableTheme(): array {
		return [
			['default', ['default'], ['default']],
			['opendyslexic', ['default'], ['default', 'opendyslexic']],
			['opendyslexic', ['opendyslexic'], ['opendyslexic']],
			['reduced-motion', ['opendyslexic'], ['opendyslexic', 'reduced-motion']],
		];
	}

	/**
	 *
	 * @param string[] $enabledThemes
	 * @param string[] $expectedEnabled
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestEnableTheme')]
	public function testEnableTheme(string $toEnable, array $enabledThemes, array $expectedEnabled): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->expects($this->once())
			->method('getUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', '["default"]')
			->willReturn(json_encode($enabledThemes));

		$this->assertEquals($expectedEnabled, $this->themesService->enableTheme($this->themes[$toEnable]));
	}

	/**
	 * Leftover color theme IDs from before the appearance split must not crash enabling a font.
	 */
	public function testEnableThemeIgnoresUnknownLegacyIds(): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->expects($this->once())
			->method('getUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', '["default"]')
			->willReturn('["dark"]');
		$this->config->expects($this->once())
			->method('setUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', '["opendyslexic"]');

		$this->assertSame(['opendyslexic'], $this->themesService->enableTheme($this->themes['opendyslexic']));
	}

	public static function dataTestDisableTheme(): array {
		return [
			['opendyslexic', ['default'], ['default']],
			['opendyslexic', ['opendyslexic'], []],
			['reduced-motion', ['opendyslexic', 'reduced-motion'], ['opendyslexic']],
			['default', ['opendyslexic'], ['opendyslexic']],
		];
	}

	/**
	 *
	 * @param string[] $enabledThemes
	 * @param string[] $expectedEnabled
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestDisableTheme')]
	public function testDisableTheme(string $toDisable, array $enabledThemes, array $expectedEnabled): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->expects($this->once())
			->method('getUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', '["default"]')
			->willReturn(json_encode($enabledThemes));

		$this->assertEquals($expectedEnabled, $this->themesService->disableTheme($this->themes[$toDisable]));
	}

	public static function dataTestIsEnabled(): array {
		return [
			['opendyslexic', [], false],
			['opendyslexic', ['opendyslexic'], true],
			['default', ['default', 'opendyslexic'], true],
			['reduced-motion', ['opendyslexic'], false],
		];
	}

	/**
	 * @param string[] $enabledThemes
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsEnabled')]
	public function testIsEnabled(string $themeId, array $enabledThemes, bool $expected): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->expects($this->once())
			->method('getUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', '["default"]')
			->willReturn(json_encode($enabledThemes));

		$this->assertEquals($expected, $this->themesService->isEnabled($this->themes[$themeId]));
	}

	public function testGetEnabledThemes(): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->expects($this->once())
			->method('getUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', '["default"]')
			->willReturn(json_encode(['default']));
		$this->config->expects($this->once())
			->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn('');

		$this->assertEquals(['default'], $this->themesService->getEnabledThemes());
	}

	public function testGetEnabledThemesEnforced(): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->expects($this->once())
			->method('getUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', '["default"]')
			->willReturn(json_encode([]));
		$this->config->expects($this->once())
			->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn('opendyslexic');

		$this->assertEquals(['opendyslexic'], $this->themesService->getEnabledThemes());
	}

	public static function dataEnforcedAppearance(): array {
		return [
			['light', 'light', false, 'light'],
			['dark', 'dark', false, 'dark'],
			['light-highcontrast', 'light', true, 'light-highcontrast'],
			['dark-highcontrast', 'dark', true, 'dark-highcontrast'],
			['highcontrast', 'default', true, 'highcontrast'],
		];
	}

	/**
	 * An enforced appearance wins over the user preferences and belongs to the default theme.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEnforcedAppearance')]
	public function testEnforcedAppearance(string $enforced, string $colorSchema, bool $highContrast, string $attribute): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user');
		$this->userSession->method('getUser')->willReturn($user);

		$this->config->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn($enforced);
		$this->config->method('getUserValue')
			->willReturnMap([
				['user', Application::APP_ID, 'enabled-themes', '["default"]', '["default","opendyslexic"]'],
			]);
		$this->userConfig->method('getValueString')
			->willReturnMap([
				['user', Application::APP_ID, 'color_schema', 'default', $colorSchema === 'dark' ? 'light' : 'dark'],
				['user', Application::APP_ID, 'high_contrast', 'no', $highContrast ? 'no' : 'yes'],
			]);
		$this->logger->expects($this->never())->method('error');

		$this->assertSame($colorSchema, $this->themesService->getColorSchema());
		$this->assertSame($highContrast, $this->themesService->isHighContrast());
		$this->assertSame(['data-theme-' . $attribute], $this->themesService->getAppearanceAttributes());
		$this->assertSame(['default'], array_keys($this->themesService->getThemes()));
		$this->assertSame(['default', 'opendyslexic'], $this->themesService->getEnabledThemes());
		$this->assertSame([$attribute, 'opendyslexic'], $this->themesService->getThemeAttributeIds());
	}

	/**
	 * Guests have no preferences, but still get the enforced appearance.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEnforcedAppearance')]
	public function testEnforcedAppearanceWithoutUser(string $enforced, string $colorSchema, bool $highContrast, string $attribute): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->config->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn($enforced);
		$this->config->expects($this->never())->method('getUserValue');
		$this->userConfig->expects($this->never())->method('getValueString');

		$this->assertSame($colorSchema, $this->themesService->getColorSchema());
		$this->assertSame($highContrast, $this->themesService->isHighContrast());
		$this->assertSame([$attribute], $this->themesService->getThemeAttributeIds());
	}

	public static function dataTestSetEnabledThemes(): array {
		return [
			[[], []],
			[['light'], ['light']],
			[['dark'], ['dark']],
			[['dark', 'dark', 'opendyslexic'], ['dark', 'opendyslexic']],
		];
	}

	/**
	 *
	 * @param string[] $enabledThemes
	 * @param string[] $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestSetEnabledThemes')]
	public function testSetEnabledThemes(array $enabledThemes, array $expected): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->expects($this->once())
			->method('setUserValue')
			->with('user', Application::APP_ID, 'enabled-themes', json_encode($expected));

		$this->invokePrivate($this->themesService, 'setEnabledThemes', [$enabledThemes]);
	}

	public static function dataGetAppearanceAttributes(): array {
		return [
			['default', 'no', ['data-theme-default']],
			['light', 'no', ['data-theme-light']],
			['dark', 'no', ['data-theme-dark']],
			['default', 'yes', ['data-theme-highcontrast']],
			['light', 'yes', ['data-theme-light-highcontrast']],
			['dark', 'yes', ['data-theme-dark-highcontrast']],
			['system', 'no', ['data-theme-default']],
			['dark', '', ['data-theme-dark']],
		];
	}

	/**
	 * @param list<string> $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataGetAppearanceAttributes')]
	public function testGetAppearanceAttributes(string $colorSchema, string $highContrast, array $expected): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->userConfig->method('getValueString')
			->willReturnMap([
				['user', Application::APP_ID, 'color_schema', 'default', $colorSchema],
				['user', Application::APP_ID, 'high_contrast', 'no', $highContrast],
			]);

		$this->assertSame($expected, $this->themesService->getAppearanceAttributes());
	}

	public static function dataGetThemeAttributeIds(): array {
		return [
			['["default"]', 'default', 'no', ['default']],
			['["default"]', 'dark', 'no', ['dark']],
			['["default"]', 'light', 'yes', ['light-highcontrast']],
			['["default","opendyslexic"]', 'dark', 'yes', ['dark-highcontrast', 'opendyslexic']],
			['["default","reduced-motion"]', 'default', 'yes', ['highcontrast', 'reduced-motion']],
		];
	}

	/**
	 * @param list<string> $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataGetThemeAttributeIds')]
	public function testGetThemeAttributeIds(string $enabledThemes, string $colorSchema, string $highContrast, array $expected): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');

		$this->config->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn('');
		$this->config->method('getUserValue')
			->willReturnMap([
				['user', Application::APP_ID, 'enabled-themes', '["default"]', $enabledThemes],
			]);
		$this->userConfig->method('getValueString')
			->willReturnMap([
				['user', Application::APP_ID, 'color_schema', 'default', $colorSchema],
				['user', Application::APP_ID, 'high_contrast', 'no', $highContrast],
			]);

		$this->assertSame($expected, $this->themesService->getThemeAttributeIds());
	}

	public function testGetThemeAttributeIdsWithoutUser(): void {
		$this->userSession->expects($this->any())
			->method('getUser')
			->willReturn(null);
		$this->config->method('getSystemValueString')
			->with('enforce_theme', '')
			->willReturn('');

		$this->assertSame([], $this->themesService->getThemeAttributeIds());
	}

	public function testGetAppearanceAttributesWithoutUser(): void {
		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn(null);
		$this->config->expects($this->never())
			->method('getUserValue');
		$this->userConfig->expects($this->never())
			->method('getValueString');

		$this->assertSame([], $this->themesService->getAppearanceAttributes());
	}

	private function initThemes() {
		$util = $this->createMock(Util::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$imageManager = $this->createMock(ImageManager::class);
		$l10n = $this->createMock(IL10N::class);
		$appManager = $this->createMock(IAppManager::class);

		$this->themes = [
			'default' => new DefaultTheme(
				$util,
				$this->themingDefaults,
				$this->userSession,
				$urlGenerator,
				$imageManager,
				$this->config,
				$l10n,
				$appManager,
				null,
			),
			'opendyslexic' => new DyslexiaFont(
				$l10n,
				$urlGenerator,
			),
			'reduced-motion' => new ReducedMotion($l10n),
		];
	}
}
