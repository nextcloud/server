<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCP;

use InvalidArgumentException;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Attribute\Consumable;

/**
 * Interface IUser
 *
 * @since 8.0.0
 */
#[Consumable(since: '8.0.0')]
interface IUser {
	/**
	 * @since 32.0.0
	 */
	public const MAX_USERID_LENGTH = 64;

	/**
	 * get the user id
	 *
	 * @return non-empty-string
	 * @since 8.0.0
	 */
	public function getUID(): string;

	/**
	 * get the display name for the user, if no specific display name is set it will fallback to the user id
	 *
	 * @return non-empty-string
	 * @since 8.0.0
	 */
	public function getDisplayName(): string;

	/**
	 * set the display name for the user
	 *
	 * @since 8.0.0
	 *
	 * @since 25.0.0 Throw InvalidArgumentException
	 * @throws \InvalidArgumentException
	 */
	public function setDisplayName(string $displayName): bool;

	/**
	 * returns the timestamp of the user's last login or 0 if the user did never
	 * login
	 *
	 * @since 8.0.0
	 */
	public function getLastLogin(): int;

	/**
	 * Returns the timestamp of the user's first login, 0 if the user did never login, or -1 if the data is unknown (first login was on an older version)
	 *
	 * @since 31.0.0
	 */
	public function getFirstLogin(): int;

	/**
	 * Updates the timestamp of the most recent login of this user (and first login if needed)
	 *
	 * @return bool whether this is the first login
	 * @since 8.0.0
	 */
	public function updateLastLoginTimestamp(): bool;

	/**
	 * Delete the user
	 *
	 * @since 8.0.0
	 */
	public function delete(): bool;

	/**
	 * Set the password of the user
	 *
	 * @param string $password
	 * @param string $recoveryPassword for the encryption app to reset encryption keys
	 * @since 8.0.0
	 */
	public function setPassword($password, $recoveryPassword = null): bool;

	/**
	 * Get the password hash of the user
	 *
	 * @return ?string the password hash hashed by `\OCP\Security\IHasher::hash()`
	 * @since 30.0.0
	 */
	public function getPasswordHash(): ?string;

	/**
	 * Set the password hash of the user
	 *
	 * @param string $passwordHash the password hash hashed by `\OCP\Security\IHasher::hash()`
	 * @throws InvalidArgumentException when `$passwordHash` is not a valid hash
	 * @since 30.0.0
	 */
	public function setPasswordHash(string $passwordHash): bool;

	/**
	 * get the users home folder to mount
	 *
	 * @since 8.0.0
	 */
	public function getHome(): string;

	/**
	 * Get the name of the backend class the user is connected with
	 *
	 * @since 8.0.0
	 */
	public function getBackendClassName(): string;

	/**
	 * Get the backend for the current user object
	 *
	 * @since 15.0.0
	 */
	public function getBackend(): ?UserInterface;

	/**
	 * check if the backend allows the user to change their avatar on Personal page
	 *
	 * @since 8.0.0
	 */
	public function canChangeAvatar(): bool;

	/**
	 * check if the backend supports changing passwords
	 *
	 * @since 8.0.0
	 */
	public function canChangePassword(): bool;

	/**
	 * check if the backend supports changing display names
	 *
	 * @since 8.0.0
	 */
	public function canChangeDisplayName(): bool;

	/**
	 * Check if the backend supports changing email
	 *
	 * @since 32.0.0
	 */
	public function canChangeEmail(): bool;

	/**
	 * @param IAccountManager::PROPERTY_*|IAccountManager::COLLECTION_* $property
	 * @since 34.0.0
	 */
	public function canEditProperty(string $property): bool;

	/**
	 * check if the user is enabled
	 *
	 * @since 8.0.0
	 */
	public function isEnabled(): bool;

	/**
	 * set the enabled status for the user
	 *
	 * @since 8.0.0
	 */
	public function setEnabled(bool $enabled = true): void;

	/**
	 * get the user's email address
	 *
	 * @since 9.0.0
	 */
	public function getEMailAddress(): ?string;

	/**
	 * get the user's system email address
	 *
	 * The system mail address may be read only and may be set from different
	 * sources like LDAP, SAML or simply the admin.
	 *
	 * Use this getter only when the system address is needed. For picking the
	 * proper address to e.g. send a mail to, use getEMailAddress().
	 *
	 * @since 23.0.0
	 */
	public function getSystemEMailAddress(): ?string;

