<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Testing\Controller;

use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserManager;

class MailVerificationTestController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAccountManager $accountManager,
		private IUserManager $userManager,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Mark an additional email address of a user as verified, skipping the verification mail
	 */
	public function verify(string $userId, string $email): DataResponse {
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}

		$userAccount = $this->accountManager->getAccount($user);
		$emailProperty = $userAccount->getPropertyCollection(IAccountManager::COLLECTION_EMAIL)
			->getPropertyByValue($email);
		if ($emailProperty === null) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}

		$emailProperty->setLocallyVerified(IAccountManager::VERIFIED);
		$this->accountManager->updateAccount($userAccount);
		return new DataResponse();
	}
}
