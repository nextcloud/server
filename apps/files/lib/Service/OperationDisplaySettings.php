<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use OCA\Files\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;

class OperationDisplaySettings {
	public const PERSONAL_KEY = 'operations_beta';
	public const DEFAULT_KEY = 'operations_beta_default';

	public const BEHAVIOUR = ['operation_auto_open' => false, 'show_dialog_deletion' => true];

	public function __construct(
		private IAppConfig $appConfig,
		private IUserConfig $userConfig,
	) {
	}

	public function getBehaviourDefault(string $key): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, $key . '_default', self::BEHAVIOUR[$key]);
	}

	public function setBehaviourDefault(string $key, bool $enabled): void {
		$this->appConfig->setValueBool(Application::APP_ID, $key . '_default', $enabled);
	}

	public function resetBehaviour(string $key): void {
		$this->userConfig->deleteKey(Application::APP_ID, $key);
	}

	public function getDefault(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::DEFAULT_KEY, false);
	}

	public function setDefault(bool $enabled): void {
		$this->appConfig->setValueBool(Application::APP_ID, self::DEFAULT_KEY, $enabled);
	}

	public function applyDefaultToEveryone(): void {
		$this->userConfig->deleteKey(Application::APP_ID, self::PERSONAL_KEY);
	}
}
