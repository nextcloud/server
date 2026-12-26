<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Themes;

use OCA\Theming\ITheme;
use OCA\Theming\IThemeVariant;

abstract class BaseTheme implements ITheme {

	public const string FONT_FACE = "system-ui, -apple-system, 'Segoe UI', Roboto, Oxygen-Sans, Cantarell, Ubuntu, 'Helvetica Neue', 'Noto Sans', 'Liberation Sans', Arial, sans-serif, 'Apple Color Emoji', 'Segoe UI Emoji', 'Segoe UI Symbol', 'Noto Color Emoji'";

	#[\Override]
	public function getMediaQuery(): string {
		return '';
	}

	#[\Override]
	public function getStylesheet(bool $plain = false): string {
		if (!$this instanceof IThemeVariant) {
			return '';
		}

		$customCss = $this->getCustomCss();

		$themeVariables = $this->getCSSVariables();
		if (!$plain && $this->getType() !== ITheme::TYPE_FONT) {
			// Scoped color themes must not reset the font set by the font theme
			$themeVariables = array_diff_key($themeVariables, ['--font-face' => true]);
		}
		$variables = '';
		foreach ($themeVariables as $variable => $value) {
			$variables .= "$variable:$value; ";
		}

		// Color themes also set the native color scheme, so form controls,
		// scrollbars and light-dark() follow the theme instead of the OS
		$colorScheme = $this->colorScheme($this);
		if ($colorScheme !== null) {
			$variables .= "color-scheme:$colorScheme; ";
		}

		// If plain is set, the browser decides of the css priority
		if ($plain) {
			return ":root { $variables } " . $customCss;
		}

		// If not set, we'll rely on the body class.
		// @-rules cannot be nested, so they stay outside the attribute selector.
		$customCssWithoutComments = preg_replace('!/\*.*?\*/!s', '', $customCss) ?? $customCss;
		$customCssWithoutComments = preg_replace('!//.*!', '', $customCssWithoutComments) ?? $customCssWithoutComments;
		preg_match_all('/(@[^{]+{(?:[^{}]*|(?R))*})/', $customCssWithoutComments, $atRules);
		$atRulesCss = implode('', $atRules[0]);
		$scopedCss = preg_replace('/(@[^{]+{(?:[^{}]*|(?R))*})/', '', $customCssWithoutComments) ?? $customCssWithoutComments;

		$themeId = $this->getId();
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
	protected function colorScheme(ITheme $theme): ?string {
		foreach ($theme->getMeta() as $meta) {
			if (($meta['name'] ?? null) === 'color-scheme' && isset($meta['content'])) {
				return $meta['content'];
			}
		}

		return null;
	}
}
