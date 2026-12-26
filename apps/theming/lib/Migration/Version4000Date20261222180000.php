<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Migration;

use Closure;
use OCA\Theming\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Color appearances used to be standalone themes stored in enabled-themes.
 * They are now color_schema and high_contrast preferences of the default theme.
 */
class Version4000Date20261222180000 extends SimpleMigrationStep {
	/**
	 * @var array<string, array{string, string}>
	 */
	private const array LEGACY_APPEARANCES = [
		'light' => ['light', 'no'],
		'dark' => ['dark', 'no'],
		'light-highcontrast' => ['light', 'yes'],
		'dark-highcontrast' => ['dark', 'yes'],
		'highcontrast' => ['default', 'yes'],
	];

	public function __construct(
		private readonly IUserConfig $userConfig,
		private readonly IConfig $config,
	) {
	}

	#[Override]
	public function name(): string {
		return 'Migrate legacy color themes to appearance preferences';
	}

	#[Override]
	public function description(): string {
		return 'Move color theme choices from enabled-themes to color_schema and high_contrast';
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$migrated = 0;
		foreach ($this->userConfig->getValuesByUsers(Application::APP_ID, 'enabled-themes') as $userId => $raw) {
			if ($this->migrateUser((string)$userId, $raw)) {
				$migrated++;
			}
		}

		$output->info("Migrated appearance settings for $migrated users");
	}

	private function migrateUser(string $userId, mixed $raw): bool {
		$enabledThemes = $this->decodeEnabledThemes($raw);
		if ($enabledThemes === null) {
			return false;
		}

		$legacyId = null;
		$kept = [];
		foreach ($enabledThemes as $themeId) {
			if (!is_string($themeId)) {
				continue;
			}
			if (isset(self::LEGACY_APPEARANCES[$themeId])) {
				$legacyId = $themeId;
				continue;
			}
			$kept[] = $themeId;
		}

		if ($legacyId === null) {
			return false;
		}

		[$colorSchema, $highContrast] = self::LEGACY_APPEARANCES[$legacyId];

		if (!$this->userConfig->hasKey($userId, Application::APP_ID, 'color_schema')) {
			$this->config->setUserValue($userId, Application::APP_ID, 'color_schema', $colorSchema);
		}
		if (!$this->userConfig->hasKey($userId, Application::APP_ID, 'high_contrast')) {
			$this->config->setUserValue($userId, Application::APP_ID, 'high_contrast', $highContrast);
		}

		if (!in_array('default', $kept, true)) {
			array_unshift($kept, 'default');
		}

		$this->config->setUserValue(
			$userId,
			Application::APP_ID,
			'enabled-themes',
			json_encode(array_values(array_unique($kept)), JSON_THROW_ON_ERROR),
		);

		return true;
	}

	/**
	 * @return list<mixed>|null
	 */
	private function decodeEnabledThemes(mixed $raw): ?array {
		if (is_array($raw)) {
			return array_values($raw);
		}
		if (!is_string($raw)) {
			return null;
		}

		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return null;
		}

		return array_values($decoded);
	}
}
