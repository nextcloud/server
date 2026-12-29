<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Service;

use OCA\Theming\AppInfo\Application;
use OCA\Theming\ITheme;
use OCA\Theming\Themes\DefaultTheme;
use OCA\Theming\Themes\DyslexiaFont;
use OCA\Theming\Themes\ReducedMotion;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ThemesService {
	/**
	 * enforce_theme values that pin a color appearance of the default theme,
	 * mapped to their color schema and high contrast preferences.
	 *
	 * @var array<string, array{string, bool}>
	 */
	private const array ENFORCED_APPEARANCES = [
		'light' => ['light', false],
		'dark' => ['dark', false],
		'light-highcontrast' => ['light', true],
		'dark-highcontrast' => ['dark', true],
		'highcontrast' => ['default', true],
	];

	/** @var ITheme[] */
	private array $themesProviders;

	public function __construct(
		private IUserSession $userSession,
		private IConfig $config,
		private IUserConfig $userConfig,
		private LoggerInterface $logger,
		private DefaultTheme $defaultTheme,
		DyslexiaFont $dyslexiaFont,
		ReducedMotion $motionSickness,
	) {

		// Color appearances are variants inside the default stylesheet, not themes.
		$this->themesProviders = [
			$defaultTheme->getId() => $defaultTheme,
			$dyslexiaFont->getId() => $dyslexiaFont,
			$motionSickness->getId() => $motionSickness,
		];
	}

	/**
	 * Get the list of all registered themes
	 *
	 * @return ITheme[]
	 */
	public function getThemes(): array {
		// Enforced theme if configured
		$enforcedTheme = $this->getEnforcedThemeId();
		if ($enforcedTheme !== '') {

			$defaultTheme = $this->themesProviders[$this->defaultTheme->getId()];
			$theme = $this->themesProviders[$enforcedTheme] ?? null;

			if ($theme === null) {
				return [
					$defaultTheme->getId() => $defaultTheme,
				];
			}

			return [
				// Leave the default theme as a fallback
				$defaultTheme->getId() => $defaultTheme,
				$theme->getId() => $theme,
			];
		}

		return $this->themesProviders;
	}

	/**
	 * Enable a theme for the logged-in user
	 *
	 * @param ITheme $theme the theme to enable
	 * @return string[] the enabled themes
	 */
	public function enableTheme(ITheme $theme): array {
		$enabledThemeIds = $this->getEnabledThemes();

		// If already enabled, ignore
		if (in_array($theme->getId(), $enabledThemeIds, true)) {
			return $enabledThemeIds;
		}

		// for other types then supplementary themes we need to filter out themes with the same type
		if ($theme->getType() !== ITheme::TYPE_SUPPLEMENTARY) {
			$allThemes = $this->getThemes();
			$enabledThemeIds = array_filter($enabledThemeIds, fn (string $themeId) => isset($allThemes[$themeId]) && $allThemes[$themeId]->getType() !== $theme->getType());
		}

		$enabledThemeIds[] = $theme->getId();
		$this->setEnabledThemes($enabledThemeIds);
		return array_values($enabledThemeIds);
	}

	/**
	 * Disable a theme for the logged-in user
	 *
	 * @param ITheme $theme the theme to disable
	 * @return string[] the enabled themes
	 */
	public function disableTheme(ITheme $theme): array {
		$themesIds = $this->getEnabledThemes();

		// If enabled, removing it
		if (in_array($theme->getId(), $themesIds, true)) {
			$enabledThemes = array_values(array_diff($themesIds, [$theme->getId()]));
			$this->setEnabledThemes($enabledThemes);
			return $enabledThemes;
		}

		return $themesIds;
	}

	/**
	 * Check whether a theme is enabled or not
	 * for the logged-in user
	 *
	 * @return bool
	 */
	public function isEnabled(ITheme $theme): bool {
		$user = $this->userSession->getUser();
		if ($user instanceof IUser) {
			// Using keys as it's faster
			$themes = $this->getEnabledThemes();
			return in_array($theme->getId(), $themes, true);
		}
		return false;
	}

	/**
	 * Get the list of all enabled themes IDs for the current user.
	 *
	 * @return list<string>
	 */
	public function getEnabledThemes() {
		$enforcedTheme = $this->getEnforcedThemeId();
		$user = $this->userSession->getUser();
		if ($user === null) {
			if ($enforcedTheme !== '') {
				return [$enforcedTheme];
			}
			return [];
		}

		/** @var list<string> */
		$enabledThemes = json_decode($this->config->getUserValue($user->getUID(), Application::APP_ID, 'enabled-themes', '["default"]'));
		if ($enforcedTheme !== '') {
			return array_values(array_unique(array_merge([$enforcedTheme], $enabledThemes)));
		}

		try {
			return $enabledThemes;
		} catch (\Exception $e) {
			return [];
		}
	}

	/**
	 * Ids for the data-themes attribute.
	 * The enabled default theme is replaced by the color schema and high contrast value.
	 *
	 * @return list<string>
	 */
	public function getThemeAttributeIds(): array {
		$ids = [];
		foreach ($this->getEnabledThemes() as $themeId) {
			if ($themeId !== 'default') {
				$ids[] = $themeId;
			}
		}

		$appearance = $this->getAppearanceAttributes();
		if ($appearance !== []) {
			array_unshift($ids, substr($appearance[0], strlen('data-theme-')));
		}

		return $ids;
	}

	/**
	 * The body attribute selected by the color schema and high contrast preferences.
	 * Guests get none and follow the :root stylesheet, unless an appearance is enforced.
	 *
	 * @return list<string>
	 */
	public function getAppearanceAttributes(): array {
		if ($this->getEnforcedAppearance() === null && !$this->userSession->getUser() instanceof IUser) {
			return [];
		}

		return ['data-theme-' . $this->appearanceId($this->getColorSchema(), $this->isHighContrast())];
	}

	/**
	 * Color schema of the current user: light, dark or default (follow the system).
	 * An appearance enforced by enforce_theme takes precedence over the user preference.
	 */
	public function getColorSchema(): string {
		$enforced = $this->getEnforcedAppearance();
		if ($enforced !== null) {
			return $enforced[0];
		}

		$user = $this->userSession->getUser();
		if (!$user instanceof IUser) {
			return 'default';
		}

		return $this->userConfig->getValueString($user->getUID(), Application::APP_ID, 'color_schema', 'default');
	}

	/**
	 * Whether high contrast is on for the current user.
	 * An appearance enforced by enforce_theme takes precedence over the user preference.
	 */
	public function isHighContrast(): bool {
		$enforced = $this->getEnforcedAppearance();
		if ($enforced !== null) {
			return $enforced[1];
		}

		$user = $this->userSession->getUser();
		if (!$user instanceof IUser) {
			return false;
		}

		return $this->userConfig->getValueString($user->getUID(), Application::APP_ID, 'high_contrast', 'no') === 'yes';
	}

	/**
	 * Color schema and high contrast pinned by enforce_theme, if it names an appearance.
	 *
	 * @return array{string, bool}|null
	 */
	private function getEnforcedAppearance(): ?array {
		return self::ENFORCED_APPEARANCES[$this->config->getSystemValueString('enforce_theme', '')] ?? null;
	}

	/**
	 * Id of the enforced theme. An enforced appearance belongs to the default theme.
	 */
	private function getEnforcedThemeId(): string {
		$enforcedTheme = $this->config->getSystemValueString('enforce_theme', '');
		if (isset(self::ENFORCED_APPEARANCES[$enforcedTheme])) {
			return $this->defaultTheme->getId();
		}

		return $enforcedTheme;
	}

	/**
	 * Suffix of the single data-theme attribute for this pair of preferences.
	 * Anything other than light or dark follows the system appearance.
	 */
	private function appearanceId(string $colorSchema, bool $highContrast): string {
		if ($colorSchema === 'light') {
			return $highContrast ? 'light-highcontrast' : 'light';
		}
		if ($colorSchema === 'dark') {
			return $highContrast ? 'dark-highcontrast' : 'dark';
		}

		return $highContrast ? 'highcontrast' : 'default';
	}

	/**
	 * Set the list of enabled themes
	 * for the logged-in user
	 *
	 * @param string[] $themes the list of enabled themes IDs
	 */
	private function setEnabledThemes(array $themes): void {
		$user = $this->userSession->getUser();
		$this->config->setUserValue($user->getUID(), Application::APP_ID, 'enabled-themes', json_encode(array_values(array_unique($themes))));
	}
}
