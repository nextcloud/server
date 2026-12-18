<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\User\Directory;

/**
 * A user known to the user directory, owned by exactly one user backend.
 *
 * @experimental 36.0.0
 */
interface IDirectoryEntry {
	/**
	 * Stable numeric identifier of the entry, as a string
	 *
	 * @experimental 36.0.0
	 */
	public function getId(): string;

	/**
	 * Nextcloud user id, as returned by {@see \OCP\IUser::getUID()}, referenced by
	 * the rest of Nextcloud and never changed
	 *
	 * @experimental 36.0.0
	 */
	public function getLegacyUid(): string;

	/**
	 * Name the user logs in with, which can be changed
	 *
	 * @experimental 36.0.0
	 */
	public function getIdentifier(): string;

	/**
	 * Identifier of the backend instance owning the user, e.g. `database` or `ldap:s01`
	 *
	 * @experimental 36.0.0
	 */
	public function getBackendId(): string;

	/**
	 * Stable identifier of the user within its backend, e.g. an LDAP entryUUID or an OIDC `sub`
	 *
	 * @experimental 36.0.0
	 */
	public function getExternalId(): string;

	/**
	 * Locator of the user within its backend that can change over time, e.g. an LDAP DN
	 *
	 * Unlike the external id, it is not required and can be updated by the backend.
	 *
	 * @experimental 36.0.0
	 */
	public function getExternalRef(): ?string;

	/**
	 * @experimental 36.0.0
	 */
	public function getDisplayName(): ?string;

	/**
	 * Absolute path of the user's home directory, or null for the default location in the data directory
	 *
	 * @experimental 36.0.0
	 */
	public function getHome(): ?string;

	/**
	 * Password hash, for backends that check passwords themselves, see {@see IUserDirectory::setPasswordHash()}
	 *
	 * @experimental 36.0.0
	 */
	public function getPasswordHash(): ?string;
}
