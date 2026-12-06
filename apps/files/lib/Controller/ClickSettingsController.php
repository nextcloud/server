<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Controller;

use OCA\Files\Service\ClickSettings;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\Route;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

class ClickSettingsController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ClickSettings $clickSettings,
	) {
		parent::__construct($appName, $request);
	}

	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'PUT', url: '/api/v1/click-settings/default')]
	public function setDefault(bool $selectOnClick): DataResponse {
		$this->clickSettings->setDefault($selectOnClick);
		return new DataResponse(['selectOnClick' => $selectOnClick]);
	}

	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/click-settings/apply-default')]
	public function applyDefault(): DataResponse {
		$this->clickSettings->applyDefaultToEveryone();
		return new DataResponse(['selectOnClick' => $this->clickSettings->getDefault()]);
	}
}
