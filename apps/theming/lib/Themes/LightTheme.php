<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Themes;

/**
 * Light palette for the light rules of the default stylesheet.
 * The base :root rule uses DefaultThemeVariant, which keeps the animation durations.
 */
class LightTheme extends DefaultThemeVariant {

	#[\Override]
	public function getCSSVariables(): array {
		$variables = parent::getCSSVariables();
		// Only set on :root, where the reduced motion theme can override them
		unset($variables['--animation-quick'], $variables['--animation-slow']);

		return $variables;
	}
}
