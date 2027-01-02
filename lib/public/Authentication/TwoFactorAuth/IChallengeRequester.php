<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Authentication\TwoFactorAuth;

use OCP\IUser;

/**
 * Asks the user of the current session for their second factor again, e.g.
 * before a sensitive action in a session that looks suspicious.
 *
 * @since 36.0.0
 */
interface IChallengeRequester {
	/**
	 * Whether the current session can be challenged: the given user logged in
	 * to it themselves, not with an app password, and has set up a second
	 * factor. A session that only acts as the user, like an impersonation,
	 * cannot be challenged.
	 *
	 * @param IUser $user the user of the current session
	 * @since 36.0.0
	 */
	public function isAvailable(IUser $user): bool;

	/**
	 * Marks the current session as needing the second factor again, unless it
	 * is already waiting for it. Until the challenge is solved the session is
	 * handled like a login that still waits for its second factor: requests
	 * are redirected to the challenge and WebDAV requests are rejected.
	 *
	 * The session continues under a new ID, so only the client that sent the
	 * current request can go on with it. Pages that are already open are not
	 * taken to the challenge, their requests receive that redirect or
	 * rejection. The caller has to send the user to the returned URL.
	 *
	 * @param IUser $user the user of the current session
	 * @param string $redirectUrl the path on this instance to go to after the challenge was solved, as IURLGenerator::linkToRoute() returns it
	 * @return string the URL of the challenge
	 * @throws \LogicException if the session cannot be challenged, see isAvailable(), or if another request replaced it in the meantime without requesting a challenge
	 * @since 36.0.0
	 */
	public function requestChallenge(IUser $user, string $redirectUrl): string;
}
