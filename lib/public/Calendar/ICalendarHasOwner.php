<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Calendar;

/**
 * ICalendar interface extension to expose the calendar owner's principal.
 *
 * @since 36.0.0
 */
interface ICalendarHasOwner {
	/**
	 * Returns the principal URI of the calendar owner.
	 *
	 * For shared or publicly shared calendars, this can differ from the principal
	 * for which the calendar instance was obtained.
	 *
	 * @since 36.0.0
	 */
	public function getOwnerPrincipalUri(): string;
}
