<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Calendar;

/**
 * ICalendarProvider extension for resolving publicly shared calendars.
 *
 * @since 36.0.0
 */
interface IPublicCalendarProvider extends ICalendarProvider {
	/**
	 * Returns the publicly shared calendar for the given share token, or null
	 * when the token does not belong to an accessible public calendar.
	 *
	 * The returned calendar represents unauthenticated public access and must
	 * not expose information or operations unavailable through the public link.
	 *
	 * @since 36.0.0
	 */
	public function getCalendarByPublicToken(string $token): ?ICalendar;
}
