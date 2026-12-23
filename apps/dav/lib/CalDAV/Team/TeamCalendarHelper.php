<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Team;

/**
 * Naming conventions shared by the storage and node layers of team calendars.
 */
final class TeamCalendarHelper {
	/** Prefix of the calendar uri in a member's calendar home */
	public const URI_PREFIX = 'team--';
	public const PRINCIPAL_PREFIX = 'principals/circles/';
	public const PROPERTY_TEAM_ID = '{http://nextcloud.com/ns}team-id';

	public static function isTeamCalendar(array $calendarInfo): bool {
		$owner = $calendarInfo['{http://owncloud.org/ns}owner-principal'] ?? null;
		return is_string($owner) && str_starts_with($owner, self::PRINCIPAL_PREFIX);
	}

	public static function isTeamCalendarUri(string $calendarUri): bool {
		return str_starts_with($calendarUri, self::URI_PREFIX);
	}

	public static function teamIdFromPrincipal(string $principalUri): string {
		return substr($principalUri, strlen(self::PRINCIPAL_PREFIX));
	}
}
