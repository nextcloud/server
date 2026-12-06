<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Controller;

use OCA\Files\Service\OperationDisplaySettings;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\Route;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

class OperationDisplayController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private OperationDisplaySettings $operationDisplaySettings,
	) {
		parent::__construct($appName, $request);
	}

	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'PUT', url: '/api/v1/operation-display/default')]
	public function setDefault(bool $enabled): DataResponse {
		$this->operationDisplaySettings->setDefault($enabled);
		return new DataResponse(['enabled' => $enabled]);
	}

	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/operation-display/apply-default')]
	public function applyDefault(): DataResponse {
		$this->operationDisplaySettings->applyDefaultToEveryone();
		return new DataResponse(['enabled' => $this->operationDisplaySettings->getDefault()]);
	}

	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'PUT', url: '/api/v1/operation-display/behaviour/{key}')]
	public function setBehaviour(string $key, bool $enabled): DataResponse {
		if (!array_key_exists($key, OperationDisplaySettings::BEHAVIOUR)
			|| ($key === 'show_dialog_deletion' && !\OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForAnyone('files_trashbin'))) {
			return new DataResponse([], 400);
		}
		$this->operationDisplaySettings->setBehaviourDefault($key, $enabled);
		return new DataResponse(['enabled' => $enabled]);
	}

	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/operation-display/behaviour/{key}/apply-default')]
	public function applyBehaviour(string $key): DataResponse {
		if (!array_key_exists($key, OperationDisplaySettings::BEHAVIOUR)
			|| ($key === 'show_dialog_deletion' && !\OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForAnyone('files_trashbin'))) {
			return new DataResponse([], 400);
		}
		$this->operationDisplaySettings->resetBehaviour($key);
		return new DataResponse(['enabled' => $this->operationDisplaySettings->getBehaviourDefault($key)]);
	}
}
