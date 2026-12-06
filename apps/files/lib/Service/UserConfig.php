<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use OCA\Files\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;

class UserConfig {
	public const ALLOWED_CONFIGS = [
		[
			// Whether to crop the files previews or not in the files list
			'key' => 'crop_image_previews',
			'default' => true,
			'allowed' => [true, false],
		],
		[
			// The view to start the files app in
			'key' => 'default_view',
			'default' => 'files',
			'allowed' => ['files', 'personal'],
		],
		[
			// Whether to show the folder tree
			'key' => 'folder_tree',
			'default' => true,
			'allowed' => [true, false],
		],
		[
			// Whether to show the files list in grid view or not
			'key' => 'grid_view',
			'default' => false,
			'allowed' => [true, false],
		],
		['key' => 'operation_auto_open', 'default' => false, 'allowed' => [true, false]],
		[
			'key' => OperationDisplaySettings::PERSONAL_KEY,
			'default' => false,
			'allowed' => [true, false],
		],
		[
			'key' => ClickSettings::PERSONAL_KEY,
			'default' => false,
			'allowed' => [true, false],
		],
		[
			// Whether to show the "confirm file deletion" warning
			'key' => 'show_dialog_deletion',
			'default' => true,
			'allowed' => [true, false],
		],
		[
			// Whether to show the "confirm file extension change" warning
			'key' => 'show_dialog_file_extension',
			'default' => true,
			'allowed' => [true, false],
		],
		[
			// Whether to show the files extensions in the files list or not
			'key' => 'show_files_extensions',
			'default' => true,
			'allowed' => [true, false],
		],
		[
			// Whether to show the hidden files or not in the files list
			'key' => 'show_hidden',
			'default' => false,
			'allowed' => [true, false],
		],
		[
			// Whether to show the mime column or not
			'key' => 'show_mime_column',
			'default' => false,
			'allowed' => [true, false],
		],
		[
			// Whether to sort favorites first in the list or not
			'key' => 'sort_favorites_first',
			'default' => true,
			'allowed' => [true, false],
		],
		[
			// Whether to sort folders before files in the list or not
			'key' => 'sort_folders_first',
			'default' => true,
			'allowed' => [true, false],
		],
	];
	protected ?IUser $user = null;

	public function __construct(
		protected IConfig $config,
		IUserSession $userSession,
		private ClickSettings $clickSettings,
		private OperationDisplaySettings $operationDisplaySettings,
		private IAppManager $apps,
	) {
		$this->user = $userSession->getUser();
	}

	/**
	 * Get the list of all allowed user config keys
	 * @return string[]
	 */
	public function getAllowedConfigKeys(): array {
		return array_map(function ($config) {
			return $config['key'];
		}, self::ALLOWED_CONFIGS);
	}

	/**
	 * Get the list of allowed config values for a given key
	 *
	 * @param string $key a valid config key
	 * @return array
	 */
	private function getAllowedConfigValues(string $key): array {
		foreach (self::ALLOWED_CONFIGS as $config) {
			if ($config['key'] === $key) {
				return $config['allowed'];
			}
		}
		return [];
	}

	/**
	 * Set a user config
	 *
	 * @param string $key
	 * @param string|bool $value
	 * @throws \Exception
	 * @throws \InvalidArgumentException
	 */
	public function setConfig(string $key, $value): void {
		if ($this->user === null) {
			throw new \Exception('No user logged in');
		}

		if (!in_array($key, $this->getAllowedConfigKeys(), true)) {
			throw new \InvalidArgumentException('Unknown config key');
		}

		// $value is a string, but allowed values may be booleans (e.g. for toggle configs), so comparison must stay loose
		/** @psalm-suppress UnrecognizedExpression */
		if (!in_array($value, $this->getAllowedConfigValues($key))) {
			throw new \InvalidArgumentException('Invalid config value');
		}

		if ($key === 'show_dialog_deletion' && !$this->apps->isEnabledForUser('files_trashbin', $this->user)) {
			throw new \InvalidArgumentException('Trash is unavailable');
		}
		if (array_key_exists($key, OperationDisplaySettings::BEHAVIOUR) && !in_array($value, [true, false, '1', '0', 1, 0], true)) {
			throw new \InvalidArgumentException('Invalid config value');
		}
		if (is_bool($value)) {
			$value = $value ? '1' : '0';
		}

		$this->config->setUserValue($this->user->getUID(), Application::APP_ID, $key, $value);
	}

	/**
	 * Get the current user configs array
	 *
	 * @return array
	 */
	public function getConfigs(): array {
		if ($this->user === null) {
			throw new \Exception('No user logged in');
		}

		$userId = $this->user->getUID();
		$clickDefault = $this->clickSettings->getDefault();
		$operationDisplayDefault = $this->operationDisplaySettings->getDefault();
		$userConfigs = [
			ClickSettings::DEFAULT_KEY => $clickDefault,
			OperationDisplaySettings::DEFAULT_KEY => $operationDisplayDefault,
		];
		$serverDefaults = [
			ClickSettings::PERSONAL_KEY => $clickDefault,
			OperationDisplaySettings::PERSONAL_KEY => $operationDisplayDefault,
		];
		$userConfigs['trash_available'] = $this->apps->isEnabledForUser('files_trashbin', $this->user);
		foreach (array_keys(OperationDisplaySettings::BEHAVIOUR) as $key) {
			$serverDefaults[$key] = $this->operationDisplaySettings->getBehaviourDefault($key);
			$userConfigs[$key . '_default'] = $serverDefaults[$key];
		}
		foreach (self::ALLOWED_CONFIGS as ['key' => $key, 'default' => $default]) {
			$default = $serverDefaults[$key] ?? $default;
			$value = $this->config->getUserValue($userId, Application::APP_ID, $key, $default);
			$userConfigs[$key] = is_bool($default) && is_string($value) ? $value === '1' : $value;
		}
		if (!$userConfigs['trash_available']) {
			$userConfigs['show_dialog_deletion'] = true;
		}
		return $userConfigs;
	}
}
