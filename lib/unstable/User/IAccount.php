<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace NCU\User;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * User account
 *
 * Represent a Nextcloud account provided by any backend (database, guest, LDAP…)
 *
 * @since 36.0.0
 */
interface IAccount {
	/**
	 * Returns account ID (Snowflake ID)
	 *
	 * @since 36.0.0
	 */
	public function getId(): int;

	/**
	 * Returns account supporting backend
	 *
	 * @since 36.0.0
	 */
	public function getBackend(): IUserBackend;

	/**
	 * Returns account identifier
	 *
	 * Login string, also used in some URLs to access account files, profile…
	 *
	 * @since 36.0.0
	 */
	public function getIdentifier(): string;

	/**
	 * Returns account display name
	 *
	 * @since 36.0.0
	 */
	public function getDisplayName(): string;

	/**
	 * Returns account hashed password
	 *
	 * @since 36.0.0
	 */
	public function getHashedPassword(): string;

	/**
	 * Returns account legacy UID
	 *
	 * This UID was used before Nextcloud 36 to reference the account.
	 * Now, numeric ID should be used instead.
	 *
	 * @deprecated 36.0.0 Legacy UID will be removed. Use the new Snowflake ID with getId instead
	 * @since 36.0.0
	 */
	public function getLegacyUid(): string;

	/**
	 * Returns user status
	 *
	 * @since 36.0.0
	 */
	public function getStatus(): UserStatus;

	/**
	 * Returns account last seen datetime
	 *
	 * If account never connected, null will be returned.
	 *
	 * @since 36.0.0
	 */
	public function getLastSeen(): ?DateTimeImmutable;

	/**
	 * Enable account
	 *
	 * @return bool True if it status was changed, false otherwise
	 * @since 36.0.0
	 */
	public function enable(): bool;

	/**
	 * Disable account
	 *
	 * @return bool True if it status was changed, false otherwise
	 * @since 36.0.0
	 */
	public function disable(): bool;

	/**
	 * Update account display name
	 *
	 * @return bool True if it name was changed, false otherwise
	 * @since 36.0.0
	 */
	public function setDisplayName(string $displayName): bool;

	/**
	 * Update account hashed password
	 *
	 * Password must be hashed using a strong hash algorithm first
	 *
	 * @return bool True if it password was changed, false otherwise
	 * @since 36.0.0
	 */
	public function setHashedPassword(string $hashedPassword): bool;

	/**
	 * Update account hashed password
	 *
	 * Password must be hashed using a strong hash algorithm first
	 *
	 * @param DateTimeInterface|null $lastSeen Timestamp to use as last seen date. Keep null to use current timestamp.
	 * @return bool True if it password was changed, false otherwise
	 * @since 36.0.0
	 */
	public function updateLastSeen(?DateTimeInterface $lastSeen = null): bool;
}
