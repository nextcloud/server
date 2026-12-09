<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\User\Directory;

/**
 * A user to add to the user directory with {@see IUserDirectory::import()}
 *
 * @experimental 36.0.0
 */
final readonly class NewDirectoryEntry {
	/**
	 * @param ?string $identifier Login identifier, the legacy user id when null
	 * @param ?string $externalRef Locator of the user within the backend, see {@see IDirectoryEntry::getExternalRef()}
	 * @param ?string $home Home folder, the default location in the data directory when null
	 * @param ?string $passwordHash Password hash, see {@see IUserDirectory::setPasswordHash()}
	 * @experimental 36.0.0
	 */
	public function __construct(
		public string $externalId,
		public string $legacyUid,
		public ?string $displayName = null,
		public ?string $identifier = null,
		public ?string $externalRef = null,
		public ?string $home = null,
		public ?string $passwordHash = null,
	) {
	}
}
