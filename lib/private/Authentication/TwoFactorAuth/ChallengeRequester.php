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
use OCP\Config\Exceptions\UnknownKeyException;
use OCP\Config\IUserConfig;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Session\Exceptions\SessionNotAvailableException;
use Psr\Container\ContainerInterface;

final readonly class ChallengeRequester implements IChallengeRequester {
	private const string CONFIG_APP = 'core';
	private const string CONFIG_KEY = 'two_factor_challenged_token';

	public function __construct(
		private ContainerInterface $container,
		private IURLGenerator $urlGenerator,
		private IUserSession $userSession,
		private TokenProvider $tokenProvider,
		private IUserConfig $userConfig,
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
		if (!$this->isAvailable($user)) {
			throw new \LogicException('The second factor cannot be requested for this session');
		}

		$session = $this->getSession();
		$pending = $session->exists(Manager::SESSION_UID_KEY);
		$reopened = false;
		try {
			$id = $session->getId();
			$token = $this->tokenProvider->getToken($id);
			$reopened = $session->reopen();
			if ($session->getId() !== $id) {
				if (!$pending && !$this->wasChallenged($user, $token)) {
					throw new \LogicException('The session was replaced by another request');
				}
			} elseif (!$session->exists(Manager::SESSION_UID_KEY)) {
				$session->remove(Manager::SESSION_UID_DONE);
				$this->getManager()->prepareTwoFactorLogin($user, $token->getRemember() === IToken::REMEMBER);
				$this->rememberChallenge($user, $token);
				$session->close();
				$session->regenerateId(true, true);
			}
		} catch (InvalidTokenException $e) {
			throw new \LogicException('The session was revoked by another request', 0, $e);
		} finally {
			if ($reopened) {
				$session->close();
			}
		}

		return $this->urlGenerator->linkToRoute('core.TwoFactorChallenge.selectChallenge', [
			'redirect_url' => urlencode($redirectUrl),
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
	 * Remembers the session token as the one that was challenged last. The
	 * write is repeated if another session of the user added the value first.
	 */
	private function rememberChallenge(IUser $user, IToken $token): void {
		try {
			$this->userConfig->setValueInt($user->getUID(), self::CONFIG_APP, self::CONFIG_KEY, $token->getId(), lazy: true);
		} catch (UnknownKeyException) {
			$this->userConfig->clearCache($user->getUID());
			$this->userConfig->setValueInt($user->getUID(), self::CONFIG_APP, self::CONFIG_KEY, $token->getId(), lazy: true);
		}
	}

	/**
	 * Whether another request challenged the session while it had the given
	 * session token. Only the last challenge of the user is known.
	 */
	private function wasChallenged(IUser $user, IToken $token): bool {
		$this->userConfig->clearCache($user->getUID());
		return $this->userConfig->getValueInt($user->getUID(), self::CONFIG_APP, self::CONFIG_KEY, lazy: true) === $token->getId();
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
