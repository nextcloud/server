<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\Conference;

/**
 * The event a conference is created for.
 *
 * @experimental 36.0.0
 */
final class ConferenceDetails {
	/**
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $title,
		public readonly ?\DateTimeImmutable $start = null,
		public readonly ?\DateTimeImmutable $end = null,
	) {
	}
}
