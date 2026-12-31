<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV;

use Sabre\CalDAV\CalendarQueryValidator;
use Sabre\VObject\Component\VEvent;

/**
 * Same results as the validator of Sabre, but faster for old series
 */
class TimeRangeValidator extends CalendarQueryValidator {
	public function __construct(
		private readonly SeriesShortener $seriesShortener = new SeriesShortener(),
	) {
	}

	#[\Override]
	protected function validateTimeRange($component, $start, $end) {
		if ($component instanceof VEvent && isset($component->RRULE) && $start !== null && $end !== null) {
			$series = clone $component;
			try {
				$this->seriesShortener->shorten($series, $start, $end, $start->getTimezone());

				return parent::validateTimeRange($series, $start, $end);
			} finally {
				$series->destroy();
			}
		}

		return parent::validateTimeRange($component, $start, $end);
	}
}
