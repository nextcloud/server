<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Themes;

use OCA\Theming\ITheme;
use OCA\Theming\IThemeVariant;
use OCA\Theming\Themes\BaseTheme;
use Test\TestCase;

class BaseThemeTest extends TestCase {
	/**
	 * @param list<array{name?: string, content?: string}> $meta
	 */
	private function stylesheet(array $meta, bool $plain, int $type = ITheme::TYPE_THEME, string $customCss = ''): string {
		$theme = new class($type, $meta, $customCss) extends BaseTheme implements IThemeVariant {
			/**
			 * @param list<array{name?: string, content?: string}> $meta
			 */
			public function __construct(
				private int $type,
				private array $meta,
				private string $css,
			) {
			}

			public function getId(): string {
				return 'dark';
			}

			public function getType(): int {
				return $this->type;
			}

			public function getTitle(): string {
				return 'Dark';
			}

			public function getEnableLabel(): string {
				return 'Enable';
			}

			public function getDescription(): string {
				return '';
			}

			public function getMeta(): array {
				return $this->meta;
			}

			public function getCSSVariables(): array {
				return ['--color-main-background' => '#000', '--font-face' => 'sans-serif'];
			}

			public function getCustomCss(): string {
				return $this->css;
			}
		};

		return $theme->getStylesheet($plain);
	}

	public function testPlainStylesheetSetsColorSchemeOnRoot(): void {
		$css = $this->stylesheet([['name' => 'color-scheme', 'content' => 'dark']], true);

		$this->assertMatchesRegularExpression('/^:root \{[^}]*color-scheme:dark;[^}]*\}/', $css);
	}

	public function testScopedStylesheetSetsColorSchemeOnThemeAndRoot(): void {
		$css = $this->stylesheet([['name' => 'color-scheme', 'content' => 'dark']], false);

		$this->assertMatchesRegularExpression('/\[data-theme-dark\] \{[^}]*color-scheme:dark;[^}]*\}/', $css);
		$this->assertStringContainsString(':root:has(> body[data-theme-dark]) { color-scheme:dark; }', $css);
	}

	public function testStylesheetWithoutColorScheme(): void {
		$css = $this->stylesheet([], false);

		$this->assertStringNotContainsString('color-scheme', $css);
	}

	public function testPlainStylesheetKeepsFontFace(): void {
		$css = $this->stylesheet([], true);

		$this->assertStringContainsString('--font-face:sans-serif;', $css);
	}

	public function testScopedColorThemeOmitsFontFace(): void {
		$css = $this->stylesheet([], false);

		$this->assertStringNotContainsString('--font-face', $css);
	}

	public function testScopedFontThemeKeepsFontFace(): void {
		$css = $this->stylesheet([], false, ITheme::TYPE_FONT);

		$this->assertStringContainsString('--font-face:sans-serif;', $css);
	}

	public function testAtRulesStayOutsideTheThemeSelector(): void {
		$css = $this->stylesheet([], false, ITheme::TYPE_FONT, "@font-face { font-family: 'OpenDyslexic'; src: url('a.otf'); }");

		$this->assertStringStartsWith("@font-face { font-family: 'OpenDyslexic'; src: url('a.otf'); }", $css);
		$this->assertStringContainsString('[data-theme-dark] { --color-main-background:#000; --font-face:sans-serif;', $css);
	}
}
