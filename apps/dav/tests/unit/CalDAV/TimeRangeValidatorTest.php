<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV;

use DateTimeImmutable;
use OCA\DAV\CalDAV\TimeRangeValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\CalDAV\CalendarQueryValidator;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\MaxInstancesExceededException;
use Test\TestCase;

class TimeRangeValidatorTest extends TestCase {
	private const BERLIN = ';TZID=Europe/Berlin:';

	public static function seriesProvider(): array {
		$weekly = ['DTSTART' . self::BERLIN . '20180305T090000', 'DTEND' . self::BERLIN . '20180305T100000'];
		return [
			// 2026-12-07 is a Monday
			'weekly' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20261207T000000Z', '20261208T000000Z', true],
			'weekly, other day' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20261208T000000Z', '20261214T000000Z', false],
			'weekly, range ends at the start' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20261207T000000Z', '20261207T080000Z', false],
			'weekly, range starts at the end' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20261207T090000Z', '20261207T120000Z', false],
			'weekly, range during the event' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20261207T083000Z', '20261207T084000Z', true],
			'weekly, summer time' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20260706T070000Z', '20260706T071500Z', true],
			'weekly, excluded' => [[...$weekly, 'RRULE:FREQ=WEEKLY', 'EXDATE' . self::BERLIN . '20261207T090000'], '20261207T000000Z', '20261208T000000Z', false],
			'every second week' => [[...$weekly, 'RRULE:FREQ=WEEKLY;INTERVAL=2'], '20261207T000000Z', '20261208T000000Z', false],
			'every second week, next week' => [[...$weekly, 'RRULE:FREQ=WEEKLY;INTERVAL=2'], '20261214T000000Z', '20261215T000000Z', true],
			'several days' => [[...$weekly, 'RRULE:FREQ=WEEKLY;BYDAY=MO,WE'], '20261209T000000Z', '20261210T000000Z', true],
			'every second week from Sunday on' => [[...$weekly, 'RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,MO;WKST=SU'], '20261213T000000Z', '20261214T000000Z', true],
			'every second week until Sunday' => [[...$weekly, 'RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,MO;WKST=MO'], '20261213T000000Z', '20261214T000000Z', false],
			'first instance is not part of the rule' => [[...$weekly, 'RRULE:FREQ=WEEKLY;BYDAY=WE'], '20261207T000000Z', '20261208T000000Z', false],
			'long event' => [['DTSTART:20180305T090000Z', 'DURATION:P3D', 'RRULE:FREQ=WEEKLY'], '20261210T000000Z', '20261210T010000Z', true],
			'long event, clock is set back' => [['DTSTART' . self::BERLIN . '20250113T090000', 'DTEND' . self::BERLIN . '20250120T090000', 'RRULE:FREQ=WEEKLY;INTERVAL=2'], '20261026T071500Z', '20261026T074500Z', true],
			'no duration' => [['DTSTART:20180305T090000Z', 'RRULE:FREQ=WEEKLY'], '20261207T090000Z', '20261207T100000Z', false],
			'every third day' => [['DTSTART:20180305T090000Z', 'DTEND:20180305T100000Z', 'RRULE:FREQ=DAILY;INTERVAL=3'], '20261203T000000Z', '20261204T000000Z', true],
			'every third day, next day' => [['DTSTART:20180305T090000Z', 'DTEND:20180305T100000Z', 'RRULE:FREQ=DAILY;INTERVAL=3'], '20261204T000000Z', '20261205T000000Z', false],
			'time that does not exist on one day' => [['DTSTART' . self::BERLIN . '20180305T023000', 'DTEND' . self::BERLIN . '20180305T024500', 'RRULE:FREQ=DAILY'], '20260331T003000Z', '20260331T004000Z', true],
			'time zone given as an offset' => [['DTSTART;TZID=GMT+0530:20180305T090000', 'DTEND;TZID=GMT+0530:20180305T100000', 'RRULE:FREQ=WEEKLY'], '20261207T030000Z', '20261207T050000Z', true],
			'all day' => [['DTSTART;VALUE=DATE:20180305', 'RRULE:FREQ=WEEKLY'], '20261207T230000Z', '20261208T000000Z', true],
			'all day, next day' => [['DTSTART;VALUE=DATE:20180305', 'RRULE:FREQ=WEEKLY'], '20261208T000000Z', '20261209T000000Z', false],
			'time in a value of the type DATE' => [['DTSTART;VALUE=DATE:20180305T120000', 'DTEND;VALUE=DATE:20180305T130000', 'RRULE:FREQ=WEEKLY'], '20261207T120000Z', '20261207T130000Z', true],
			'second start in another format' => [['DTSTART' . self::BERLIN . '20180305T090000,20180305T090000Z', 'DTEND' . self::BERLIN . '20180305T100000', 'RRULE:FREQ=WEEKLY'], '20261207T080000Z', '20261207T083000Z', true],
			'starts in the range' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20180301T000000Z', '20180401T000000Z', true],
			'before the first instance' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '20180201T000000Z', '20180301T000000Z', false],
			'range starts at the smallest timestamp' => [[...$weekly, 'RRULE:FREQ=WEEKLY'], '@' . (PHP_INT_MIN + 1), '20270101T000000Z', true],
			'range ends at the largest timestamp' => [['DTSTART:19600104T090000Z', 'RRULE:FREQ=WEEKLY'], '20200101T000000Z', '@' . PHP_INT_MAX, true],
			'limited' => [[...$weekly, 'RRULE:FREQ=WEEKLY;COUNT=10'], '20261207T000000Z', '20261208T000000Z', false],
			'monthly' => [[...$weekly, 'RRULE:FREQ=MONTHLY'], '20261205T000000Z', '20261206T000000Z', true],
		];
	}

	#[DataProvider('seriesProvider')]
	public function testSeries(array $lines, string $start, string $end, bool $expected): void {
		$this->assertSame($expected, $this->validate(new TimeRangeValidator(), $lines, $start, $end));
		$this->assertSame($expected, $this->validate(new CalendarQueryValidator(), $lines, $start, $end), 'Sabre has a different result');
	}

	public function testTooManyInstances(): void {
		$this->expectException(MaxInstancesExceededException::class);

		$this->validate(new TimeRangeValidator(), ['DTSTART:20100101T090000Z', 'RRULE:FREQ=DAILY'], '20261201T000000Z', '20270101T000000Z');
	}

	private function validate(CalendarQueryValidator $validator, array $lines, string $start, string $end): bool {
		$calendar = Reader::read(implode("\r\n", [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Nextcloud//Test//EN',
			'BEGIN:VEVENT',
			'UID:series',
			'DTSTAMP:20180101T000000Z',
			...$lines,
			'END:VEVENT',
			'END:VCALENDAR',
			'',
		]));

		return $validator->validate($calendar, [
			'name' => 'VCALENDAR',
			'prop-filters' => [],
			'comp-filters' => [[
				'name' => 'VEVENT',
				'is-not-defined' => false,
				'prop-filters' => [],
				'comp-filters' => [],
				'time-range' => ['start' => new DateTimeImmutable($start), 'end' => new DateTimeImmutable($end)],
			]],
		]);
	}
}
