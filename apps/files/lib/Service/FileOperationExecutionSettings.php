<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use OCA\Files\AppInfo\Application;
use OCP\IAppConfig;

class FileOperationExecutionSettings {
	public const CONFIG_KEY = 'operations_execute_on_server';
	public const CLIENT = 'client';
	public const SERVER = 'server';

	public function __construct(private IAppConfig $config) {
	}

	public function isServerMode(): bool {
		return $this->config->getValueBool(Application::APP_ID, self::CONFIG_KEY, false);
	}

	public function getMode(): string {
		return $this->isServerMode() ? self::SERVER : self::CLIENT;
	}

	public function setServerMode(bool $enabled): void {
		$this->config->setValueBool(Application::APP_ID, self::CONFIG_KEY, $enabled);
	}
}