	/**
	 * get the user's preferred email address
	 *
	 * The primary mail address may be set be the user to specify a different
	 * email address where mails by Nextcloud are sent to. It is not necessarily
	 * set.
	 *
	 * Use this getter only when the primary address is needed. For picking the
	 * proper address to e.g. send a mail to, use getEMailAddress().
	 *
	 * @since 23.0.0
	 */
	public function getPrimaryEMailAddress(): ?string;

	/**
	 * get the avatar image if it exists
	 *
	 * @param int $size
	 * @since 9.0.0
	 */
	public function getAvatarImage($size): ?IImage;

	/**
	 * get the federation cloud id
	 *
	 * @return string
	 * @since 9.0.0
	 */
	public function getCloudId();

	/**
	 * set the email address of the user
	 *
	 * It is an alias to setSystemEMailAddress()
	 *
	 * @param string|null $mailAddress
	 * @since 9.0.0
	 * @deprecated 23.0.0 use setSystemEMailAddress() or setPrimaryEMailAddress()
	 */
	public function setEMailAddress($mailAddress): void;

	/**
	 * Set the system email address of the user
	 *
	 * This is supposed to be used when the email is set from different sources
	 * (i.e. other user backends, admin).
	 *
	 * @since 23.0.0
	 */
	public function setSystemEMailAddress(string $mailAddress): void;

	/**
	 * Set the primary email address of the user.
	 *
	 * This method should be typically called when the user is changing their
	 * own primary address and is not allowed to change their system email.
	 *
	 * The mail address provided here must be already registered as an
	 * additional mail in the user account and also be verified locally. Also
	 * an empty string is allowed to delete this preference.
	 *
	 * @throws InvalidArgumentException when the provided email address does not
	 *                                  satisfy constraints.
	 *
	 * @since 23.0.0
	 */
	public function setPrimaryEMailAddress(string $mailAddress): void;

	/**
	 * get the users' quota in human readable form. If a specific quota is not
	 * set for the user, the default value is returned. If a default setting
	 * was not set otherwise, it is return as 'none', i.e. quota is not limited.
	 *
	 * @since 9.0.0
	 */
	public function getQuota(): string;

	/**
	 * Get the users' quota in machine readable form. If a specific quota is set
	 * for the user, then the quota is returned in bytes. Otherwise the default value is returned.
	 * If a default setting was not set, it is return as `\OCP\Files\FileInfo::SPACE_UNLIMITED`, i.e. quota is not limited.
	 *
	 * @since 32.0.0
	 */
	public function getQuotaBytes(): int|float;

	/**
	 * set the users' quota
	 *
	 * @param string $quota
	 * @since 9.0.0
	 */
	public function setQuota($quota): void;

	/**
	 * Get the user's manager UIDs
	 *
	 * The lead of the user's first department, or of the department above when
	 * the user leads it, takes precedence over the managers set with setManagerUids().
	 *
	 * @since 27.0.0
	 * @return string[]
	 */
	public function getManagerUids(): array;

	/**
	 * Set the user's manager UIDs, used when no department lead applies
	 *
	 * @param string[] $uids UIDs of all managers
	 * @return void
	 * @since 27.0.0
	 */
	public function setManagerUids(array $uids): void;

	/**
	 * Get the departments the user works in, as set by an administrator.
	 * Each department is a path of names from the top level down,
	 * for example `['Files department', 'Files team']`.
	 *
	 * @return list<list<string>>
	 * @since 36.0.0
	 */
	public function getDepartments(): array;

	/**
	 * Set the departments the user works in
	 *
	 * @param list<list<string>> $departments department paths, empty names and duplicate paths are dropped
	 * @since 36.0.0
	 */
	public function setDepartments(array $departments): void;

	/**
	 * Get the departments the user manages, as paths like getDepartments()
	 *
	 * @return list<list<string>>
	 * @since 36.0.0
	 */
	public function getManagedDepartments(): array;

	/**
	 * Set the departments the user manages. Their lead becomes the manager of
	 * the people working in them.
	 *
	 * @param list<list<string>> $departments department paths, empty names and duplicate paths are dropped
	 * @since 36.0.0
	 */
	public function setManagedDepartments(array $departments): void;
}
