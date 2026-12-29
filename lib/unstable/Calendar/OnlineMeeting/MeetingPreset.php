<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\OnlineMeeting;

/**
 * A kind of meeting the user can create, e.g. a webinar
 *
 * @experimental 36.0.0
 */
final class MeetingPreset {
	/**
	 * @param non-empty-string $id Must not change when the preset is renamed or edited
	 * @param non-empty-string $name
	 * @param ?MeetingVisibility $visibility Who can join, null if the provider cannot guarantee either
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly string $description = '',
		public readonly ?MeetingVisibility $visibility = null,
	) {
	}
}
