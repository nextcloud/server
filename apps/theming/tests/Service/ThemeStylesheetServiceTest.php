<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Service;

use OCA\Theming\ITheme;
use OCA\Theming\Service\ThemesService;
use OCA\Theming\Service\ThemeStylesheetService;
use OCA\Theming\Themes\DefaultTheme;
use OCA\Theming\ThemingDefaults;
use OCA\Theming\Util;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ThemeStylesheetServiceTest extends TestCase {
	private const STATE = [
		'cacheBuster' => 'abc',
		'enforceTheme' => '',
		'userThemingDisabled' => false,
		'colorPrimary' => '#00679e',
		'colorBackground' => '#00679e',
		'backgroundImage' => '',
		'blurFilter' => 'none',
	];

	private ThemesService&MockObject $themesService;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->themesService = $this->createMock(ThemesService::class);
	}

	/**
	 * @param array<string, string|bool> $state
	 */
	private function getService(array $state = [], ?string $userId = 'user'): ThemeStylesheetService {
		$state = array_merge(self::STATE, $state);

		$defaultTheme = $this->createMock(DefaultTheme::class);
		$defaultTheme->method('getId')->willReturn('default');
		$defaultTheme->method('getBackgroundBlurFilter')->willReturn($state['blurFilter']);

		$themingDefaults = $this->createMock(ThemingDefaults::class);
		$themingDefaults->method('isUserThemingDisabled')->willReturn($state['userThemingDisabled']);
		$themingDefaults->method('getColorPrimary')->willReturn($state['colorPrimary']);
		$themingDefaults->method('getColorBackground')->willReturn($state['colorBackground']);

		$util = $this->createMock(Util::class);
		$util->method('getCacheBuster')->willReturn($state['cacheBuster']);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('enforce_theme', '')->willReturn($state['enforceTheme']);

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueString')->with('user', 'theming', 'background_image')->willReturn($state['backgroundImage']);

		$userSession = $this->createMock(IUserSession::class);
		if ($userId !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($userId);
			$userSession->method('getUser')->willReturn($user);
		}

		return new ThemeStylesheetService(
			$this->themesService,
			$defaultTheme,
			$themingDefaults,
			$util,
			$config,
			$userConfig,
			$userSession,
		);
	}

	private function createTheme(string $id = 'dark', ?string $colorScheme = null, int $type = ITheme::TYPE_THEME, string $mediaQuery = '', string $customCss = ''): ITheme&MockObject {
		$theme = $this->createMock(ITheme::class);
		$theme->method('getId')->willReturn($id);
		$theme->method('getType')->willReturn($type);
		$theme->method('getMediaQuery')->willReturn($mediaQuery);
		$theme->method('getCSSVariables')->willReturn(['--color-main-background' => '#000', '--font-face' => 'sans-serif']);
		$theme->method('getCustomCss')->willReturn($customCss);
		$theme->method('getMeta')->willReturn($colorScheme === null ? [] : [['name' => 'color-scheme', 'content' => $colorScheme]]);
		return $theme;
	}

	public function testThemeCssSetsColorScheme(): void {
		$css = $this->getService()->getThemeCss($this->createTheme(colorScheme: 'dark'), true);

		$this->assertMatchesRegularExpression('/^:root \{[^}]*color-scheme:dark;[^}]*\}/', $css);
	}

	public function testThemeCssSetsColorSchemeOnRootForScopedTheme(): void {
		$css = $this->getService()->getThemeCss($this->createTheme(colorScheme: 'dark'), false);

		$this->assertMatchesRegularExpression('/\[data-theme-dark\] \{[^}]*color-scheme:dark;[^}]*\}/', $css);
		$this->assertStringContainsString(':root:has(> body[data-theme-dark]) { color-scheme:dark; }', $css);
	}

	public function testThemeCssWithoutColorScheme(): void {
		$css = $this->getService()->getThemeCss($this->createTheme(), false);

		$this->assertStringNotContainsString('color-scheme', $css);
	}

	public function testThemeCssKeepsFontFaceOnRoot(): void {
		$css = $this->getService()->getThemeCss($this->createTheme(), true);

		$this->assertStringContainsString('--font-face:sans-serif;', $css);
	}

	public function testThemeCssOmitsFontFaceForScopedColorTheme(): void {
		$css = $this->getService()->getThemeCss($this->createTheme(), false);

		$this->assertStringNotContainsString('--font-face', $css);
	}

	public function testThemeCssKeepsFontFaceForScopedFontTheme(): void {
		$css = $this->getService()->getThemeCss($this->createTheme(type: ITheme::TYPE_FONT), false);

		$this->assertStringContainsString('--font-face:sans-serif;', $css);
	}

	public function testCombinedCss(): void {
		$fontFace = "@font-face { font-family: 'Example'; src: url('/font.otf'); }";
		$this->themesService->method('getThemes')->willReturn([
			'default' => $this->createTheme('default'),
			'dark' => $this->createTheme('dark', mediaQuery: '(prefers-color-scheme: dark)', customCss: '.action { opacity: 1; }'),
			'font' => $this->createTheme('font', type: ITheme::TYPE_FONT, customCss: $fontFace),
		]);

		$this->assertSame(implode("\n", [
			':root { --color-main-background:#000; --font-face:sans-serif;  } ',
			'@media (prefers-color-scheme: dark) { :root { --color-main-background:#000; --font-face:sans-serif;  } .action { opacity: 1; } }',
			' [data-theme-dark] { --color-main-background:#000;  .action { opacity: 1; } }',
			"$fontFace [data-theme-font] { --color-main-background:#000; --font-face:sans-serif;   }",
			'',
		]), $this->getService()->getCombinedCss());
	}

	public static function dataCombinedCssHashChanges(): array {
		return [
			[['cacheBuster' => 'def']],
			[['enforceTheme' => 'dark']],
			[['userThemingDisabled' => true]],
			[['colorPrimary' => '#ff0000']],
			[['colorBackground' => '#ff0000']],
			[['backgroundImage' => 'custom']],
			[['blurFilter' => 'blur(25px)']],
		];
	}

	#[DataProvider('dataCombinedCssHashChanges')]
	public function testCombinedCssHashChanges(array $state): void {
		$hash = $this->getService()->getCombinedCssHash();

		$this->assertSame($hash, $this->getService()->getCombinedCssHash());
		$this->assertNotSame($hash, $this->getService($state)->getCombinedCssHash());
	}

	public function testCombinedCssHashForGuest(): void {
		$this->assertNotSame('', $this->getService(userId: null)->getCombinedCssHash());
	}
}
