<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Reminder;

use DateTime;
use DateTimeZone;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Reminder\Backend;
use OCA\DAV\CalDAV\Reminder\INotificationProvider;
use OCA\DAV\CalDAV\Reminder\NotificationProviderManager;
use OCA\DAV\CalDAV\Reminder\ReminderService;
use OCA\DAV\Connector\Sabre\Principal;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ReminderServiceTest extends TestCase {
	private Backend&MockObject $backend;
	private NotificationProviderManager&MockObject $notificationProviderManager;
	private IUserManager&MockObject $userManager;
	private IGroupManager&MockObject $groupManager;
	private CalDavBackend&MockObject $caldavBackend;
	private ITimeFactory&MockObject $timeFactory;
	private IConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;
	private Principal&MockObject $principalConnector;
	private ReminderService $reminderService;

	public const CALENDAR_DATA = <<<EOD
BEGIN:VCALENDAR
PRODID:-//Nextcloud calendar v1.6.4
BEGIN:VEVENT
CREATED:20160602T133732
DTSTAMP:20160602T133732
LAST-MODIFIED:20160602T133732
UID:wej2z68l9h
SUMMARY:Test Event
LOCATION:Somewhere ...
DESCRIPTION:maybe ....
DTSTART;TZID=Europe/Berlin;VALUE=DATE:20160609
DTEND;TZID=Europe/Berlin;VALUE=DATE:20160610
BEGIN:VALARM
ACTION:EMAIL
TRIGGER:-PT15M
END:VALARM
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER;VALUE=DATE-TIME:20160608T000000Z
END:VALARM
END:VEVENT
END:VCALENDAR
EOD;

	public const CALENDAR_DATA_REPEAT = <<<EOD
BEGIN:VCALENDAR
PRODID:-//Nextcloud calendar v1.6.4
BEGIN:VEVENT
CREATED:20160602T133732
DTSTAMP:20160602T133732
LAST-MODIFIED:20160602T133732
UID:wej2z68l9h
SUMMARY:Test Event
LOCATION:Somewhere ...
DESCRIPTION:maybe ....
DTSTART;TZID=Europe/Berlin;VALUE=DATE:20160609
DTEND;TZID=Europe/Berlin;VALUE=DATE:20160610
BEGIN:VALARM
ACTION:EMAIL
TRIGGER:-PT15M
REPEAT:4
DURATION:PT2M
END:VALARM
END:VEVENT
END:VCALENDAR
EOD;

	public const CALENDAR_DATA_RECURRING = <<<EOD
BEGIN:VCALENDAR
PRODID:-//Nextcloud calendar v1.6.4
BEGIN:VEVENT
CREATED:20160602T133732
DTSTAMP:20160602T133732
LAST-MODIFIED:20160602T133732
UID:wej2z68l9h
SUMMARY:Test Event
LOCATION:Somewhere ...
DESCRIPTION:maybe ....
DTSTART;TZID=Europe/Berlin;VALUE=DATE:20160609
DTEND;TZID=Europe/Berlin;VALUE=DATE:20160610
RRULE:FREQ=WEEKLY
BEGIN:VALARM
ACTION:EMAIL
TRIGGER:-PT15M
END:VALARM
BEGIN:VALARM
ACTION:EMAIL
TRIGGER:-P8D
END:VALARM
END:VEVENT
END:VCALENDAR
EOD;

	public const CALENDAR_DATA_RECURRING_REPEAT = <<<EOD
BEGIN:VCALENDAR
PRODID:-//Nextcloud calendar v1.6.4
BEGIN:VEVENT
CREATED:20160602T133732
DTSTAMP:20160602T133732
LAST-MODIFIED:20160602T133732
UID:wej2z68l9h
SUMMARY:Test Event
LOCATION:Somewhere ...
DESCRIPTION:maybe ....
DTSTART;TZID=Europe/Berlin;VALUE=DATE:20160609
DTEND;TZID=Europe/Berlin;VALUE=DATE:20160610
RRULE:FREQ=WEEKLY
BEGIN:VALARM
ACTION:EMAIL
TRIGGER:-PT15M
REPEAT:4
DURATION:PT2M
END:VALARM
BEGIN:VALARM
ACTION:EMAIL
TRIGGER:-P8D
END:VALARM
END:VEVENT
END:VCALENDAR
EOD;

	public const CALENDAR_DATA_NO_ALARM = <<<EOD
BEGIN:VCALENDAR
PRODID:-//Nextcloud calendar v1.6.4
BEGIN:VEVENT
CREATED:20160602T133732
DTSTAMP:20160602T133732
LAST-MODIFIED:20160602T133732
UID:wej2z68l9h
SUMMARY:Test Event
LOCATION:Somewhere ...
DESCRIPTION:maybe ....
DTSTART;TZID=Europe/Berlin;VALUE=DATE:20160609
DTEND;TZID=Europe/Berlin;VALUE=DATE:20160610
END:VEVENT
END:VCALENDAR
EOD;

	private const string CALENDAR_DATA_ONE_TIME = <<<EOD
BEGIN:VCALENDAR
PRODID:-//IDN nextcloud.com//Calendar app 4.3.0-alpha.0//EN
CALSCALE:GREGORIAN
VERSION:2.0
BEGIN:VEVENT
CREATED:20230203T154600Z
DTSTAMP:20230203T154602Z
LAST-MODIFIED:20230203T154602Z
SEQUENCE:2
UID:f6a565b6-f9a8-4d1e-9d01-c8dcbe716b7e
DTSTART;TZID=Europe/Vienna:20230204T090000
DTEND;TZID=Europe/Vienna:20230204T120000
STATUS:CONFIRMED
SUMMARY:TEST
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER;RELATED=START:-PT1H
END:VALARM
END:VEVENT
BEGIN:VTIMEZONE
TZID:Europe/Vienna
BEGIN:DAYLIGHT
TZOFFSETFROM:+0100
TZOFFSETTO:+0200
TZNAME:CEST
DTSTART:19700329T020000
RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU
END:DAYLIGHT
BEGIN:STANDARD
TZOFFSETFROM:+0200
TZOFFSETTO:+0100
TZNAME:CET
DTSTART:19701025T030000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
END:STANDARD
END:VTIMEZONE
END:VCALENDAR
EOD;

	private const string CALENDAR_DATA_ALL_DAY = <<<EOD
BEGIN:VCALENDAR
PRODID:-//IDN nextcloud.com//Calendar app 4.3.0-alpha.0//EN
CALSCALE:GREGORIAN
VERSION:2.0
BEGIN:VEVENT
CREATED:20230203T113430Z
DTSTAMP:20230203T113432Z
LAST-MODIFIED:20230203T113432Z
SEQUENCE:2
UID:a163a056-ba26-44a2-8080-955f19611a8f
DTSTART;VALUE=DATE:20230204
DTEND;VALUE=DATE:20230205
STATUS:CONFIRMED
SUMMARY:TEST
BEGIN:VALARM
ACTION:EMAIL
TRIGGER;RELATED=START:-PT1H
END:VALARM
END:VEVENT
END:VCALENDAR
EOD;

	private const string PAGO_PAGO_VTIMEZONE_ICS = <<<ICS
BEGIN:VCALENDAR
BEGIN:VTIMEZONE
TZID:Pacific/Pago_Pago
BEGIN:STANDARD
TZOFFSETFROM:-1100
TZOFFSETTO:-1100
TZNAME:SST
DTSTART:19700101T000000
END:STANDARD
END:VTIMEZONE
END:VCALENDAR
ICS;

	private ?string $oldTimezone;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(Backend::class);
		$this->notificationProviderManager = $this->createMock(NotificationProviderManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->caldavBackend = $this->createMock(CalDavBackend::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->principalConnector = $this->createMock(Principal::class);

		$this->caldavBackend->method('getShares')->willReturn([]);

		$this->reminderService = new ReminderService(
			$this->backend,
			$this->notificationProviderManager,
			$this->userManager,
			$this->groupManager,
			$this->caldavBackend,
			$this->timeFactory,
			$this->config,
			$this->logger,
			$this->principalConnector,
		);
	}

	public function testOnCalendarObjectDelete():void {
		$this->backend->expects($this->once())
			->method('cleanRemindersForEvent')
			->with(44);

		$objectData = [
			'id' => '44',
			'component' => 'vevent',
		];

		$this->reminderService->onCalendarObjectDelete($objectData);
	}

	public function testOnCalendarObjectCreateSingleEntry():void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];

		$calls = [
			[1337, 42, 'wej2z68l9h', false, 1465430400, false, '5c70531aab15c92b52518ae10a2f78a4', 'de919af7429d3b5c11e8b9d289b411a6', 'EMAIL', true, 1465429500, false],
			[1337, 42, 'wej2z68l9h', false, 1465430400, false, '5c70531aab15c92b52518ae10a2f78a4', '35b3eae8e792aa2209f0b4e1a302f105', 'DISPLAY', false, 1465344000, false]
		];
		$this->backend->expects($this->exactly(count($calls)))
			->method('insertReminder')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				return 1;
			});

		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->with()
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2016-06-08T00:00:00+00:00'));

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	/**
	 * RFC5545 says DTSTART is REQUIRED, but we have seen event without the prop
	 */
	public function testOnCalendarObjectCreateNoDtstart(): void {
		$calendarData = <<<EOD
BEGIN:VCALENDAR
PRODID:-//Nextcloud calendar v1.6.4
BEGIN:VEVENT
CREATED:20160602T133732
DTSTAMP:20160602T133732
LAST-MODIFIED:20160602T133732
UID:wej2z68l9h
SUMMARY:Test Event
BEGIN:VALARM
ACTION:EMAIL
TRIGGER:-PT15M
END:VALARM
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER;VALUE=DATE-TIME:20160608T000000Z
END:VALARM
END:VEVENT
END:VCALENDAR
EOD;
		$objectData = [
			'calendardata' => $calendarData,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];

		$this->backend->expects($this->never())
			->method('insertReminder');

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testOnCalendarObjectCreateSingleEntryWithRepeat(): void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_REPEAT,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];

		$calls = [
			[1337, 42, 'wej2z68l9h', false, 1465430400, false, '5c70531aab15c92b52518ae10a2f78a4', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1465429500, false],
			[1337, 42, 'wej2z68l9h', false, 1465430400, false, '5c70531aab15c92b52518ae10a2f78a4', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1465429620, true],
			[1337, 42, 'wej2z68l9h', false, 1465430400, false, '5c70531aab15c92b52518ae10a2f78a4', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1465429740, true],
			[1337, 42, 'wej2z68l9h', false, 1465430400, false, '5c70531aab15c92b52518ae10a2f78a4', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1465429860, true],
			[1337, 42, 'wej2z68l9h', false, 1465430400, false, '5c70531aab15c92b52518ae10a2f78a4', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1465429980, true]
		];
		$this->backend->expects($this->exactly(count($calls)))
			->method('insertReminder')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				return 1;
			});

		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->with()
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2016-06-08T00:00:00+00:00'));

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public static function dataRepeatIsBounded(): array {
		return [
			'repeat without duration' => ['REPEAT:9223372036854775807', 1],
			'huge repeat with duration' => ["REPEAT:9223372036854775807\nDURATION:PT2M", 101],
			'repeat above the limit' => ["REPEAT:200\nDURATION:PT2M", 101],
			'repeat at the limit' => ["REPEAT:100\nDURATION:PT2M", 101],
			'duration without repeat' => ['DURATION:PT2M', 1],
		];
	}

	#[DataProvider('dataRepeatIsBounded')]
	public function testOnCalendarObjectCreateRepeatIsBounded(string $repeat, int $expectedReminders): void {
		$objectData = [
			'calendardata' => str_replace("REPEAT:4\nDURATION:PT2M", $repeat, self::CALENDAR_DATA_REPEAT),
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];

		$this->backend->expects($this->exactly($expectedReminders))
			->method('insertReminder')
			->willReturn(1);
		$this->timeFactory->method('getDateTime')
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2016-06-08T00:00:00+00:00'));

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testOnCalendarObjectCreateRecurringEntry(): void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_RECURRING,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];

		$calls = [
			[1337, 42, 'wej2z68l9h', true, 1467244800, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'de919af7429d3b5c11e8b9d289b411a6', 'EMAIL', true, 1467243900, false],
			[1337, 42, 'wej2z68l9h', true, 1467849600, false, 'fbdb2726bc0f7dfacac1d881c1453e20', '8996992118817f9f311ac5cc56d1cc97', 'EMAIL', true, 1467158400, false]
		];
		$this->backend->expects($this->exactly(count($calls)))
			->method('insertReminder')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				return 1;
			});

		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2016-06-29T00:00:00+00:00'));

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testOnCalendarObjectCreateEmpty():void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_NO_ALARM,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];

		$this->backend->expects($this->never())
			->method('insertReminder');

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testOnCalendarObjectCreateAllDayWithNullTimezone(): void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_ALL_DAY,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];
		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->with()
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2023-02-03T13:28:00+00:00'));
		$this->caldavBackend->expects(self::once())
			->method('getCalendarById')
			->with(1337)
			->willReturn([
				'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => null,
			]);

		// One hour before midnight relative to the server's time
		$expectedReminderTimstamp = (new DateTime('2023-02-03T23:00:00'))->getTimestamp();
		$this->backend->expects(self::once())
			->method('insertReminder')
			->with(1337, 42, self::anything(), false, 1675468800, false, self::anything(), self::anything(), 'EMAIL', true, $expectedReminderTimstamp, false);

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testOnCalendarObjectCreateAllDayWithBlankTimezone(): void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_ALL_DAY,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];
		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->with()
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2023-02-03T13:28:00+00:00'));
		$this->caldavBackend->expects(self::once())
			->method('getCalendarById')
			->with(1337)
			->willReturn([
				'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => '',
			]);

		// One hour before midnight relative to the server's time
		$expectedReminderTimstamp = (new DateTime('2023-02-03T23:00:00'))->getTimestamp();
		$this->backend->expects(self::once())
			->method('insertReminder')
			->with(1337, 42, self::anything(), false, 1675468800, false, self::anything(), self::anything(), 'EMAIL', true, $expectedReminderTimstamp, false);

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testOnCalendarObjectCreateAllDayWithTimezone(): void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_ALL_DAY,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];
		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->with()
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2023-02-03T13:28:00+00:00'));
		$this->caldavBackend->expects(self::once())
			->method('getCalendarById')
			->with(1337)
			->willReturn([
				'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => self::PAGO_PAGO_VTIMEZONE_ICS,
			]);

		// One hour before midnight relative to the timezone
		$expectedReminderTimstamp = (new DateTime('2023-02-03T23:00:00', new DateTimeZone('Pacific/Pago_Pago')))->getTimestamp();
		$this->backend->expects(self::once())
			->method('insertReminder')
			->with(1337, 42, 'a163a056-ba26-44a2-8080-955f19611a8f', false, self::anything(), false, self::anything(), self::anything(), 'EMAIL', true, $expectedReminderTimstamp, false);

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testOnCalendarObjectCreateRecurringEntryWithRepeat():void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_RECURRING_REPEAT,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];
		$this->caldavBackend->expects(self::once())
			->method('getCalendarById')
			->with(1337)
			->willReturn([
				'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => null,
			]);

		$calls = [
			[1337, 42, 'wej2z68l9h', true, 1467244800, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467243900, false],
			[1337, 42, 'wej2z68l9h', true, 1467244800, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467244020, true],
			[1337, 42, 'wej2z68l9h', true, 1467244800, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467244140, true],
			[1337, 42, 'wej2z68l9h', true, 1467244800, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467244260, true],
			[1337, 42, 'wej2z68l9h', true, 1467244800, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467244380, true],
			[1337, 42, 'wej2z68l9h', true, 1467849600, false, 'fbdb2726bc0f7dfacac1d881c1453e20', '8996992118817f9f311ac5cc56d1cc97', 'EMAIL', true, 1467158400, false]
		];
		$this->backend->expects($this->exactly(count($calls)))
			->method('insertReminder')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				return 1;
			});

		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->with()
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2016-06-29T00:00:00+00:00'));

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	private const string CUSTOM_VTIMEZONE_ICS = <<<ICS
BEGIN:VTIMEZONE
TZID:Customized Time Zone
BEGIN:STANDARD
DTSTART:16011028T040000
RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10
TZOFFSETFROM:+0300
TZOFFSETTO:+0200
END:STANDARD
BEGIN:DAYLIGHT
DTSTART:16010325T030000
RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=3
TZOFFSETFROM:+0200
TZOFFSETTO:+0300
END:DAYLIGHT
END:VTIMEZONE
ICS;

	public static function provideAlarmTimeZones(): array {
		$cases = [
			'UTC start' => ['DTSTART:20230204T090000Z', 'TRIGGER:-PT1H', '2023-02-04T08:00:00Z'],
			'UTC TZID' => ['DTSTART;TZID=UTC:20230204T090000', 'TRIGGER:-PT1H', '2023-02-04T08:00:00Z'],
			'Etc/UTC TZID' => ['DTSTART;TZID=Etc/UTC:20230204T090000', 'TRIGGER:-PT1H', '2023-02-04T08:00:00Z'],
			'UTC end' => ["DTSTART:20230204T090000Z\nDTEND:20230204T100000Z", 'TRIGGER;RELATED=END:-PT1H', '2023-02-04T09:00:00Z'],
			'UTC duration' => ["DTSTART:20230204T090000Z\nDURATION:PT2H", 'TRIGGER;RELATED=END:-PT1H', '2023-02-04T10:00:00Z'],
			'absolute UTC trigger' => ['DTSTART:20230204T090000', 'TRIGGER;VALUE=DATE-TIME:20230204T080000Z', '2023-02-04T08:00:00Z'],
			'floating start' => ['DTSTART:20230204T090000', 'TRIGGER:-PT1H', '2023-02-04T19:00:00Z'],
			'floating end' => ["DTSTART:20230204T090000\nDTEND:20230204T100000", 'TRIGGER;RELATED=END:-PT1H', '2023-02-04T20:00:00Z'],
			'UTC start floating end' => ["DTSTART:20230204T090000Z\nDTEND:20230204T100000", 'TRIGGER;RELATED=END:-PT1H', '2023-02-04T20:00:00Z'],
			'floating start UTC end' => ["DTSTART:20230204T090000\nDTEND:20230204T100000Z", 'TRIGGER;RELATED=END:-PT1H', '2023-02-04T09:00:00Z'],
			'floating duration' => ["DTSTART:20230204T090000\nDURATION:PT2H", 'TRIGGER;RELATED=END:-PT1H', '2023-02-04T21:00:00Z'],
			'all-day start' => ['DTSTART;VALUE=DATE:20230204', 'TRIGGER:-PT1H', '2023-02-04T10:00:00Z'],
			'explicit event timezone' => ['DTSTART;TZID=Europe/Vienna:20230204T090000', 'TRIGGER:-PT1H', '2023-02-04T07:00:00Z'],
			'Windows event timezone' => ['DTSTART;TZID=Belarus Standard Time:20230204T090000', 'TRIGGER:-PT1H', '2023-02-04T05:00:00Z'],
			'expired UTC alarm' => ['DTSTART:20230204T090000Z', 'TRIGGER:-PT1H', null, '2023-02-04T08:30:00Z'],
			'floating recurrence exception' => ["DTSTART:20230204T090000\nRECURRENCE-ID:20230204T090000",
				'TRIGGER:-PT1H', '2023-02-04T19:00:00Z', '2023-02-04T10:00:00Z', true],
			'expired floating master' => ['DTSTART:20230204T090000', 'TRIGGER:-PT1H',
				null, '2023-02-04T07:00:00Z', false, 'Europe/Helsinki'],
			'expired floating exception' => ["DTSTART:20230204T090000\nRECURRENCE-ID:20230204T090000",
				'TRIGGER:-PT1H', null, '2023-02-04T07:00:00Z', true, 'Europe/Helsinki'],
			'expired UTC exception' => ["DTSTART:20230204T090000Z\nRECURRENCE-ID:20230204T090000Z",
				'TRIGGER:-PT1H', null, '2023-02-04T08:30:00Z', true],
		];
		foreach (['Europe/Kiev', 'Customized Time Zone', 'Unresolvable Time Zone'] as $timeZone) {
			$cases[$timeZone] = ["DTSTART;TZID=$timeZone:20230204T090000", 'TRIGGER:-PT1H',
				'2023-02-04T06:00:00Z', '2023-02-03T00:00:00Z', false, 'Europe/Helsinki',
				$timeZone === 'Customized Time Zone' ? self::CUSTOM_VTIMEZONE_ICS : ''];
		}
		return $cases;
	}

	#[DataProvider('provideAlarmTimeZones')]
	public function testOnCalendarObjectCreatePreservesExplicitAlarmTimeZone(
		string $eventTimes,
		string $trigger,
		?string $expectedTime,
		string $now = '2023-02-03T00:00:00Z',
		bool $isException = false,
		string $calendarTimeZone = 'Pacific/Pago_Pago',
		string $timeZones = '',
	): void {
		$calendarData = <<<ICS
BEGIN:VCALENDAR
VERSION:2.0
$timeZones
BEGIN:VEVENT
UID:timezone-test
$eventTimes
BEGIN:VALARM
ACTION:DISPLAY
$trigger
END:VALARM
END:VEVENT
END:VCALENDAR
ICS;
		$this->caldavBackend->method('getCalendarById')->willReturn([
			'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => "BEGIN:VCALENDAR\nBEGIN:VTIMEZONE\nTZID:$calendarTimeZone\nEND:VTIMEZONE\nEND:VCALENDAR",
		]);
		$this->timeFactory->method('getDateTime')->willReturn(new DateTime($now));
		if ($expectedTime === null) {
			$this->backend->expects(self::never())->method('insertReminder');
		} else {
			$this->backend->expects(self::once())
				->method('insertReminder')
				->with(1337, 42, 'timezone-test', $isException, self::anything(), $isException,
					self::anything(), self::anything(), 'DISPLAY', !str_contains($trigger, 'VALUE=DATE-TIME'),
					(new DateTime($expectedTime))->getTimestamp(), false)
				->willReturn(1);
		}

		$this->reminderService->onCalendarObjectCreate([
			'calendardata' => $calendarData,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		]);
	}

	public static function provideRecurringAlarmTimeZones(): array {
		return [
			'floating occurrence' => ['DTSTART:20230203T090000', '2023-02-04T10:00:00Z',
				'2023-02-03T19:00:00Z', '2023-02-04T19:00:00Z'],
			'UTC occurrence' => ['DTSTART:20230203T090000Z', '2023-02-04T07:00:00Z',
				'2023-02-03T08:00:00Z', '2023-02-04T08:00:00Z'],
			'expired UTC occurrence' => ['DTSTART:20230203T090000Z', '2023-02-04T10:00:00Z',
				'2023-02-03T08:00:00Z', '2023-02-05T08:00:00Z'],
			'explicit event timezone' => ['DTSTART;TZID=Europe/Vienna:20230203T090000', '2023-02-04T06:00:00Z',
				'2023-02-03T07:00:00Z', '2023-02-04T07:00:00Z'],
			'unresolved timezone' => ['DTSTART;TZID=Unresolvable Time Zone:20230203T090000', '2023-02-04T10:00:00Z',
				'2023-02-03T19:00:00Z', '2023-02-04T19:00:00Z'],
			'custom timezone' => ['DTSTART;TZID=Customized Time Zone:20230203T090000', '2023-02-04T10:00:00Z',
				'2023-02-03T19:00:00Z', '2023-02-04T19:00:00Z', self::CUSTOM_VTIMEZONE_ICS],
		];
	}

	#[DataProvider('provideRecurringAlarmTimeZones')]
	public function testProcessRemindersPreservesRecurringAlarmTimeZone(
		string $eventStart,
		string $now,
		string $firstReminder,
		string $nextReminder,
		string $timeZones = '',
	): void {
		$calendarData = <<<ICS
BEGIN:VCALENDAR
VERSION:2.0
$timeZones
BEGIN:VEVENT
UID:timezone-test
$eventStart
RRULE:FREQ=DAILY;COUNT=3
BEGIN:VALARM
ACTION:DISPLAY
TRIGGER:-PT1H
END:VALARM
END:VEVENT
END:VCALENDAR
ICS;
		$this->caldavBackend->method('getCalendarById')->willReturn([
			'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => self::PAGO_PAGO_VTIMEZONE_ICS,
		]);
		$this->timeFactory->method('getDateTime')->willReturnOnConsecutiveCalls(
			new DateTime('2023-02-02T00:00:00Z'),
			new DateTime($now),
		);
		$reminder = [];
		$expectedDates = [
			(new DateTime($firstReminder))->getTimestamp(),
			(new DateTime($nextReminder))->getTimestamp(),
		];
		$this->backend->expects(self::exactly(2))->method('insertReminder')
			->willReturnCallback(function (...$values) use (&$reminder, &$expectedDates): int {
				$reminder = array_combine([
					'calendar_id', 'object_id', 'uid', 'is_recurring', 'recurrence_id',
					'is_recurrence_exception', 'event_hash', 'alarm_hash', 'type',
					'is_relative', 'notification_date', 'is_repeat_based',
				], $values);
				self::assertSame(array_shift($expectedDates), $reminder['notification_date']);
				return 1;
			});
		$this->backend->method('getRemindersToProcess')
			->willReturnCallback(function () use (&$reminder, $calendarData): array {
				return [$reminder + ['id' => 1, 'calendardata' => $calendarData]];
			});
		$this->backend->expects(self::once())->method('removeReminder')->with(1);
		$this->notificationProviderManager->method('hasProvider')->willReturn(false);

		$this->reminderService->onCalendarObjectCreate([
			'calendardata' => $calendarData,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		]);
		$this->reminderService->processReminders();
	}

	public function testOnCalendarObjectCreateWithEventTimezoneAndCalendarTimezone():void {
		$objectData = [
			'calendardata' => self::CALENDAR_DATA_ONE_TIME,
			'id' => '42',
			'calendarid' => '1337',
			'component' => 'vevent',
		];
		$this->caldavBackend->expects(self::once())
			->method('getCalendarById')
			->with(1337)
			->willReturn([
				'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => self::PAGO_PAGO_VTIMEZONE_ICS,
			]);
		$expectedReminderTimstamp = (new DateTime('2023-02-04T08:00:00', new DateTimeZone('Europe/Vienna')))->getTimestamp();
		$this->backend->expects(self::once())
			->method('insertReminder')
			->with(1337, 42, self::anything(), false, self::anything(), false, self::anything(), self::anything(), self::anything(), true, $expectedReminderTimstamp, false)
			->willReturn(1);
		$this->caldavBackend->expects(self::once())
			->method('getCalendarById')
			->with(1337)
			->willReturn([
				'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => null,
			]);
		$this->timeFactory->expects($this->once())
			->method('getDateTime')
			->with()
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2023-02-03T13:28:00+00:00'));
		;

		$this->reminderService->onCalendarObjectCreate($objectData);
	}

	public function testProcessReminders():void {
		$this->backend->expects($this->once())
			->method('getRemindersToProcess')
			->with()
			->willReturn([
				[
					'id' => 1,
					'calendar_id' => 1337,
					'object_id' => 42,
					'uid' => 'wej2z68l9h',
					'is_recurring' => false,
					'recurrence_id' => 1465430400,
					'is_recurrence_exception' => false,
					'event_hash' => '5c70531aab15c92b52518ae10a2f78a4',
					'alarm_hash' => 'de919af7429d3b5c11e8b9d289b411a6',
					'type' => 'EMAIL',
					'is_relative' => true,
					'notification_date' => 1465429500,
					'is_repeat_based' => false,
					'calendardata' => self::CALENDAR_DATA,
					'displayname' => 'Displayname 123',
					'principaluri' => 'principals/users/user001',
				],
				[
					'id' => 2,
					'calendar_id' => 1337,
					'object_id' => 42,
					'uid' => 'wej2z68l9h',
					'is_recurring' => false,
					'recurrence_id' => 1465430400,
					'is_recurrence_exception' => false,
					'event_hash' => '5c70531aab15c92b52518ae10a2f78a4',
					'alarm_hash' => 'ecacbf07d413c3c78d1ac7ad8c469602',
					'type' => 'EMAIL',
					'is_relative' => true,
					'notification_date' => 1465429740,
					'is_repeat_based' => true,
					'calendardata' => self::CALENDAR_DATA_REPEAT,
					'displayname' => 'Displayname 123',
					'principaluri' => 'principals/users/user001',
				],
				[
					'id' => 3,
					'calendar_id' => 1337,
					'object_id' => 42,
					'uid' => 'wej2z68l9h',
					'is_recurring' => false,
					'recurrence_id' => 1465430400,
					'is_recurrence_exception' => false,
					'event_hash' => '5c70531aab15c92b52518ae10a2f78a4',
					'alarm_hash' => '35b3eae8e792aa2209f0b4e1a302f105',
					'type' => 'DISPLAY',
					'is_relative' => false,
					'notification_date' => 1465344000,
					'is_repeat_based' => false,
					'calendardata' => self::CALENDAR_DATA,
					'displayname' => 'Displayname 123',
					'principaluri' => 'principals/users/user001',
				],
				[
					'id' => 4,
					'calendar_id' => 1337,
					'object_id' => 42,
					'uid' => 'wej2z68l9h',
					'is_recurring' => true,
					'recurrence_id' => 1467244800,
					'is_recurrence_exception' => false,
					'event_hash' => 'fbdb2726bc0f7dfacac1d881c1453e20',
					'alarm_hash' => 'ecacbf07d413c3c78d1ac7ad8c469602',
					'type' => 'EMAIL',
					'is_relative' => true,
					'notification_date' => 1467243900,
					'is_repeat_based' => false,
					'calendardata' => self::CALENDAR_DATA_RECURRING_REPEAT,
					'displayname' => 'Displayname 123',
					'principaluri' => 'principals/users/user001',
				],
				[
					'id' => 5,
					'calendar_id' => 1337,
					'object_id' => 42,
					'uid' => 'wej2z68l9h',
					'is_recurring' => true,
					'recurrence_id' => 1467849600,
					'is_recurrence_exception' => false,
					'event_hash' => 'fbdb2726bc0f7dfacac1d881c1453e20',
					'alarm_hash' => '8996992118817f9f311ac5cc56d1cc97',
					'type' => 'EMAIL',
					'is_relative' => true,
					'notification_date' => 1467158400,
					'is_repeat_based' => false,
					'calendardata' => self::CALENDAR_DATA_RECURRING,
					'displayname' => 'Displayname 123',
					'principaluri' => 'principals/users/user001',
				]
			]);

		$this->notificationProviderManager->expects($this->exactly(5))
			->method('hasProvider')
			->willReturnMap([
				['EMAIL', true],
				['DISPLAY', true],
			]);

		$provider1 = $this->createMock(INotificationProvider::class);
		$provider2 = $this->createMock(INotificationProvider::class);
		$provider3 = $this->createMock(INotificationProvider::class);
		$provider4 = $this->createMock(INotificationProvider::class);
		$provider5 = $this->createMock(INotificationProvider::class);

		$getProviderCalls = [
			['EMAIL', $provider1],
			['EMAIL', $provider2],
			['DISPLAY', $provider3],
			['EMAIL', $provider4],
			['EMAIL', $provider5],
		];
		$this->notificationProviderManager->expects($this->exactly(count($getProviderCalls)))
			->method('getProvider')
			->willReturnCallback(function () use (&$getProviderCalls) {
				$expected = array_shift($getProviderCalls);
				$return = array_pop($expected);
				$this->assertEquals($expected, func_get_args());
				return $return;
			});

		$user = $this->createMock(IUser::class);
		$this->userManager->expects($this->exactly(5))
			->method('get')
			->with('user001')
			->willReturn($user);

		$provider1->expects($this->once())
			->method('send')
			->with($this->callback(function ($vevent) {
				if ($vevent->DTSTART->getDateTime()->format(DateTime::ATOM) !== '2016-06-09T00:00:00+00:00') {
					return false;
				}
				return true;
			}, 'Displayname 123', $user));
		$provider2->expects($this->once())
			->method('send')
			->with($this->callback(function ($vevent) {
				if ($vevent->DTSTART->getDateTime()->format(DateTime::ATOM) !== '2016-06-09T00:00:00+00:00') {
					return false;
				}
				return true;
			}, 'Displayname 123', $user));
		$provider3->expects($this->once())
			->method('send')
			->with($this->callback(function ($vevent) {
				if ($vevent->DTSTART->getDateTime()->format(DateTime::ATOM) !== '2016-06-09T00:00:00+00:00') {
					return false;
				}
				return true;
			}, 'Displayname 123', $user));
		$provider4->expects($this->once())
			->method('send')
			->with($this->callback(function ($vevent) {
				if ($vevent->DTSTART->getDateTime()->format(DateTime::ATOM) !== '2016-06-30T00:00:00+00:00') {
					return false;
				}
				return true;
			}, 'Displayname 123', $user));
		$provider5->expects($this->once())
			->method('send')
			->with($this->callback(function ($vevent) {
				if ($vevent->DTSTART->getDateTime()->format(DateTime::ATOM) !== '2016-07-07T00:00:00+00:00') {
					return false;
				}
				return true;
			}, 'Displayname 123', $user));

		$removeReminderCalls = [
			[1],
			[2],
			[3],
			[4],
			[5],
		];
		$this->backend->expects($this->exactly(5))
			->method('removeReminder')
			->willReturnCallback(function () use (&$removeReminderCalls): void {
				$expected = array_shift($removeReminderCalls);
				$this->assertEquals($expected, func_get_args());
			});

		$insertReminderCalls = [
			[1337, 42, 'wej2z68l9h', true, 1467849600, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467848700, false],
			[1337, 42, 'wej2z68l9h', true, 1467849600, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467848820, true],
			[1337, 42, 'wej2z68l9h', true, 1467849600, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467848940, true],
			[1337, 42, 'wej2z68l9h', true, 1467849600, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467849060, true],
			[1337, 42, 'wej2z68l9h', true, 1467849600, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'ecacbf07d413c3c78d1ac7ad8c469602', 'EMAIL', true, 1467849180, true],
			[1337, 42, 'wej2z68l9h', true, 1468454400, false, 'fbdb2726bc0f7dfacac1d881c1453e20', '8996992118817f9f311ac5cc56d1cc97', 'EMAIL', true, 1467763200, false],
		];
		$this->backend->expects($this->exactly(count($insertReminderCalls)))
			->method('insertReminder')
			->willReturnCallback(function () use (&$insertReminderCalls) {
				$expected = array_shift($insertReminderCalls);
				$this->assertEquals($expected, func_get_args());
				return 99;
			});

		$this->timeFactory->method('getDateTime')
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2016-06-08T00:00:00+00:00'));

		$this->reminderService->processReminders();
	}

	public function testProcessRemindersSkipsMutedRecipient():void {
		$reminder = [
			'id' => 1,
			'calendar_id' => 1337,
			'object_id' => 42,
			'uid' => 'wej2z68l9h',
			'is_recurring' => false,
			'recurrence_id' => 1465430400,
			'is_recurrence_exception' => false,
			'event_hash' => '5c70531aab15c92b52518ae10a2f78a4',
			'alarm_hash' => 'de919af7429d3b5c11e8b9d289b411a6',
			'type' => 'EMAIL',
			'is_relative' => true,
			'notification_date' => 1465429500,
			'is_repeat_based' => false,
			'calendardata' => self::CALENDAR_DATA,
			'displayname' => 'Displayname 123',
			'principaluri' => 'principals/users/user001',
		];

		$this->backend->expects($this->once())
			->method('getRemindersToProcess')
			->willReturn([$reminder]);

		$this->notificationProviderManager->expects($this->once())
			->method('hasProvider')
			->with('EMAIL')
			->willReturn(true);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user001');
		$this->userManager->expects($this->once())
			->method('get')
			->with('user001')
			->willReturn($user);

		$this->backend->expects($this->once())
			->method('isReminderMutedForPrincipal')
			->with($reminder, 'principals/users/user001')
			->willReturn(true);

		$this->notificationProviderManager->expects($this->never())
			->method('getProvider');

		$this->backend->expects($this->once())
			->method('removeReminder')
			->with(1);

		$this->reminderService->processReminders();
	}

	public static function dataProcessRemindersRecipientsByClassification(): array {
		return [
			'public' => [CalDavBackend::CLASSIFICATION_PUBLIC, ['user002', 'user001']],
			'confidential' => [CalDavBackend::CLASSIFICATION_CONFIDENTIAL, ['user002', 'user001']],
			'private' => [CalDavBackend::CLASSIFICATION_PRIVATE, ['user001']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataProcessRemindersRecipientsByClassification')]
	public function testProcessRemindersRecipientsByClassification(int $classification, array $expectedRecipients): void {
		$caldavBackend = $this->createMock(CalDavBackend::class);
		$caldavBackend->method('getShares')
			->with(1337)
			->willReturn([
				[
					'{http://owncloud.org/ns}principal' => 'principals/users/user002',
					'readOnly' => false,
				],
			]);
		$reminderService = new ReminderService(
			$this->backend,
			$this->notificationProviderManager,
			$this->userManager,
			$this->groupManager,
			$caldavBackend,
			$this->timeFactory,
			$this->config,
			$this->logger,
			$this->principalConnector,
		);

		$this->backend->expects($this->once())
			->method('getRemindersToProcess')
			->willReturn([[
				'id' => 1,
				'calendar_id' => 1337,
				'object_id' => 42,
				'uid' => 'wej2z68l9h',
				'is_recurring' => false,
				'recurrence_id' => 1465430400,
				'is_recurrence_exception' => false,
				'event_hash' => '5c70531aab15c92b52518ae10a2f78a4',
				'alarm_hash' => 'de919af7429d3b5c11e8b9d289b411a6',
				'type' => 'EMAIL',
				'is_relative' => true,
				'notification_date' => 1465429500,
				'is_repeat_based' => false,
				'calendardata' => self::CALENDAR_DATA,
				'classification' => $classification,
				'displayname' => 'Displayname 123',
				'principaluri' => 'principals/users/user001',
			]]);
		$this->backend->method('isReminderMutedForPrincipal')->willReturn(false);

		$this->config->method('getAppValue')
			->with('dav', 'sendEventRemindersToSharedUsers', 'yes')
			->willReturn('yes');

		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('user001');
		$sharee = $this->createMock(IUser::class);
		$sharee->method('getUID')->willReturn('user002');
		$this->userManager->method('get')
			->willReturnMap([
				['user001', $owner],
				['user002', $sharee],
			]);

		$this->notificationProviderManager->method('hasProvider')
			->with('EMAIL')
			->willReturn(true);
		$provider = $this->createMock(INotificationProvider::class);
		$this->notificationProviderManager->expects($this->once())
			->method('getProvider')
			->with('EMAIL')
			->willReturn($provider);
		$provider->expects($this->once())
			->method('send')
			->with(
				$this->anything(),
				'Displayname 123',
				$this->anything(),
				$this->callback(fn (array $users): bool => array_map(fn (IUser $u): string => $u->getUID(), $users) === $expectedRecipients),
			);

		$this->timeFactory->method('getDateTime')
			->willReturn(DateTime::createFromFormat(DateTime::ATOM, '2016-06-08T00:00:00+00:00'));

		$reminderService->processReminders();
	}

	public function testProcessRemindersContinuesAfterFailingReminder(): void {
		$calendarDataWithTextRecurrenceId = <<<EOD
BEGIN:VCALENDAR
PRODID:-//Nextcloud calendar v1.6.4
BEGIN:VEVENT
UID:text-recurrence-id
DTSTAMP:20160602T133732
DTSTART:20160609T100000Z
RRULE:FREQ=DAILY;COUNT=3
END:VEVENT
BEGIN:VEVENT
UID:text-recurrence-id
DTSTAMP:20160602T133732
RECURRENCE-ID;VALUE=TEXT:never
DTSTART:20160610T100000Z
END:VEVENT
BEGIN:VEVENT
UID:text-recurrence-id
DTSTAMP:20160602T133732
RECURRENCE-ID:20160611T100000Z
DTSTART:20160611T100000Z
BEGIN:VALARM
ACTION:EMAIL
TRIGGER;VALUE=DATE-TIME:20160608T000000Z
END:VALARM
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->expects($this->once())
			->method('getRemindersToProcess')
			->willReturn([
				[
					'id' => 1,
					'calendar_id' => 1338,
					'object_id' => 43,
					'uid' => 'text-recurrence-id',
					'is_recurring' => true,
					'recurrence_id' => 1465639200,
					'is_recurrence_exception' => true,
					'event_hash' => 'fbdb2726bc0f8470163de694a7b02c5b',
					'alarm_hash' => '35b3eae8e792aa2209f0b4e1a302f105',
					'type' => 'EMAIL',
					'is_relative' => false,
					'notification_date' => 1465344000,
					'is_repeat_based' => false,
					'calendardata' => $calendarDataWithTextRecurrenceId,
					'displayname' => 'Displayname 456',
					'principaluri' => 'principals/users/user002',
				],
				[
					'id' => 2,
					'calendar_id' => 1337,
					'object_id' => 42,
					'uid' => 'wej2z68l9h',
					'is_recurring' => false,
					'recurrence_id' => 1465430400,
					'is_recurrence_exception' => false,
					'event_hash' => '5c70531aab15c92b52518ae10a2f78a4',
					'alarm_hash' => 'de919af7429d3b5c11e8b9d289b411a6',
					'type' => 'EMAIL',
					'is_relative' => true,
					'notification_date' => 1465429500,
					'is_repeat_based' => false,
					'calendardata' => self::CALENDAR_DATA,
					'displayname' => 'Displayname 123',
					'principaluri' => 'principals/users/user001',
				],
			]);
		$this->notificationProviderManager->method('hasProvider')
			->with('EMAIL')
			->willReturn(true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user001');
		$this->userManager->expects($this->once())
			->method('get')
			->with('user001')
			->willReturn($user);
		$provider = $this->createMock(INotificationProvider::class);
		$provider->expects($this->once())
			->method('send')
			->with($this->anything(), 'Displayname 123', [], [$user]);
		$this->notificationProviderManager->method('getProvider')
			->with('EMAIL')
			->willReturn($provider);
		$this->logger->expects($this->once())
			->method('error')
			->with($this->anything(), $this->callback(fn (array $context): bool => $context['id'] === 1 && $context['exception'] instanceof \Throwable));
		$removedReminders = [];
		$this->backend->expects($this->exactly(2))
			->method('removeReminder')
			->willReturnCallback(function (int $reminderId) use (&$removedReminders): void {
				$removedReminders[] = $reminderId;
			});

		$this->reminderService->processReminders();

		$this->assertSame([1, 2], $removedReminders);
	}

	public static function dataProcessRemindersOutdated(): array {
		$event = "DTSTART:20261110T000000Z\nDTEND:20261110T010000Z";
		return [
			'event ended a day ago' => ['event' => $event, 'due' => '2026-11-09T23:45:00Z', 'now' => '2026-11-11T01:00:00Z', 'isSent' => true],
			'event ended more than a day ago' => ['event' => $event, 'due' => '2026-11-09T23:45:00Z', 'now' => '2026-11-11T01:00:01Z', 'isSent' => false],
			'due a day ago, after the event ended' => ['event' => $event, 'due' => '2026-11-20T10:00:00Z', 'now' => '2026-11-21T10:00:00Z', 'isSent' => true],
			'due more than a day ago, after the event ended' => ['event' => $event, 'due' => '2026-11-20T10:00:00Z', 'now' => '2026-11-21T10:00:01Z', 'isSent' => false],
			'occurrence has not ended yet' => ['event' => "DTSTART:20261011T000000Z\nDURATION:P10D\nRRULE:FREQ=DAILY;INTERVAL=30", 'due' => '2026-11-09T23:45:00Z', 'now' => '2026-11-15T00:00:00Z', 'isSent' => true],
			'event in its own timezone without an end' => ['event' => 'DTSTART;TZID=Europe/Berlin:20261110T010000', 'due' => '2026-11-09T23:45:00Z', 'now' => '2026-11-11T00:00:01Z', 'isSent' => false],
			'all-day event without an end' => ['event' => 'DTSTART;VALUE=DATE:20261110', 'due' => '2026-11-10T09:00:00Z', 'now' => '2026-11-12T00:00:00Z', 'isSent' => true],
		];
	}

	#[DataProvider('dataProcessRemindersOutdated')]
	public function testProcessRemindersOutdated(string $event, string $due, string $now, bool $isSent): void {
		$this->timeFactory->method('getTime')
			->willReturn((new DateTime($now))->getTimestamp());
		$this->backend->method('getRemindersToProcess')
			->willReturn([[
				'id' => 1,
				'calendar_id' => 1337,
				'object_id' => 42,
				'uid' => 'outdated',
				'is_recurring' => false,
				'recurrence_id' => 1794268800,
				'is_recurrence_exception' => false,
				'event_hash' => 'event-hash',
				'alarm_hash' => 'alarm-hash',
				'type' => 'EMAIL',
				'is_relative' => true,
				'notification_date' => (new DateTime($due))->getTimestamp(),
				'is_repeat_based' => false,
				'calendardata' => "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:outdated\n$event\nEND:VEVENT\nEND:VCALENDAR",
				'displayname' => 'Displayname 123',
				'principaluri' => 'principals/users/alice',
			]]);
		$this->userManager->method('get')
			->with('alice')
			->willReturn($this->createMock(IUser::class));
		$this->notificationProviderManager->method('hasProvider')
			->willReturn(true);
		$provider = $this->createMock(INotificationProvider::class);
		$this->notificationProviderManager->method('getProvider')
			->willReturn($provider);

		$provider->expects($this->exactly($isSent ? 1 : 0))
			->method('send');
		$this->backend->expects($this->once())
			->method('removeReminder')
			->with(1);
		$this->logger->expects($this->never())
			->method('error');

		$this->reminderService->processReminders();
	}

	public function testProcessRemindersReschedulesOutdatedOccurrence(): void {
		$now = new DateTime('2016-06-29T00:00:00Z');
		$this->timeFactory->method('getTime')
			->willReturn($now->getTimestamp());
		$this->timeFactory->method('getDateTime')
			->willReturn($now);
		$this->backend->method('getRemindersToProcess')
			->willReturn([[
				'id' => 1,
				'calendar_id' => 1337,
				'object_id' => 42,
				'uid' => 'wej2z68l9h',
				'is_recurring' => true,
				'recurrence_id' => 1465430400,
				'is_recurrence_exception' => false,
				'event_hash' => 'fbdb2726bc0f7dfacac1d881c1453e20',
				'alarm_hash' => 'de919af7429d3b5c11e8b9d289b411a6',
				'type' => 'EMAIL',
				'is_relative' => true,
				'notification_date' => 1465429500,
				'is_repeat_based' => false,
				'calendardata' => self::CALENDAR_DATA_RECURRING,
				'displayname' => 'Displayname 123',
				'principaluri' => 'principals/users/alice',
			]]);

		$this->notificationProviderManager->expects($this->never())
			->method('hasProvider');
		$this->backend->expects($this->once())
			->method('removeReminder')
			->with(1);
		$this->backend->expects($this->once())
			->method('insertReminder')
			->with(1337, 42, 'wej2z68l9h', true, 1467244800, false, 'fbdb2726bc0f7dfacac1d881c1453e20', 'de919af7429d3b5c11e8b9d289b411a6', 'EMAIL', true, 1467243900, false);

		$this->reminderService->processReminders();
	}
}
