<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV;

use DateTimeInterface;
use DateTimeZone;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime;
use Sabre\VObject\Property\ICalendar\Duration;
use Sabre\VObject\Property\ICalendar\Recur;
use Sabre\VObject\Settings;

/**
 * Sabre always walks through all instances of a series, starting with the
 * first one. This class moves the start of a series closer to the time range
 * that is needed.
 */
class SeriesShortener {
	private const MAX_ATTEMPTS = 5;

	/**
	 * Changes the event so that its series starts shortly before a time range
	 *
	 * The instances in the time range stay the same. The first instance of the
	 * changed event may be one that is not part of the original series, but it
	 * ends before the time range. Only daily and weekly series without an end
	 * are changed.
	 *
	 * @param DateTimeZone $timeZone the time zone for dates that have none
	 */
	public function shorten(VEvent $event, DateTimeInterface $rangeStart, DateTimeInterface $rangeEnd, DateTimeZone $timeZone): void {
		$rule = $event->select('RRULE')[0] ?? null;
		$start = $event->select('DTSTART')[0] ?? null;
		if (!$rule instanceof Recur || !$start instanceof DateTime || isset($event->RDATE) || isset($event->{'RECURRENCE-ID'})) {
			return;
		}
		$cycle = $this->getCycle($rule);
		if ($cycle === null) {
			return;
		}
		[$daysPerCycle, $instancesPerCycle] = $cycle;

		$end = $event->select('DTEND')[0] ?? null;
		$firstStart = $start->getDateTime($timeZone);
		$firstEnd = $end instanceof DateTime ? $end->getDateTime($timeZone) : null;
		$duration = $this->getDuration($event, $timeZone);
		$secondsPerCycle = 86400 * $daysPerCycle;
		$cycles = (int)(($rangeStart->getTimestamp() - $duration - $firstStart->getTimestamp()) / $secondsPerCycle) - 1;
		if ($duration < 0 || $cycles < 1) {
			return;
		}

		// Sabre rejects a series with too many instances, this must not change
		$maxCycles = (int)(($rangeEnd->getTimestamp() - $firstStart->getTimestamp()) / $secondsPerCycle) + 2;
		if (Settings::$maxRecurrences !== -1 && $maxCycles * $instancesPerCycle >= Settings::$maxRecurrences) {
			return;
		}

		// A change of the clock can move the start or change the duration
		for ($attempt = 0; $attempt < self::MAX_ATTEMPTS && $cycles > 0; $attempt++, $cycles--) {
			$newStart = $firstStart->modify('+' . ($cycles * $daysPerCycle) . ' days');
			$this->setDateTime($start, $newStart);
			if ($end instanceof DateTime && $firstEnd !== null) {
				$this->setDateTime($end, $firstEnd->setTimestamp($newStart->getTimestamp() + $duration));
			}
			if ($start->getDateTime($timeZone)->format('His') === $firstStart->format('His')
				&& $this->getDuration($event, $timeZone) === $duration) {
				return;
			}
		}

		$this->setDateTime($start, $firstStart);
		if ($end instanceof DateTime && $firstEnd !== null) {
			$this->setDateTime($end, $firstEnd);
		}
	}

	/**
	 * Sets the first value of a date property and keeps its format, the other
	 * values and the parameters
	 *
	 * @param DateTimeInterface $dateTime the new value in the time zone of the property
	 */
	private function setDateTime(DateTime $property, DateTimeInterface $dateTime): void {
		$values = $property->getParts();
		$format = match (true) {
			!str_contains($values[0], 'T') => 'Ymd',
			str_ends_with($values[0], 'Z') => 'Ymd\THis\Z',
			default => 'Ymd\THis',
		};
		$values[0] = $dateTime->format($format);
		$property->setValue($values);
	}

	/**
	 * @return array{int, int}|null days after which the rule repeats and the
	 *                              number of instances in this time
	 */
	private function getCycle(Recur $rule): ?array {
		$parts = array_change_key_case($rule->getParts(), CASE_UPPER);
		$interval = (int)($parts['INTERVAL'] ?? 1);
		if ($interval < 1 || $interval > intdiv(PHP_INT_MAX, 7 * 86400) || array_diff_key($parts, ['FREQ' => true, 'INTERVAL' => true, 'BYDAY' => true, 'WKST' => true]) !== []) {
			return null;
		}

		$frequency = strtoupper((string)($parts['FREQ'] ?? ''));
		if ($frequency === 'WEEKLY') {
			return [7 * $interval, max(1, count((array)($parts['BYDAY'] ?? [])))];
		}
		if ($frequency === 'DAILY' && !isset($parts['BYDAY'])) {
			return [$interval, 1];
		}
		return null;
	}

	/**
	 * @return int the duration of each instance in seconds
	 */
	private function getDuration(VEvent $event, DateTimeZone $timeZone): int {
		$property = $event->select('DTSTART')[0] ?? null;
		if (!$property instanceof DateTime) {
			return 0;
		}
		$start = $property->getDateTime($timeZone);
		$end = $event->select('DTEND')[0] ?? null;
		if ($end instanceof DateTime) {
			return $end->getDateTime($timeZone)->getTimestamp() - $start->getTimestamp();
		}
		$duration = $event->select('DURATION')[0] ?? null;
		if ($duration instanceof Duration) {
			return $start->add($duration->getDateInterval())->getTimestamp() - $start->getTimestamp();
		}
		return $property->hasTime() ? 0 : 86400;
	}
}
