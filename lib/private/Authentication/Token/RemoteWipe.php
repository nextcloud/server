<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token;

use OC\Authentication\Events\RemoteWipeFinished;
use OC\Authentication\Events\RemoteWipeMarked;
use OC\Authentication\Events\RemoteWipeStarted;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Exceptions\WipeTokenException;
use OCP\Authentication\Token\IToken as OCPIToken;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

class RemoteWipe {
	public function __construct(
		private IProvider $tokenProvider,
		private IEventDispatcher $eventDispatcher,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Mark the token and the other tokens of its login for remote wipe
	 *
	 * @param OCPIToken $token
	 * @return bool true if any tokens have been marked for remote wipe
	 *
	 * @throws InvalidTokenException
	 * @throws WipeTokenException
	 */
	public function markTokenForWipe(OCPIToken $token): bool {
		if (!$token instanceof IWipeableToken) {
			return false;
		}

		$markedTokens = $this->tokenProvider->markForWipe($token);
		foreach ($markedTokens as $markedToken) {
			try {
				$this->eventDispatcher->dispatchTyped(new RemoteWipeMarked($markedToken));
			} catch (\Throwable $e) {
				$this->logger->error('Error while marking device for remote wipe', ['exception' => $e]);
			}
		}

		return $markedTokens !== [];
	}

	/**
	 * @param IUser $user
	 *
	 * @return bool true if any tokens have been marked for remote wipe
	 */
	public function markAllTokensForWipe(IUser $user): bool {
		$marked = false;
		foreach ($this->tokenProvider->getAllLoginsOfUser($user->getUID()) as $token) {
			$marked = $this->markTokenForWipe($token) || $marked;
		}

		return $marked;
	}

	/**
	 * @param string $token
	 *
	 * @return bool whether wiping was started
	 * @throws InvalidTokenException
	 *
	 */
	public function start(string $token): bool {
		try {
			$this->tokenProvider->getToken($token);

			// We expect a WipedTokenException here. If we reach this point this
			// is an ordinary token
			return false;
		} catch (WipeTokenException $e) {
			// Expected -> continue below
		}

		$dbToken = $e->getToken();

		$this->logger->info('user ' . $dbToken->getUID() . ' started a remote wipe');

		$this->eventDispatcher->dispatch(RemoteWipeStarted::class, new RemoteWipeStarted($dbToken));

		return true;
	}

	/**
	 * @param string $token
	 *
	 * @return bool whether wiping could be finished
	 * @throws InvalidTokenException
	 */
	public function finish(string $token): bool {
		try {
			$this->tokenProvider->getToken($token);

			// We expect a WipedTokenException here. If we reach this point this
			// is an ordinary token
			return false;
		} catch (WipeTokenException $e) {
			// Expected -> continue below
		}

		$dbToken = $e->getToken();

		$this->tokenProvider->invalidateToken($token);

		$this->logger->info('user ' . $dbToken->getUID() . ' finished a remote wipe');
		$this->eventDispatcher->dispatch(RemoteWipeFinished::class, new RemoteWipeFinished($dbToken));
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Remote wipe of app password with ID "%s" of user "%s" was finished',
			['tokenId' => $dbToken->getId(), 'userId' => $dbToken->getUID()],
			false,
			'auth.remote_wipe.finished',
		));

		return true;
	}
}
