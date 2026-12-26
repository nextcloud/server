<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\Conference;

/**
 * An existing meeting a user can link to another event
 *
 * @experimental 36.0.0
 */
final class ConferenceRoom {
	/**
	 * @param non-empty-string $id The provider's identifier of the meeting, as in {@see Conference::$id}
	 * @param string $name Shown to the user when picking the meeting
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $name,
	) {
	}
}
