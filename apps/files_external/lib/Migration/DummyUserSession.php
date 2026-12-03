<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Migration;

use OCP\IUser;
use OCP\IUserSession;

class DummyUserSession implements IUserSession {

	private ?IUser $user = null;
	private bool $incognitoMode = false;

	#[\Override]
	public function login(string $uid, string $password): bool {
		return true;
	}

	#[\Override]
	public function logout(): void {
	}

	#[\Override]
	public function setUser(?IUser $user): void {
		$this->user = $user;
	}

	#[\Override]
	public function setVolatileActiveUser(?IUser $user): void {
		$this->user = $user;
	}

	#[\Override]
	public function getUser(): ?IUser {
		return $this->user;
	}

	#[\Override]
	public function isLoggedIn(): bool {
		return !is_null($this->user);
	}

	/**
	 * get getImpersonatingUserID
	 *
	 * @return string|null
	 * @since 17.0.0
	 */
	#[\Override]
	public function getImpersonatingUserID() : ?string {
		return null;
	}

	/**
	 * set setImpersonatingUserID
	 *
	 * @since 17.0.0
	 */
	#[\Override]
	public function setImpersonatingUserID(bool $useCurrentUser = true): void {
		//no OP
	}

	#[\Override]
	public function setIncognitoMode(bool $mode): void {
		$this->incognitoMode = $mode;
	}

	#[\Override]
	public function isIncognitoMode(): bool {
		return $this->incognitoMode;
	}
}
