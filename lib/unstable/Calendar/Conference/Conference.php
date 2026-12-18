<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\Conference;

/**
 * @experimental 36.0.0
 */
final class Conference {
	/**
	 * @param non-empty-string $id The provider's identifier of the meeting, not its join URL
	 * @param non-empty-list<ConferenceLink> $links The first link is the one to join from a browser
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $id,
		public readonly array $links,
	) {
	}
}
