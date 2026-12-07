<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV;

use OCP\IAppConfig;
use OCP\IUserManager;
use Sabre\Uri;

class PublicCalendarAccess {
	public function __construct(
		private IAppConfig $appConfig,
		private IUserManager $userManager,
	) {
	}

	public function areLinksAllowed(): bool {
		return $this->appConfig->getValueBool('core', 'shareapi_allow_links', true);
	}

	/**
	 * Checks if a public calendar should be visible based on the configuration
	 * of the `hide_disabled_user_shares` setting within `files_sharing` and the
	 * status of the owning user.
	 */
	public function isOwnerVisible(string $principalUri): bool {
		$hideCalendarsOfDisabledUsers = $this->appConfig->getValueBool(
			'files_sharing', 'hide_disabled_user_shares', true
		);

		if (!$hideCalendarsOfDisabledUsers) {
			return true;
		}

		[$prefix, $name] = Uri\split($principalUri);
		if ($prefix !== 'principals/users') {
			return true;
		}

		return $this->userManager->get((string)$name)?->isEnabled() !== false;
	}
}
