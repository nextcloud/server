<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Themes;

use OCA\Theming\ImageManager;
use OCA\Theming\ITheme;
use OCA\Theming\Themes\DefaultTheme;
use OCA\Theming\ThemingDefaults;
use OCA\Theming\Util;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Test\TestCase;

class DefaultThemeTest extends TestCase {
	private DefaultTheme $theme;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n
			->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});

		$this->theme = new DefaultTheme(
			$this->createMock(Util::class),
			$this->createMock(ThemingDefaults::class),
			$this->createMock(IUserSession::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(ImageManager::class),
			$this->createMock(IConfig::class),
			$l10n,
			$this->createMock(IAppManager::class),
			null,
		);

		parent::setUp();
	}

	public function testGetId(): void {
		$this->assertEquals('default', $this->theme->getId());
	}

	public function testGetType(): void {
		$this->assertEquals(ITheme::TYPE_THEME, $this->theme->getType());
	}

	public function testGetTitle(): void {
		$this->assertEquals('System default theme', $this->theme->getTitle());
	}

	public function testGetEnableLabel(): void {
		$this->assertEquals('Enable the system default', $this->theme->getEnableLabel());
	}

	public function testGetDescription(): void {
		$this->assertEquals('Using the default system appearance.', $this->theme->getDescription());
	}

	public function testGetMediaQuery(): void {
		$this->assertEquals('', $this->theme->getMediaQuery());
	}

	/**
	 * @param list<string> $markers
	 */
	private function assertInOrder(string $css, array $markers): void {
		$position = -1;
		foreach ($markers as $marker) {
			$found = strpos($css, $marker);
			$this->assertNotFalse($found, 'Missing ' . $marker);
			$this->assertGreaterThan($position, $found, $marker . ' is out of order');
			$position = $found;
		}
	}

	/**
	 * Plain: :root, then the system preference media queries.
	 * Only the base :root rule sets the animation durations.
	 * Pinned appearances live in the scoped sheet.
	 */
	public function testPlainStylesheet(): void {
		$css = $this->theme->getStylesheet(true);

		$this->assertInOrder($css, [
			':root {',
			'@media (prefers-color-scheme: light)',
			'@media (prefers-color-scheme: dark) {',
			'@media (prefers-contrast: more)',
			'@media (prefers-color-scheme: dark) and (prefers-contrast: more)',
		]);
		$this->assertMatchesRegularExpression('/^:root \{[^}]*--font-face:/', $css);
		$this->assertMatchesRegularExpression('/^:root \{[^}]*--animation-quick:100ms;[^}]*--animation-slow:200ms;/', $css);
		$this->assertSame(1, substr_count($css, '--animation-quick'));
		$this->assertSame(1, substr_count($css, '--animation-slow'));
		$this->assertDoesNotMatchRegularExpression('/\[data-theme-/', $css);

		$contrast = $this->mediaQueryBlock($css, '@media (prefers-contrast: more)');
		$dark = $this->mediaQueryBlock($css, '@media (prefers-color-scheme: dark) {');
		$darkContrast = $this->mediaQueryBlock($css, '@media (prefers-color-scheme: dark) and (prefers-contrast: more)');

		$this->assertMatchesRegularExpression('/:root \{[^}]*--color-main-text:#000000;/', $contrast);
		$this->assertMatchesRegularExpression('/:root \{[^}]*--color-main-background:#ffffff;/', $contrast);
		$this->assertDoesNotMatchRegularExpression('/\[data-theme-/', $contrast);

		$this->assertMatchesRegularExpression('/:root \{[^}]*--color-main-background:#171717;/', $dark);
		$this->assertDoesNotMatchRegularExpression('/\[data-theme-/', $dark);

		$this->assertMatchesRegularExpression('/:root \{[^}]*--color-main-text:#ffffff;/', $darkContrast);
		$this->assertMatchesRegularExpression('/:root \{[^}]*--color-main-background:#000000;/', $darkContrast);
		$this->assertDoesNotMatchRegularExpression('/\[data-theme-/', $darkContrast);
	}

	/**
	 * Not plain: data-theme-* rules for pinned appearances, plus media queries
	 * that upgrade pinned light and dark to high contrast and follow the OS
	 * scheme when high contrast is pinned with the system appearance.
	 * None of them set the font face or the animation durations.
	 */
	public function testScopedStylesheet(): void {
		$css = $this->theme->getStylesheet(false);

		$this->assertInOrder($css, [
			'[data-theme-light] {',
			'[data-theme-dark] {',
			'[data-theme-light-highcontrast] {',
			'[data-theme-dark-highcontrast] {',
			'[data-theme-highcontrast] {',
		]);
		$this->assertDoesNotMatchRegularExpression('/(^|\})\s*:root \{/', $css);
		$this->assertStringNotContainsString('--font-face', $css);
		$this->assertStringNotContainsString('--animation-quick', $css);
		$this->assertStringNotContainsString('--animation-slow', $css);

		$this->assertMatchesRegularExpression('/\[data-theme-light\] \{[^}]*--color-main-text:#222222;/', $css);
		$this->assertStringContainsString(':root:has(> body[data-theme-dark]) { color-scheme:dark; }', $css);
		$this->assertStringContainsString(':root:has(> body[data-theme-light]) { color-scheme:light; }', $css);

		$pinnedContrast = $this->mediaQueryBlock($css, '@media (prefers-contrast: more)');
		$this->assertMatchesRegularExpression('/\[data-theme-light\] \{[^}]*--color-main-text:#000000;/', $pinnedContrast);
		$this->assertMatchesRegularExpression('/\[data-theme-light\] \{[^}]*--color-main-background:#ffffff;/', $pinnedContrast);
		$this->assertMatchesRegularExpression('/\[data-theme-dark\] \{[^}]*--color-main-text:#ffffff;/', $pinnedContrast);
		$this->assertMatchesRegularExpression('/\[data-theme-dark\] \{[^}]*--color-main-background:#000000;/', $pinnedContrast);
		$this->assertMatchesRegularExpression('/:root:has\(> body\[data-theme-light\]\) \{[^}]*--color-main-background:#ffffff;/', $pinnedContrast);
		$this->assertMatchesRegularExpression('/:root:has\(> body\[data-theme-dark\]\) \{[^}]*--color-main-background:#000000;/', $pinnedContrast);
		$this->assertStringNotContainsString('[data-theme-light-highcontrast]', $pinnedContrast);
		$this->assertStringNotContainsString('[data-theme-dark-highcontrast]', $pinnedContrast);

		$this->assertMatchesRegularExpression('/@media \(prefers-color-scheme: dark\) \{\[data-theme-highcontrast\] \{[^}]*--color-main-background:#000000;/', $css);
	}

	/**
	 * The rule body of one @media block. Nested braces in custom CSS stay inside it.
	 */
	private function mediaQueryBlock(string $css, string $header, int $offset = 0): string {
		$start = strpos($css, $header, $offset);
		$this->assertNotFalse($start, 'Missing ' . $header);
		$open = strpos($css, '{', $start);
		$this->assertNotFalse($open);
		$depth = 0;
		$length = strlen($css);
		for ($i = $open; $i < $length; $i++) {
			if ($css[$i] === '{') {
				$depth++;
			} elseif ($css[$i] === '}') {
				$depth--;
				if ($depth === 0) {
					return substr($css, $open, $i - $open + 1);
				}
			}
		}

		$this->fail('Unclosed ' . $header);
	}
}
