<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Settings;

use OCA\Files\AppInfo\Application;
use OCA\Files\Service\ClickSettings;
use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\OperationDisplaySettings;
use OCA\Files\Service\SettingsService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

class AdminSettings implements ISettings {

	public function __construct(
		private IL10N $l,
		private SettingsService $service,
		private ClickSettings $clickSettings,
		private OperationDisplaySettings $operationDisplaySettings,
		private FileOperationExecutionSettings $fileOperationExecutionSettings,
		private IURLGenerator $urlGenerator,
		private IInitialState $initialState,
	) {
	}

	#[\Override]
	public function getSection(): string {
		return 'server';
	}

	#[\Override]
	public function getPriority(): int {
		return 10;
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		$windowSupport = $this->service->hasFilesWindowsSupport();
		$this->initialState->provideInitialState('filesCompatibilitySettings', [
			'docUrl' => $this->urlGenerator->linkToDocs('admin-windows-compatible-filenames'),
			'status' => $this->service->getSanitizationStatus(),
			'windowsSupport' => $windowSupport,
		]);

		$this->initialState->provideInitialState('defaultSelectOnClick', $this->clickSettings->getDefault());
		foreach (array_keys(OperationDisplaySettings::BEHAVIOUR) as $key) {
			$this->initialState->provideInitialState($key . '_default', $this->operationDisplaySettings->getBehaviourDefault($key));
		}
		$this->initialState->provideInitialState('trash_available', \OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForAnyone('files_trashbin'));
		$this->initialState->provideInitialState('defaultOperationsBeta', $this->operationDisplaySettings->getDefault());
		$this->initialState->provideInitialState('operationExecutionMode', $this->fileOperationExecutionSettings->getMode());

		Util::addStyle(Application::APP_ID, 'settings-admin');
		Util::addScript(Application::APP_ID, 'settings-admin');
		return new TemplateResponse(Application::APP_ID, 'settings-admin', renderAs: TemplateResponse::RENDER_AS_BLANK);
	}
}
