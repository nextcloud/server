<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV;

use DateTimeZone;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\CalendarImpl;
use OCA\DAV\CalDAV\TimezoneService;
use OCA\DAV\Db\Property;
use OCA\DAV\Db\PropertyMapper;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\VObject\Component\VTimeZone;
use Test\TestCase;

class TimezoneServiceTest extends TestCase {
	private IConfig&MockObject $config;
	private IUserConfig&MockObject $userConfig;
	private PropertyMapper&MockObject $propertyMapper;
	private IManager&MockObject $calendarManager;
	private TimezoneService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->propertyMapper = $this->createMock(PropertyMapper::class);
		$this->calendarManager = $this->createMock(IManager::class);

		$this->service = new TimezoneService(
			$this->config,
			$this->userConfig,
			$this->propertyMapper,
			$this->calendarManager,
		);
	}

	public function testGetUserTimezoneFromSettings(): void {
		$this->userConfig->expects(self::once())
			->method('getValueString')
			->with('test123', 'core', 'timezone', '')
			->willReturn('Europe/Warsaw');

		$timezone = $this->service->getUserTimezone('test123');

		self::assertSame('Europe/Warsaw', $timezone);
	}

	public function testGetUserTimezoneFromAvailability(): void {
		$this->userConfig->expects(self::once())
			->method('getValueString')
			->with('test123', 'core', 'timezone', '')
			->willReturn('');
		$property = new Property();
		$property->setPropertyvalue('BEGIN:VCALENDAR
PRODID:Nextcloud DAV app
BEGIN:VTIMEZONE
TZID:Europe/Vienna
END:VTIMEZONE
END:VCALENDAR');
		$this->propertyMapper->expects(self::once())
			->method('findPropertyByPathAndName')
			->willReturn([
				$property,
			]);

		$timezone = $this->service->getUserTimezone('test123');

		self::assertNotNull($timezone);
		self::assertEquals('Europe/Vienna', $timezone);
	}

	public function testGetUserTimezoneFromPersonalCalendar(): void {
		$this->userConfig->expects(self::exactly(2))
			->method('getValueString')
			->willReturnMap([
				['test123', 'core', 'timezone', '', false, ''],
				['test123', 'dav', 'defaultCalendar', CalDavBackend::PERSONAL_CALENDAR_URI, false, 'personal-1'],
			]);
		$other = $this->createMock(ICalendar::class);
		$other->method('getUri')->willReturn('other');
		$personal = $this->createMock(CalendarImpl::class);
		$personal->method('getUri')->willReturn('personal-1');
		$tz = new DateTimeZone('Europe/Berlin');
		$vtz = $this->createMock(VTimeZone::class);
		$vtz->method('getTimeZone')->willReturn($tz);
		$personal->method('getSchedulingTimezone')->willReturn($vtz);
		$this->calendarManager->expects(self::once())
			->method('getCalendarsForPrincipal')
			->with('principals/users/test123')
			->willReturn([
				$other,
				$personal,
			]);

		$timezone = $this->service->getUserTimezone('test123');

		self::assertNotNull($timezone);
		self::assertEquals('Europe/Berlin', $timezone);
	}

	public function testGetUserTimezoneFromAny(): void {
		$this->userConfig->expects(self::exactly(2))
			->method('getValueString')
			->willReturnMap([
				['test123', 'core', 'timezone', '', false, ''],
				['test123', 'dav', 'defaultCalendar', CalDavBackend::PERSONAL_CALENDAR_URI, false, 'personal-1'],
			]);
		$other = $this->createMock(ICalendar::class);
		$other->method('getUri')->willReturn('other');
		$personal = $this->createMock(CalendarImpl::class);
		$personal->method('getUri')->willReturn('personal-2');
		$tz = new DateTimeZone('Europe/Prague');
		$vtz = $this->createMock(VTimeZone::class);
		$vtz->method('getTimeZone')->willReturn($tz);
		$personal->method('getSchedulingTimezone')->willReturn($vtz);
		$this->calendarManager->expects(self::once())
			->method('getCalendarsForPrincipal')
			->with('principals/users/test123')
			->willReturn([
				$other,
				$personal,
			]);

		$timezone = $this->service->getUserTimezone('test123');

		self::assertNotNull($timezone);
		self::assertEquals('Europe/Prague', $timezone);
	}

	public function testGetUserTimezoneSkipsSharedCalendars(): void {
		$this->userConfig->expects(self::exactly(2))
			->method('getValueString')
			->willReturnMap([
				['test123', 'core', 'timezone', '', false, ''],
				['test123', 'dav', 'defaultCalendar', CalDavBackend::PERSONAL_CALENDAR_URI, false, 'personal'],
			]);
		$shared = $this->createMock(CalendarImpl::class);
		$shared->method('getUri')->willReturn('personal');
		$shared->method('isShared')->willReturn(true);
		$shared->expects(self::never())->method('getSchedulingTimezone');
		$own = $this->createMock(CalendarImpl::class);
		$own->method('getUri')->willReturn('work');
		$vtz = $this->createMock(VTimeZone::class);
		$vtz->method('getTimeZone')->willReturn(new DateTimeZone('Europe/Prague'));
		$own->method('getSchedulingTimezone')->willReturn($vtz);
		$this->calendarManager->expects(self::once())
			->method('getCalendarsForPrincipal')
			->with('principals/users/test123')
			->willReturn([
				$shared,
				$own,
			]);

		$timezone = $this->service->getUserTimezone('test123');

		self::assertEquals('Europe/Prague', $timezone);
	}

	public function testGetUserTimezoneOnlySharedCalendars(): void {
		$shared = $this->createMock(CalendarImpl::class);
		$shared->method('getUri')->willReturn('personal');
		$shared->method('isShared')->willReturn(true);
		$shared->expects(self::never())->method('getSchedulingTimezone');
		$this->calendarManager->method('getCalendarsForPrincipal')
			->willReturn([$shared]);

		self::assertNull($this->service->getUserTimezone('test123'));
	}

	public function testGetUserTimezoneInvalidAvailability(): void {
		$property = new Property();
		$property->setPropertyvalue('not a calendar');
		$this->propertyMapper->method('findPropertyByPathAndName')
			->willReturn([$property]);

		self::assertNull($this->service->getUserTimezone('test123'));
	}

	public function testGetUserTimezoneNoneFound(): void {
		$timezone = $this->service->getUserTimezone('test123');

		self::assertNull($timezone);
	}

}
