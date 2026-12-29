<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\OnlineMeeting;

/**
 * The event a meeting is created for.
 *
 * @experimental 36.0.0
 */
final class MeetingDetails {
	/**
	 * @param ?\DateTimeImmutable $start In the event's time zone
	 * @param ?\DateTimeImmutable $end In the event's time zone, exclusive like the iCalendar DTEND
	 * @param ?string $preset Id of one of the provider's presets, null for its default
	 * @param bool $allDay Start and end are midnight of the first and the day after the last day
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $title,
		public readonly ?\DateTimeImmutable $start = null,
		public readonly ?\DateTimeImmutable $end = null,
		public readonly ?string $preset = null,
		public readonly bool $allDay = false,
	) {
	}
}
