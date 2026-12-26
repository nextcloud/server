<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Authentication\Token;

use OC\Authentication\Exceptions\PasswordlessTokenException;
use OCP\Authentication\Exceptions\ExpiredTokenException;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Exceptions\WipeTokenException;
use OCP\Authentication\Token\IToken as OCPIToken;

/**
 * Every token belongs to a login. A session token and the tokens renewed from it are one login, identified by the id of
 * the first of them. Every other token is a login of its own. The tokens of a login share their name, scope and wipe
 * state.
 */
interface IProvider {
	/**
	 * Seconds a session or remember-me token stays valid after a remember-me login replaced it, for requests sent
	 * before the replacing response arrived
	 */
	public const SUPERSEDED_GRACE_PERIOD = 60;

	/**
	 * Create and persist a new token
	 *
	 * @param string $token
	 * @param string $uid
	 * @param string $loginName
	 * @param string|null $password
	 * @param string $name Name will be trimmed to 120 chars when longer
	 * @param int $type token type
	 * @param int $remember whether the session token should be used for remember-me
	 * @param TokenOrigin|null $origin what created the token
	 * @return OCPIToken
	 * @throws \RuntimeException when OpenSSL reports a problem
	 */
	public function generateToken(string $token,
		string $uid,
		string $loginName,
		?string $password,
		string $name,
		int $type = OCPIToken::TEMPORARY_TOKEN,
		int $remember = OCPIToken::DO_NOT_REMEMBER,
		?array $scope = null,
		?int $expires = null,
		?TokenOrigin $origin = null,
	): OCPIToken;

	/**
	 * Get a token by token id
	 *
	 * @param string $tokenId
	 * @throws InvalidTokenException
	 * @throws ExpiredTokenException
	 * @throws WipeTokenException
	 * @return OCPIToken
	 */
	public function getToken(string $tokenId): OCPIToken;

	/**
	 * Get a token by token id
	 *
	 * @param int $tokenId
	 * @throws InvalidTokenException
	 * @throws ExpiredTokenException
	 * @throws WipeTokenException
	 * @return OCPIToken
	 */
	public function getTokenById(int $tokenId): OCPIToken;

	/**
	 * Move the session token of $oldSessionId to $sessionId. The new token belongs to the same login.
	 *
	 * The old token is deleted at once. A regenerated session id needs that, for example after unlocking a
	 * password-protected share: a request still sent with the old id must not log in on a session of its own.
	 *
	 * @param string $oldSessionId
	 * @param string $sessionId
	 * @throws InvalidTokenException also when a concurrent request renewed or invalidated the token first
	 * @throws \RuntimeException when OpenSSL reports a problem
	 * @return OCPIToken The new token
	 */
	public function renewSessionToken(string $oldSessionId, string $sessionId): OCPIToken;

	/**
	 * Renew the session token of $oldSessionId for $sessionId, but keep the old token valid for a grace period, so
	 * requests that still send it can renew it as well. The new token belongs to the same login.
	 *
	 * @param ?\Closure():void $store Runs in the transaction of the renewal. It must only write to the database and be able
	 *                                to run again, as the transaction can be retried.
	 * @throws InvalidTokenException
	 * @throws \RuntimeException when OpenSSL reports a problem
	 * @return OCPIToken The new token
	 */
	public function renewSessionTokenWithGracePeriod(string $oldSessionId, string $sessionId, ?\Closure $store = null): OCPIToken;

	/**
	 * Invalidate (delete) the given token and the other tokens of its login
	 *
	 * @param string $token
	 */
	public function invalidateToken(string $token);

	/**
	 * Invalidate (delete) the tokens of a login of $uid
	 *
	 * @param string $uid
	 * @param int $id The id of the login or of any of its tokens
	 * @return bool Whether there was a token to invalidate
	 */
	public function invalidateTokenById(string $uid, int $id): bool;

	/**
	 * Invalidate (delete) the other tokens of the login the given token belongs to
	 *
	 * @throws InvalidTokenException
	 */
	public function invalidateOtherTokensOfLogin(OCPIToken $token): void;

