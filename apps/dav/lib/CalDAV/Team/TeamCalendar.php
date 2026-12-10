<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Team;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Trashbin\Plugin as TrashbinPlugin;
use Sabre\CalDAV\Calendar;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;

/**
 * A calendar owned by a team, as seen by one of its members.
 *
 * Every member can read and write events. The calendar itself can not be
 * deleted over DAV; it is managed through the team. Calendar properties
 * changed by a member are stored per user by the custom properties backend.
 */
class TeamCalendar extends Calendar {
	public function __construct(
		private readonly CalDavBackend $backend,
		array $calendarInfo,
	) {
		parent::__construct($backend, $calendarInfo);
	}

	public function getTeamId(): string {
		return TeamCalendarHelper::teamIdFromPrincipal((string)$this->getOwner());
	}

	#[\Override]
	public function getOwner() {
		return $this->calendarInfo['{http://owncloud.org/ns}owner-principal'];
	}

	#[\Override]
	public function getACL() {
		$member = $this->calendarInfo['principaluri'];
		return [
			['privilege' => '{DAV:}read', 'principal' => $member, 'protected' => true],
			['privilege' => '{DAV:}read', 'principal' => $member . '/calendar-proxy-read', 'protected' => true],
			['privilege' => '{DAV:}read', 'principal' => $member . '/calendar-proxy-write', 'protected' => true],
			['privilege' => '{DAV:}write', 'principal' => $member, 'protected' => true],
			['privilege' => '{DAV:}write', 'principal' => $member . '/calendar-proxy-write', 'protected' => true],
		];
	}

	#[\Override]
	public function getChildACL() {
		return $this->getACL();
	}

	#[\Override]
	public function propPatch(PropPatch $propPatch) {
	}

	#[\Override]
	public function delete() {
		throw new Forbidden('Team calendars can only be deleted by the team');
	}

	#[\Override]
	public function getChild($name) {
		$object = $this->backend->getCalendarObject($this->calendarInfo['id'], $name);
		if (!$object || isset($object[TrashbinPlugin::PROPERTY_DELETED_AT])) {
			throw new NotFound('Calendar object not found');
		}
		return $this->createObject($object);
	}

	#[\Override]
	public function getChildren() {
		$children = [];
		foreach ($this->backend->getCalendarObjects($this->calendarInfo['id']) as $object) {
			$children[] = $this->createObject($object);
		}
		return $children;
	}

	#[\Override]
	public function getMultipleChildren(array $paths) {
		$children = [];
		foreach ($this->backend->getMultipleCalendarObjects($this->calendarInfo['id'], $paths) as $object) {
			$children[] = $this->createObject($object);
		}
		return $children;
	}

	private function createObject(array $object): TeamCalendarObject {
		$object['acl'] = $this->getChildACL();
		return new TeamCalendarObject($this->backend, $this->calendarInfo, $object);
	}
}
