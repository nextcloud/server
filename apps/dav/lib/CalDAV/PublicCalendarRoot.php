<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\CalDAV;

use OCP\IConfig;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Collection;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAVACL\ACLTrait;
use Sabre\DAVACL\IACL;

class PublicCalendarRoot extends Collection implements IACL {
	use ACLTrait;

	public function __construct(
		protected CalDavBackend $caldavBackend,
		protected IL10N $l10n,
		protected IConfig $config,
		private PublicCalendarAccess $publicCalendarAccess,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'public-calendars';
	}

	#[\Override]
	public function getChild($name): PublicCalendar {
		// Sharing via link is allowed by default, but if the option is set it should be checked.
		if (!$this->publicCalendarAccess->areLinksAllowed()) {
			throw new \Sabre\DAV\Exception\Forbidden();
		}
		$calendar = $this->caldavBackend->getPublicCalendar($name);
		if (!$this->validateVisibility((string)$calendar['principaluri'])) {
			throw new NotFound('Node with name \'' . $name . '\' could not be found');
		}
		return new PublicCalendar($this->caldavBackend, $calendar, $this->l10n, $this->config, $this->logger);
	}

	#[\Override]
	public function getChildren(): array {
		return [];
	}

	#[\Override]
	public function getACL(): array {
		return [
			[
				'privilege' => '{DAV:}read',
				'principal' => '{DAV:}all',
				'protected' => true,
			],
		];
	}

	/**
	 * Checks if the public calendar should be visible or not, based on
	 * the configuration of the `hide_disabled_user_shares` setting within
	 * `files_sharing` and the status of the owning user (disabled or not).
	 */
	private function validateVisibility(string $principalUri): bool {
		return $this->publicCalendarAccess->isOwnerVisible($principalUri);
	}
}
