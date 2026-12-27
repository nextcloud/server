<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Login;

use OC\User\Session;

class FinishRememberedLoginCommand extends ALoginCommand {
	public function __construct(
		private Session $userSession,
	) {
	}

	#[\Override]
	public function process(LoginData $loginData): LoginResult {
		if ($loginData->isRememberLogin()) {
			$this->userSession->createRememberMeToken($loginData->getUser());
		}

		return $this->processNextOrFinishSuccessfully($loginData);
	}
}
