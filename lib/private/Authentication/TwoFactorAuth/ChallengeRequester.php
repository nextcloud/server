<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\TwoFactorAuth;

use OC\Authentication\Token\IProvider as TokenProvider;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IToken;
use OCP\Authentication\TwoFactorAuth\IChallengeRequester;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Session\Exceptions\SessionNotAvailableException;
use Psr\Container\ContainerInterface;

final readonly class ChallengeRequester implements IChallengeRequester {
	public function __construct(
		private ContainerInterface $container,
		private IURLGenerator $urlGenerator,
		private IUserSession $userSession,
		private TokenProvider $tokenProvider,
	) {
	}

	#[\Override]
	public function isAvailable(IUser $user): bool {
		if ($this->userSession->getUser()?->getUID() !== $user->getUID()) {
			return false;
		}

		$session = $this->getSession();
		$manager = $this->getManager();
		return !$session->exists('app_password')
			&& $session->get('app_api') !== true
			&& $manager->isTwoFactorAuthenticated($user)
			&& $this->hasSessionTokenOf($session, $user)
			&& $manager->getProviderSet($user)->getPrimaryProviders() !== [];
	}

	#[\Override]
	public function requestChallenge(IUser $user, string $redirectUrl): string {
		$session = $this->getSession();
		$reopened = $session->reopen();
		try {
			if (!$this->isAvailable($user)) {
				throw new \LogicException('The second factor cannot be requested for this session');
			}

			$pending = $session->exists(Manager::SESSION_UID_KEY);
			if (!$pending) {
				$remember = $this->tokenProvider->getToken($session->getId())->getRemember() === IToken::REMEMBER;
				$session->remove(Manager::SESSION_UID_DONE);
				$this->getManager()->prepareTwoFactorLogin($user, $remember);
			}
		} finally {
			if ($reopened) {
				$session->close();
			}
		}
		if (!$pending) {
			$session->regenerateId(true, true);
		}

		return $this->urlGenerator->linkToRoute('core.TwoFactorChallenge.selectChallenge', [
			'redirect_url' => $redirectUrl,
		]);
	}

	/**
	 * Whether the session token of the session belongs to the user. It belongs
	 * to someone else while the user is impersonated, and there is none if the
	 * request was authenticated without logging in to a session.
	 */
	private function hasSessionTokenOf(ISession $session, IUser $user): bool {
		try {
			return $this->tokenProvider->getToken($session->getId())->getUID() === $user->getUID();
		} catch (InvalidTokenException|SessionNotAvailableException) {
			return false;
		}
	}

	/**
	 * Returns the session the request has at the time of the call, which is
	 * another one before the request has started its session.
	 */
	private function getSession(): ISession {
		return $this->container->get(ISession::class);
	}

	/**
	 * Returns the manager, which keeps the session that the request had when
	 * the manager was first looked up.
	 */
	private function getManager(): Manager {
		return $this->container->get(Manager::class);
	}
}
