<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Session;

use OC\Authentication\Token\IProvider;
use OC\User\Session as UserSession;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IToken;
use OCP\ISession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Session\ISessionIdRenewer;

final readonly class SessionIdRenewer implements ISessionIdRenewer {
	public function __construct(
		private UserSession $userSession,
		private IProvider $tokenProvider,
		private ILockingProvider $lockingProvider,
	) {
	}

	/**
	 * The path of the lock that is held while the id of a session is renewed
	 */
	public static function getLockPath(string $sessionId): string {
		return 'session-id/' . md5($sessionId);
	}

	#[\Override]
	public function renewSessionId(): bool {
		$session = $this->userSession->getSession();
		$lock = self::getLockPath($session->getId());
		try {
			$this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE, 'Session id renewal');
		} catch (LockedException) {
			return false;
		}

		$reopened = false;
		try {
			$reopened = $session->reopen();
			$token = $this->findToken($session->getId());
			return !$this->wasReplaced($session, $token) && $this->moveToNewId($session, $token);
		} finally {
			if ($reopened) {
				$session->close();
			}
			$this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function findToken(string $sessionId): ?IToken {
		try {
			return $this->tokenProvider->getToken($sessionId, allowReadFromCache: false);
		} catch (InvalidTokenException) {
			return null;
		}
	}

	/**
	 * Whether another request renewed or ended the session of the current user
	 *
	 * A session that was open already may still hold the data from before that. It has no auth token
	 * any more then, which only a login with an app password can do without.
	 */
	private function wasReplaced(ISession $session, ?IToken $token): bool {
		return $this->userSession->getUser() !== null
			&& ($session->get('user_id') === null || ($token === null && $session->get('app_password') === null));
	}

	/**
	 * Give the session a new id and continue with the data that is stored under it
	 */
	private function moveToNewId(ISession $session, ?IToken $token): bool {
		$oldId = $session->getId();
		$session->close();
		$session->regenerateId(true, false);
		$session->close();
		$session->reopen();
		$newId = $session->getId();
		if ($newId === $oldId) {
			return false;
		}
		if ($token === null) {
			return true;
		}

		try {
			$this->tokenProvider->rotate($token, $oldId, $newId);
		} catch (InvalidTokenException) {
			return true;
		}
		// No token has the old id any more; this drops it from the token cache.
		$this->tokenProvider->invalidateToken($oldId);
		$this->userSession->renewMagicSessionId($oldId);
		return true;
	}
}
