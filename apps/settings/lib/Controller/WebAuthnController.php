<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Controller;

use OC\Authentication\WebAuthn\Manager;
use OCA\Settings\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\NoSubAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class WebAuthnController extends Controller {
	private const string WEBAUTHN_REGISTRATION = 'webauthn_registration';

	public function __construct(
		IRequest $request,
		private LoggerInterface $logger,
		private Manager $manager,
		private IUserSession $userSession,
		private ISession $session,
		private IEventDispatcher $eventDispatcher,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[UseSession]
	#[NoCSRFRequired]
	public function startRegistration(): Response {
		$this->logger->debug('Starting WebAuthn registration');

		if (!$this->manager->isWebAuthnAvailable()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		$credentialOptions = $this->manager->startRegistration($this->userSession->getUser(), $this->request->getServerHost());

		// Set this in the session since we need it on finish
		$this->session->set(self::WEBAUTHN_REGISTRATION, $credentialOptions);

		$response = new DataDisplayResponse($credentialOptions);
		$response->addHeader('Content-Type', 'application/json; charset=utf-8');
		return $response;
	}

	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	#[UseSession]
	public function finishRegistration(string $name, string $data): JSONResponse {
		$this->logger->debug('Finishing WebAuthn registration');

		if (!$this->manager->isWebAuthnAvailable()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		if (!$this->session->exists(self::WEBAUTHN_REGISTRATION)) {
			$this->logger->debug('Trying to finish WebAuthn registration without session data');
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}

		// Obtain the publicKeyCredentialOptions from when we started the registration
		$registrationOptions = $this->session->get(self::WEBAUTHN_REGISTRATION);
		$this->session->remove(self::WEBAUTHN_REGISTRATION);

		$credential = $this->manager->finishRegister($registrationOptions, $name, $data);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'WebAuthn device with ID "%s" was added',
			['deviceId' => $credential->getId()],
			false,
			'auth.webauthn_device.added',
		));

		return new JSONResponse($credential);
	}

	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	public function deleteRegistration(int $id): JSONResponse {
		$this->logger->debug('Finishing WebAuthn registration');

		$this->manager->deleteRegistration($this->userSession->getUser(), $id);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'WebAuthn device with ID "%s" was removed',
			['deviceId' => $id],
			false,
			'auth.webauthn_device.removed',
		));

		return new JSONResponse([]);
	}
}
