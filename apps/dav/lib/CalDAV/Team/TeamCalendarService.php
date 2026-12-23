<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Team;

use InvalidArgumentException;
use OCA\DAV\CalDAV\CalDavBackend;
use OCP\Common\Exception\NotPermittedException;
use OCP\Teams\ITeamManager;
use OCP\Teams\TeamMemberRole;
use Sabre\DAV\PropPatch;
use Sabre\DAV\UUIDUtil;

/**
 * Creates, renames and deletes calendars owned by teams.
 *
 * Team calendars are identified by their stored uri, a UUID generated at creation.
 */
class TeamCalendarService {
	private const MAX_NAME_LENGTH = 255;

	public function __construct(
		private readonly CalDavBackend $backend,
		private readonly ITeamManager $teamManager,
	) {
	}

	/**
	 * Whether the user can create, rename and delete the calendars of the team.
	 */
	public function canManage(string $teamId, string $userId): bool {
		$role = $this->teamManager->getMemberRole($teamId, $userId);
		return $role !== null && $role->isAtLeast(TeamMemberRole::Admin);
	}

	/**
	 * @return list<array{id: int, uri: string, displayname: string}>
	 */
	public function getCalendars(string $teamId): array {
		return $this->backend->getCalendarsOwnedByTeam($teamId);
	}

	public function getTeamId(string $uri): ?string {
		return $this->backend->getTeamIdForCalendarUri($uri);
	}

	/**
	 * @return string|null Null when the calendar does not exist or is not owned by a team
	 */
	public function getTeamIdForCalendarId(int $calendarId): ?string {
		$calendar = $this->backend->getCalendarById($calendarId);
		if ($calendar === null || !str_starts_with($calendar['principaluri'], TeamCalendarHelper::PRINCIPAL_PREFIX)) {
			return null;
		}
		return TeamCalendarHelper::teamIdFromPrincipal($calendar['principaluri']);
	}

	/**
	 * @return string The uri of the new calendar
	 * @throws NotPermittedException
	 * @throws InvalidArgumentException
	 */
	public function create(string $teamId, string $name, string $userId): string {
		$this->assertCanManage($teamId, $userId);
		$name = $this->validateName($name);

		$uri = UUIDUtil::getUUID();
		$this->backend->createCalendar(TeamCalendarHelper::PRINCIPAL_PREFIX . $teamId, $uri, [
			'{DAV:}displayname' => $name,
			'components' => 'VEVENT,VTODO',
		]);

		return $uri;
	}

	/**
	 * @return string The validated name
	 * @throws NotPermittedException
	 * @throws InvalidArgumentException
	 */
	public function rename(string $teamId, string $uri, string $name, string $userId): string {
		$this->assertCanManage($teamId, $userId);
		$name = $this->validateName($name);
		$calendarId = $this->getCalendarId($teamId, $uri);

		$propPatch = new PropPatch(['{DAV:}displayname' => $name]);
		$this->backend->updateCalendar($calendarId, $propPatch);
		$propPatch->commit();

		return $name;
	}

	/**
	 * Deletes the calendar permanently.
	 *
	 * @throws NotPermittedException
	 * @throws InvalidArgumentException
	 */
	public function delete(string $teamId, string $uri, string $userId): void {
		$this->assertCanManage($teamId, $userId);
		$this->backend->deleteCalendar($this->getCalendarId($teamId, $uri), true);
	}

	/**
	 * Deletes all calendars of a team permanently, without permission checks.
	 */
	public function deleteAll(string $teamId): void {
		foreach ($this->backend->getCalendarsOwnedByTeam($teamId) as $calendar) {
			$this->backend->deleteCalendar($calendar['id'], true);
		}
	}

	/**
	 * @throws NotPermittedException
	 */
	private function assertCanManage(string $teamId, string $userId): void {
		if (!$this->canManage($teamId, $userId)) {
			throw new NotPermittedException('Only team admins can manage team calendars');
		}
	}

	/**
	 * @throws InvalidArgumentException
	 */
	private function validateName(string $name): string {
		$name = trim($name);
		if ($name === '') {
			throw new InvalidArgumentException('Calendar name must not be empty');
		}
		if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
			throw new InvalidArgumentException('Calendar name is too long');
		}
		return $name;
	}

	/**
	 * @throws InvalidArgumentException When the calendar does not belong to the team
	 */
	private function getCalendarId(string $teamId, string $uri): int {
		$calendar = $this->backend->getCalendarByUri(TeamCalendarHelper::PRINCIPAL_PREFIX . $teamId, $uri);
		if ($calendar === null) {
			throw new InvalidArgumentException('Calendar not found');
		}
		return (int)$calendar['id'];
	}
}
