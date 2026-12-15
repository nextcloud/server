<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Controller;

use OC\Security\CORS\OriginPolicy;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;

class CorsSettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private OriginPolicy $originPolicy,
		private IAppConfig $appConfig,
		private IEventDispatcher $eventDispatcher,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param list<string> $origins
	 * @return DataResponse<Http::STATUS_OK, array{origins: list<string>, publicShares: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	#[PasswordConfirmationRequired(strict: true)]
	public function update(array $origins, bool $publicShares): DataResponse {
		try {
			$origins = $this->originPolicy->normalize($origins);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		$this->appConfig->setValueArray('core', OriginPolicy::CONFIG_ALLOWED_ORIGINS, $origins);
		$this->appConfig->setValueBool('core', OriginPolicy::CONFIG_PUBLIC_SHARES, $publicShares);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Cross-origin access was set to the origins "%s" with public shares %s',
			['origins' => implode(', ', $origins), 'publicShares' => $publicShares ? 'enabled' : 'disabled'],
			false,
			'settings.cors.updated',
		));

		return new DataResponse(['origins' => $origins, 'publicShares' => $publicShares]);
	}
}
