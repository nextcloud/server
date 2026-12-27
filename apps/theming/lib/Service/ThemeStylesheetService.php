<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Service;

use OCA\Theming\AppInfo\Application;
use OCA\Theming\ITheme;
use OCA\Theming\Themes\DefaultTheme;
use OCA\Theming\ThemingDefaults;
use OCA\Theming\Util;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUserSession;

/**
 * Generates the CSS of the themes for the current user
 */
class ThemeStylesheetService {

	public function __construct(
		private ThemesService $themesService,
		private DefaultTheme $defaultTheme,
		private ThemingDefaults $themingDefaults,
		private Util $util,
		private IConfig $config,
		private IUserConfig $userConfig,
		private IUserSession $userSession,
	) {
	}

	/**
	 * Get the CSS of a single theme
	 *
	 * @param bool $plain Apply the theme to the document root instead of limiting it to its data attribute
	 */
	public function getThemeCss(ITheme $theme, bool $plain): string {
		return $this->buildThemeCss($theme, $theme->getCSSVariables(), $plain);
	}

	/**
	 * Get the CSS of all themes: the default theme as fallback, then the themes
	 * that apply by media query, then the themes that apply by data attribute
	 */
	public function getCombinedCss(): string {
		$mediaCss = '';
		$scopedCss = '';
		foreach ($this->themesService->getThemes() as $theme) {
			$variables = $theme->getCSSVariables();
			if ($theme->getId() === $this->defaultTheme->getId()) {
				$defaultCss = $this->buildThemeCss($theme, $variables, true);
				continue;
			}

			if ($theme->getMediaQuery() !== '') {
				$mediaCss .= '@media ' . $theme->getMediaQuery() . ' { ' . $this->buildThemeCss($theme, $variables, true) . " }\n";
			}
			$scopedCss .= $this->buildThemeCss($theme, $variables, false) . "\n";
		}

		return ($defaultCss ?? '') . "\n" . $mediaCss . $scopedCss;
	}

	/**
	 * Get a hash that changes whenever the combined CSS changes for the current user
	 *
	 * Everything a theme uses to generate its CSS has to be part of it.
	 */
	public function getCombinedCssHash(): string {
		$userId = $this->userSession->getUser()?->getUID();

		return substr(hash('sha256', json_encode([
			$this->util->getCacheBuster(),
			$this->config->getSystemValueString('enforce_theme', ''),
			$this->themingDefaults->isUserThemingDisabled(),
			$this->themingDefaults->getColorPrimary(),
			$this->themingDefaults->getColorBackground(),
			$userId === null ? '' : $this->userConfig->getValueString($userId, Application::APP_ID, 'background_image'),
			$this->defaultTheme->getBackgroundBlurFilter(),
		], JSON_THROW_ON_ERROR)), 0, 16);
	}

	/**
	 * @param array<string, string|int> $themeVariables
	 */
	private function buildThemeCss(ITheme $theme, array $themeVariables, bool $plain): string {
		$themeId = $theme->getId();
		$customCss = $theme->getCustomCss();

		if (!$plain && $theme->getType() !== ITheme::TYPE_FONT) {
			// Scoped color themes must not reset the font set by the font theme
			$themeVariables = array_diff_key($themeVariables, ['--font-face' => true]);
		}
		$variables = '';
		foreach ($themeVariables as $variable => $value) {
			$variables .= "$variable:$value; ";
		}

		// Color themes also set the native color scheme, so form controls,
		// scrollbars and light-dark() follow the theme instead of the OS
		$colorScheme = $this->getColorScheme($theme);
		if ($colorScheme !== null) {
			$variables .= "color-scheme:$colorScheme; ";
		}

		// If plain is set, the browser decides of the css priority
		if ($plain) {
			return ":root { $variables } " . $customCss;
		}

		// If not set, we'll rely on the body class
		// We need to separate @-rules from normal selectors, as they can't be nested
		// This is a replacement for the SCSS compiler that did this automatically before f1448fcf0777db7d4254cb0a3ef94d63be9f7a24
		// We need a better way to handle this, but for now we just remove comments and split the at-rules
		// from the rest of the CSS.
		$customCssWithoutComments = (string)preg_replace('!/\*.*?\*/!s', '', $customCss);
		$customCssWithoutComments = (string)preg_replace('!//.*!', '', $customCssWithoutComments);
		preg_match_all('/(@[^{]+{(?:[^{}]*|(?R))*})/', $customCssWithoutComments, $atRules);
		$atRulesCss = implode('', $atRules[0]);
		$scopedCss = preg_replace('/(@[^{]+{(?:[^{}]*|(?R))*})/', '', $customCssWithoutComments);

		$css = "$atRulesCss [data-theme-$themeId] { $variables $scopedCss }";

		// The theme attributes are on the body, but the viewport (page scrollbar
		// and background) follows the root element
		if ($colorScheme !== null) {
			$css .= " :root:has(> body[data-theme-$themeId]) { color-scheme:$colorScheme; }";
		}

		return $css;
	}

	/**
	 * The color scheme a theme declares through its color-scheme meta, if any
	 */
	private function getColorScheme(ITheme $theme): ?string {
		foreach ($theme->getMeta() as $meta) {
			if (($meta['name'] ?? null) === 'color-scheme' && isset($meta['content'])) {
				return $meta['content'];
			}
		}
		return null;
	}
}
