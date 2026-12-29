<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\OnlineMeeting;

/**
 * @experimental 36.0.0
 */
final class OnlineMeeting {
	/**
	 * @param non-empty-string $id The provider's identifier of the meeting, not its join URL. The provider must be able to find it from any of its links
	 * @param non-empty-list<JoinLink> $links The first link is the one to join from a browser. Every attendee sees all links: no host or moderator links
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $id,
		public readonly array $links,
	) {
	}
}
