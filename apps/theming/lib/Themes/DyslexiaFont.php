<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Themes;

use OCA\Theming\ITheme;
use OCA\Theming\IThemeVariant;
use OCP\IL10N;
use OCP\IURLGenerator;

class DyslexiaFont extends BaseTheme implements IThemeVariant {

	public function __construct(
		private IL10N $l,
		private IURLGenerator $urlGenerator,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'opendyslexic';
	}

	#[\Override]
	public function getType(): int {
		return ITheme::TYPE_FONT;
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l->t('Dyslexia font');
	}

	/**
	 * Only changes the font, the color scheme comes from the color theme
	 */
	#[\Override]
	public function getMeta(): array {
		return [];
	}

	#[\Override]
	public function getEnableLabel(): string {
		return $this->l->t('Enable dyslexia font');
	}

	#[\Override]
	public function getDescription(): string {
		return $this->l->t('OpenDyslexic is a free typeface/font designed to mitigate some of the common reading errors caused by dyslexia.');
	}

	#[\Override]
	public function getCSSVariables(): array {
		return [
			'--font-face' => 'OpenDyslexic, ' . self::FONT_FACE,
		];
	}

	#[\Override]
	public function getCustomCss(): string {
		$fontPathOtf = $this->urlGenerator->linkTo('theming', 'fonts/OpenDyslexic-Regular.otf');
		$boldFontPathOtf = $this->urlGenerator->linkTo('theming', 'fonts/OpenDyslexic-Bold.otf');

		return "
			@font-face {
				font-family: 'OpenDyslexic';
				font-style: normal;
				font-weight: 400;
				src: url('$fontPathOtf') format('opentype');
			}

			@font-face {
				font-family: 'OpenDyslexic';
				font-style: normal;
				font-weight: 700;
				src: url('$boldFontPathOtf') format('opentype');
			}
		";
	}
}
