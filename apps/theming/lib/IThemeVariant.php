<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming;

/**
 * CSS variables and custom CSS for one appearance.
 *
 * @since 36.0.0
 */
interface IThemeVariant {

	/**
	 * CSS variables for this appearance.
	 *
	 * @return array<string, string>
	 * @since 36.0.0
	 */
	public function getCSSVariables(): array;

	/**
	 * Extra CSS for this appearance.
	 *
	 * @since 36.0.0
	 */
	public function getCustomCss(): string;
}
