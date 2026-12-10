<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Login;

use OC\Authentication\TwoFactorAuth\Manager;
use OCP\IURLGenerator;

class TwoFactorCommand extends ALoginCommand {
	public function __construct(
		private Manager $twoFactorManager,
		private IURLGenerator $urlGenerator,
	) {
	}

	#[\Override]
	public function process(LoginData $loginData): LoginResult {
		// A WebAuthn login with user verification combines possession of the
		// authenticator with a PIN or a biometric, so it is a second factor already
		if ($loginData->isWebAuthnUserVerified()
			|| !$this->twoFactorManager->isTwoFactorAuthenticated($loginData->getUser())) {
			return $this->processNextOrFinishSuccessfully($loginData);
		}

		$this->twoFactorManager->prepareTwoFactorLogin($loginData->getUser(), $loginData->isRememberLogin());

		[$url, $urlParams] = $this->twoFactorManager->getChallengeRoute($loginData->getUser());

		if ($loginData->getRedirectUrl() !== null) {
			$urlParams['redirect_url'] = $loginData->getRedirectUrl();
		}

		return LoginResult::success(
			$this->urlGenerator->linkToRoute($url, $urlParams)
		);
	}
}
