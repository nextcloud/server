<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCP\Authentication\Token;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Authentication\Exceptions\ExpiredTokenException;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Exceptions\WipeTokenException;

/**
 * @since 24.0.8
 */
interface IProvider {
	/**
	 * invalidates all tokens of a specific user
	 * if a client name is given only tokens of that client will be invalidated
	 *
	 * @param string $uid
	 * @param string|null $clientName
	 * @since 24.0.8
	 * @return void
	 */
	public function invalidateTokensOfUser(string $uid, ?string $clientName);

	/**
	 * invalidates (deletes) a single token of a user, e.g. one session or app password
	 *
	 * Nothing is deleted when the token belongs to another user.
	 * A token that is marked for remote wipe is deleted as well, which cancels the pending wipe.
	 * A session token is replaced by one with another id when the session is renewed, e.g. by a remember-me login.
	 * The previous id does not exist any more then, although the session is still logged in.
	 *
	 * @param string $uid the user the token has to belong to, see IToken::getUID()
	 * @param int $id the token's database id, see IToken::getId()
	 * @since 36.0.0
	 * @throws DoesNotExistException when no token with the given id exists
	 * @return void
	 */
	public function invalidateTokenById(string $uid, int $id);

	/**
	 * Get a token by token string id
	 *
	 * @since 28.0.0
	 * @throws InvalidTokenException
	 * @throws ExpiredTokenException
	 * @throws WipeTokenException
	 * @return IToken
	 */
	public function getToken(string $tokenId): IToken;
}
