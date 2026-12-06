<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Controller;

use OCA\Files\Service\FileOperationExecutionSettings;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\Route;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

class OperationExecutionController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private FileOperationExecutionSettings $settings,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'GET', url: '/api/v1/operation-execution/mode')]
	public function getMode(): DataResponse {
		return new DataResponse(['mode' => $this->settings->getMode()]);
	}

	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'PUT', url: '/api/v1/operation-execution/mode')]
	public function setMode(string $mode): DataResponse {
		if (!in_array($mode, [FileOperationExecutionSettings::CLIENT, FileOperationExecutionSettings::SERVER], true)) {
			throw new OCSBadRequestException('Unknown file operation execution mode');
		}

		$this->settings->setServerMode($mode === FileOperationExecutionSettings::SERVER);
		return new DataResponse(['mode' => $mode]);
	}
}
