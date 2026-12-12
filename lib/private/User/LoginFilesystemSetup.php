<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User;

use OCP\Files\ISetupManager;
use OCP\IRequest;
use OCP\IUser;

/**
 * Sets up the user's filesystem right after a login, when the request needs it eagerly.
 *
 * WebDAV (remote.php) expects the filesystem to be set up once the user is
 * logged in. Other requests set up what they touch on first access, so an
 * API request authenticated with an app password or a token does not pay for
 * mounting every storage of the user up front.
 */
class LoginFilesystemSetup {
	public function __construct(
		private ISetupManager $setupManager,
		private IRequest $request,
	) {
	}

	public function afterLogin(IUser $user, bool $isTokenLogin): void {
		if ($isTokenLogin && !$this->isRemoteRequest()) {
			return;
		}

		$this->setupManager->setupForUser($user);
	}

	private function isRemoteRequest(): bool {
		return basename($this->request->getScriptName()) === 'remote.php';
	}
}
