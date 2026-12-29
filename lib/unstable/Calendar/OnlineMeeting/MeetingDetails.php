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
	 * @param ?string $preset Id of one of the provider's presets, null for its default
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $title,
		public readonly ?\DateTimeImmutable $start = null,
		public readonly ?\DateTimeImmutable $end = null,
		public readonly ?string $preset = null,
	) {
	}
}
