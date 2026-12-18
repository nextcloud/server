<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\Conference;

/**
 * One RFC 7986 CONFERENCE property.
 *
 * @experimental 36.0.0
 */
final class ConferenceLink {
	/**
	 * @param non-empty-string $uri e.g. https:, sip: or tel:
	 * @param list<ConferenceFeature> $features
	 * @experimental 36.0.0
	 */
	public function __construct(
		public readonly string $uri,
		public readonly string $label = '',
		public readonly array $features = [],
	) {
	}
}
