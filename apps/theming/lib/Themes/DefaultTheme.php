<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Themes;

use OCA\Theming\ImageManager;
use OCA\Theming\ITheme;
use OCA\Theming\IThemeVariant;
use OCA\Theming\ThemingDefaults;
use OCA\Theming\Util;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Server;

class DefaultTheme extends BaseTheme {

	public function __construct(
		public Util $util,
		public ThemingDefaults $themingDefaults,
		public IUserSession $userSession,
		public IURLGenerator $urlGenerator,
		public ImageManager $imageManager,
		public IConfig $config,
		public IL10N $l,
		public IAppManager $appManager,
		private ?IRequest $request,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'default';
	}

	#[\Override]
	public function getType(): int {
		return ITheme::TYPE_THEME;
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l->t('System default theme');
	}

	#[\Override]
	public function getEnableLabel(): string {
		return $this->l->t('Enable the system default');
	}

	#[\Override]
	public function getDescription(): string {
		return $this->l->t('Using the default system appearance.');
	}

	#[\Override]
	public function getMediaQuery(): string {
		return '';
	}

	#[\Override]
	public function getMeta(): array {
		// https://html.spec.whatwg.org/multipage/semantics.html#meta-color-scheme
		return [[
			'name' => 'color-scheme',
			'content' => 'light',
		]];
	}

	/**
	 * Every color appearance of the default theme.
	 *
	 * Plain: variables on :root, followed by the system preference media queries.
	 * Not plain: variables on the data-theme-* body attributes for pinned appearances.
	 * The plain sheet is loaded first, so the attribute rules override it.
	 */
	#[\Override]
	public function getStylesheet(bool $plain = false): string {
		$baseTheme = Server::get(DefaultThemeVariant::class);
		$lightTheme = Server::get(LightTheme::class);
		$darkTheme = Server::get(DarkTheme::class);
		$lightHighContrastTheme = Server::get(HighContrastTheme::class);
		$darkHighContrastTheme = Server::get(DarkHighContrastTheme::class);

		if ($plain) {
			$css = $this->plainRule($baseTheme, 'light');
			$css .= $this->mediaRule('(prefers-color-scheme: light)', $lightTheme, 'light');
			$css .= $this->mediaRule('(prefers-color-scheme: dark)', $darkTheme, 'dark');
			$css .= $this->mediaRule('(prefers-contrast: more)', $lightHighContrastTheme, 'light');
			$css .= $this->mediaRule('(prefers-color-scheme: dark) and (prefers-contrast: more)', $darkHighContrastTheme, 'dark');

			return $css;
		}

		$css = $this->scopedRule('light', $lightTheme, 'light');
		$css .= $this->scopedRule('dark', $darkTheme, 'dark');
		$css .= $this->scopedRule('light-highcontrast', $lightHighContrastTheme, 'light');
		$css .= $this->scopedRule('dark-highcontrast', $darkHighContrastTheme, 'dark');

		// System appearance with high contrast pinned. It follows the OS color scheme.
		$css .= $this->scopedRule('highcontrast', $lightHighContrastTheme, 'light');
		$css .= '@media (prefers-contrast: more) {';
		$css .= $this->pinnedContrastRule('light', $lightHighContrastTheme, 'light');
		$css .= $this->pinnedContrastRule('dark', $darkHighContrastTheme, 'dark');
		$css .= '}';
		$css .= '@media (prefers-color-scheme: dark) {' . $this->scopedRule('highcontrast', $darkHighContrastTheme, 'dark') . '}';

		return $css;
	}

	/**
	 * plain=1: the browser applies the whole sheet, variables live on :root,
	 * and custom CSS stays unscoped.
	 */
	private function plainRule(IThemeVariant $theme, string $colorScheme): string {
		return ':root { ' . $this->declarations($theme, true) . 'color-scheme:' . $colorScheme . '; }' . $theme->getCustomCss();
	}

	private function mediaRule(string $query, IThemeVariant $theme, string $colorScheme): string {
		return '@media ' . $query . ' {' . $this->plainRule($theme, $colorScheme) . '}';
	}

	/**
	 * plain=0: variables live on the body attribute. The viewport follows :root,
	 * so color-scheme is repeated there. Font face stays on the plain :root rule.
	 */
	private function scopedRule(string $themeId, IThemeVariant $theme, string $colorScheme): string {
		$css = '[data-theme-' . $themeId . '] { ' . $this->declarations($theme, false) . 'color-scheme:' . $colorScheme . '; ' . $theme->getCustomCss() . '}';
		$css .= ' :root:has(> body[data-theme-' . $themeId . ']) { color-scheme:' . $colorScheme . '; }';

		return $css;
	}

	/**
	 * High contrast for a pinned light or dark appearance.
	 * The viewport follows :root, so the same palette is set there too.
	 */
	private function pinnedContrastRule(string $themeId, IThemeVariant $theme, string $colorScheme): string {
		$declarations = $this->declarations($theme, false) . 'color-scheme:' . $colorScheme . '; ';
		$css = '[data-theme-' . $themeId . '] { ' . $declarations . $theme->getCustomCss() . '}';
		$css .= ' :root:has(> body[data-theme-' . $themeId . ']) { ' . $declarations . '}';

		return $css;
	}

	/**
	 * @return string CSS declarations without a selector
	 */
	private function declarations(IThemeVariant $theme, bool $includeFontFace): string {
		$variables = $theme->getCSSVariables();
		if (!$includeFontFace) {
			unset($variables['--font-face']);
		}

		$css = '';
		foreach ($variables as $variable => $value) {
			$css .= $variable . ':' . $value . '; ';
		}

		return $css;
	}
}
