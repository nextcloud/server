<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Team;

use OCA\DAV\CalDAV\CalDavBackend;
use Sabre\CalDAV\CalendarObject;

/**
 * An object in a team calendar. Team calendars have no trash bin, so
 * deleting an object removes it permanently.
 */
class TeamCalendarObject extends CalendarObject {
	public function __construct(
		private readonly CalDavBackend $backend,
		array $calendarInfo,
		array $objectData,
	) {
		parent::__construct($backend, $calendarInfo, $objectData);
	}

	#[\Override]
	public function getOwner() {
		return $this->calendarInfo['{http://owncloud.org/ns}owner-principal'];
	}

	#[\Override]
	public function delete() {
		$this->backend->deleteCalendarObject(
			$this->calendarInfo['id'],
			$this->objectData['uri'],
			CalDavBackend::CALENDAR_TYPE_CALENDAR,
			true,
		);
	}
}