	/**
	 * Get the most recently used token of a login of $uid, also when it is expired or marked for wipe
	 *
	 * @param int $id The id of the login or of any of its tokens
	 * @return ?OCPIToken Null when $uid has no such login
	 */
	public function getLoginOfUser(string $uid, int $id): ?OCPIToken;

	/**
	 * Get the logins of a user, each as its most recently used token
	 *
	 * The provider may limit the number of tokens in case of an abuse
	 * where a high number of (session) tokens is generated
	 *
	 * @return array<int, OCPIToken> Keyed by the id of the login
	 */
	public function getLoginsOfUser(string $uid): array;

	/**
	 * Get every login of a user, each as one of its tokens, without the limit of getLoginsOfUser()
	 *
	 * Logins may be invalidated or changed while iterating.
	 *
	 * @return iterable<int, OCPIToken> Keyed by the id of the login
	 */
	public function getAllLoginsOfUser(string $uid): iterable;

	/**
	 * Set the name and scope of every token of a login of $uid, also of those a concurrent request is storing
	 *
	 * @param int $id The id of the login or of any of its tokens
	 * @param ?string $name The new name, null to keep it
	 * @param ?array $scope The new scope, null to keep it
	 */
	public function updateLogin(string $uid, int $id, ?string $name, ?array $scope): void;

	/**
	 * Get the id of the login the given token belongs to
	 *
	 * @throws InvalidTokenException
	 */
	public function getLoginId(OCPIToken $token): int;

	/**
	 * Mark the given token and the other tokens of its login for remote wipe
	 *
	 * @return list<IWipeableToken> The marked tokens
	 * @throws InvalidTokenException
	 */
	public function markForWipe(OCPIToken $token): array;

	/**
	 * Invalidate (delete) old session tokens
	 */
	public function invalidateOldTokens();

	/**
	 * Invalidate (delete) tokens last used before a given date
	 */
	public function invalidateLastUsedBefore(string $uid, int $before): void;

	/**
	 * Save the updated token, but not the other tokens of its login. Use updateLogin() and markForWipe() for what they
	 * share.
	 *
	 * @param OCPIToken $token
	 */
	public function updateToken(OCPIToken $token);

	/**
	 * Update token activity timestamp
	 *
	 * @param OCPIToken $token
	 */
	public function updateTokenActivity(OCPIToken $token);

	/**
	 * Get all tokens of a user
	 *
	 * The provider may limit the number of result rows in case of an abuse
	 * where a high number of (session) tokens is generated
	 *
	 * @param string $uid
	 * @return OCPIToken[]
	 */
	public function getTokenByUser(string $uid): array;

	/**
	 * Get every token of a user, without the limit of getTokenByUser()
	 *
	 * Tokens may be deleted or updated while iterating.
	 *
	 * @return iterable<OCPIToken>
	 */
	public function getAllTokensByUser(string $uid): iterable;

	/**
	 * Get the (unencrypted) password of the given token
	 *
	 * @param OCPIToken $savedToken
	 * @param string $tokenId
	 * @throws InvalidTokenException
	 * @throws PasswordlessTokenException
	 * @return string
	 */
	public function getPassword(OCPIToken $savedToken, string $tokenId): string;

	/**
	 * Encrypt and set the password of the given token
	 *
	 * @param OCPIToken $token
	 * @param string $tokenId
	 * @param string $password
	 * @throws InvalidTokenException
	 */
	public function setPassword(OCPIToken $token, string $tokenId, string $password);

	/**
	 * Rotate the token. Useful for example oauth tokens
	 *
	 * @param OCPIToken $token
	 * @param string $oldTokenId
	 * @param string $newTokenId
	 * @return OCPIToken the rotated token as it is stored, not necessarily the given instance
	 * @throws InvalidTokenException when the token does not exist (anymore)
	 * @throws \RuntimeException when OpenSSL reports a problem
	 */
	public function rotate(OCPIToken $token, string $oldTokenId, string $newTokenId): OCPIToken;

	/**
	 * Marks a token as having an invalid password.
	 *
	 * @param OCPIToken $token
	 * @param string $tokenId
	 */
	public function markPasswordInvalid(OCPIToken $token, string $tokenId);

	/**
	 * Update all the app passwords of $uid if required
	 * Session tokens that were created with a different password are invalidated
	 */
	public function updatePasswords(string $uid, string $password);
}
