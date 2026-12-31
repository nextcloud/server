<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV;

use DateTimeImmutable;
use DateTimeZone;
use OCA\DAV\CalDAV\SeriesShortener;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Test\TestCase;

class SeriesShortenerTest extends TestCase {
	private const START = '20261201T000000Z';
	private const END = '20270101T000000Z';

	public static function shortenedProvider(): array {
		return [
			'weekly' => [['DTSTART:20180305T090000Z', 'DTEND:20180305T100000Z', 'RRULE:FREQ=WEEKLY'], '20261123T090000Z'],
			'every second week' => [['DTSTART:20180305T090000Z', 'DTEND:20180305T100000Z', 'RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,FR'], '20261116T090000Z'],
			'time zone' => [['DTSTART;TZID=Europe/Berlin:20180705T090000', 'DTEND;TZID=Europe/Berlin:20180705T100000', 'RRULE:FREQ=WEEKLY'], '20261119T090000'],
			'end in another time zone' => [['DTSTART;TZID=Europe/Berlin:20180705T090000', 'DTEND;TZID=America/New_York:20180705T100000', 'RRULE:FREQ=WEEKLY'], '20261119T090000'],
			'daily with a duration' => [['DTSTART:20180305T090000Z', 'DURATION:PT1H', 'RRULE:FREQ=DAILY'], '20261129T090000Z'],
			'all day' => [['DTSTART;VALUE=DATE:20180305', 'RRULE:FREQ=WEEKLY'], '20261123'],
		];
	}

	#[DataProvider('shortenedProvider')]
	public function testKeepsTheInstancesInTheRange(array $lines, string $expectedStart): void {
		$original = $this->createCalendar($lines);
		$shortened = $this->createCalendar($lines);

		$this->shorten($shortened);

		$this->assertSame($expectedStart, (string)$shortened->VEVENT->DTSTART);
		$expanded = $this->expand($shortened);
		$this->assertStringContainsString('BEGIN:VEVENT', $expanded);
		$this->assertSame($this->expand($original), $expanded);
	}

	public static function unchangedProvider(): array {
		return [
			'single event' => [['DTSTART:20261205T090000Z', 'DTEND:20261205T100000Z']],
			'starts in the range' => [['DTSTART:20261205T090000Z', 'RRULE:FREQ=WEEKLY']],
			'monthly' => [['DTSTART:20180305T090000Z', 'RRULE:FREQ=MONTHLY']],
			'days of a daily rule' => [['DTSTART:20180305T090000Z', 'RRULE:FREQ=DAILY;BYDAY=MO']],
			'number of instances' => [['DTSTART:20180305T090000Z', 'RRULE:FREQ=WEEKLY;COUNT=1000']],
			'end date' => [['DTSTART:20180305T090000Z', 'RRULE:FREQ=WEEKLY;UNTIL=20280101T000000Z']],
			'additional dates' => [['DTSTART:20180305T090000Z', 'RRULE:FREQ=WEEKLY', 'RDATE:20261205T090000Z']],
			'more instances than Sabre allows' => [['DTSTART:20100305T090000Z', 'RRULE:FREQ=DAILY']],
			'interval too long to count in seconds' => [['DTSTART:20180305T090000Z', 'RRULE:FREQ=DAILY;INTERVAL=106751991167301']],
			'end before the start' => [['DTSTART:20180305T090000Z', 'DTEND:20180304T090000Z', 'RRULE:FREQ=WEEKLY']],
			'duration that depends on summer time' => [['DTSTART;TZID=Europe/Berlin:20180702T090000', 'DTEND;VALUE=DATE:20180703', 'RRULE:FREQ=WEEKLY']],
		];
	}

	#[DataProvider('unchangedProvider')]
	public function testLeavesOtherEventsUnchanged(array $lines): void {
		$calendar = $this->createCalendar($lines);
		$before = $calendar->serialize();

		$this->shorten($calendar);

		$this->assertSame($before, $calendar->serialize());
	}

	public function testChangedAndExcludedInstances(): void {
		$lines = ['DTSTART:20180305T090000Z', 'DTEND:20180305T100000Z', 'RRULE:FREQ=WEEKLY', 'EXDATE:20261214T090000Z'];
		$changes = [
			// moved from 2026-12-07 to 2026-12-08, and from an old date into the range
			['RECURRENCE-ID:20261207T090000Z', 'DTSTART:20261208T110000Z', 'DTEND:20261208T120000Z'],
			['RECURRENCE-ID:20200106T090000Z', 'DTSTART:20261209T110000Z', 'DTEND:20261209T120000Z'],
		];
		$shortened = $this->createCalendar($lines, ...$changes);

		$this->shorten($shortened);

		$this->assertSame('20261123T090000Z', (string)$shortened->VEVENT[0]->DTSTART);
		$this->assertSame('20261208T110000Z', (string)$shortened->VEVENT[1]->DTSTART);
		$expanded = $this->expand($shortened);
		$this->assertSame(4, substr_count($expanded, 'BEGIN:VEVENT'));
		$this->assertSame($this->expand($this->createCalendar($lines, ...$changes)), $expanded);
	}

	/**
	 * Sunday 2026-03-29 02:30 does not exist in Berlin
	 */
	public function testAvoidsATimeThatDoesNotExist(): void {
		$calendar = $this->createCalendar(['DTSTART;TZID=Europe/Berlin:20180304T023000', 'RRULE:FREQ=WEEKLY']);

		(new SeriesShortener())->shorten($calendar->VEVENT, new DateTimeImmutable('20260405T120000Z'), new DateTimeImmutable('20260501T000000Z'), new DateTimeZone('UTC'));

		$this->assertSame('20260322T023000', (string)$calendar->VEVENT->DTSTART);
	}

	private function shorten(VCalendar $calendar): void {
		foreach ($calendar->select('VEVENT') as $event) {
			(new SeriesShortener())->shorten($event, new DateTimeImmutable(self::START), new DateTimeImmutable(self::END), new DateTimeZone('UTC'));
		}
	}

	private function expand(VCalendar $calendar): string {
		return $calendar->expand(new DateTimeImmutable(self::START), new DateTimeImmutable(self::END))->serialize();
	}

	private function createCalendar(array ...$events): VCalendar {
		$lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Nextcloud//Test//EN'];
		foreach ($events as $event) {
			array_push($lines, 'BEGIN:VEVENT', 'UID:series', 'DTSTAMP:20180101T000000Z', ...$event);
			$lines[] = 'END:VEVENT';
		}
		$lines[] = 'END:VCALENDAR';

		return Reader::read(implode("\r\n", $lines) . "\r\n");
	}
}
