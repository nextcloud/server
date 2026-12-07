<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\CalendarImpl;
use OCA\DAV\CalDAV\CalendarProvider;
use OCA\DAV\CalDAV\PublicCalendarAccess;
use OCA\DAV\CalDAV\PublicCalendarImpl;
use OCA\DAV\Db\Property;
use OCA\DAV\Db\PropertyMapper;
use OCP\Constants;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp;
use Sabre\DAV\Exception\NotFound;
use Test\TestCase;

class CalendarProviderTest extends TestCase {
	private const PATH = 'calendars/bob/personal_shared_by_alice';

	private CalDavBackend&MockObject $backend;
	private PropertyMapper&MockObject $propertyMapper;
	private PublicCalendarAccess&MockObject $publicCalendarAccess;
	private CalendarProvider $provider;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CalDavBackend::class);
		$this->backend->method('getCalendarsForUser')->willReturn([[
			'id' => 42,
			'uri' => 'personal_shared_by_alice',
			'principaluri' => 'principals/users/bob',
			'{DAV:}displayname' => 'personal (alice)',
			'{http://owncloud.org/ns}owner-principal' => 'principals/users/alice',
			'{http://owncloud.org/ns}read-only' => true,
			'{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp' => new ScheduleCalendarTransp('opaque'),
		]]);
		$this->backend->method('getFederatedCalendarsForUser')->willReturn([]);
		$this->propertyMapper = $this->createMock(PropertyMapper::class);

		$this->publicCalendarAccess = $this->createMock(PublicCalendarAccess::class);

		$this->provider = new CalendarProvider(
			$this->backend,
			$this->createMock(IL10N::class),
			$this->createMock(IConfig::class),
			$this->createMock(LoggerInterface::class),
			$this->propertyMapper,
			$this->publicCalendarAccess,
		);
	}

	private function property(string $name, string $value): Property {
		$property = new Property();
		$property->setUserid('bob');
		$property->setPropertypath(self::PATH);
		$property->setPropertyname($name);
		$property->setPropertyvalue($value);
		return $property;
	}

	private function getSharedCalendar(): CalendarImpl {
		$calendars = $this->provider->getCalendars('principals/users/bob');
		$this->assertCount(1, $calendars);
		$this->assertInstanceOf(CalendarImpl::class, $calendars[0]);
		return $calendars[0];
	}

	public function testStoredPropertiesDoNotOverrideShareAccess(): void {
		$this->propertyMapper->method('findPropertiesByPathsAndUsers')->willReturn([
			$this->property('{http://owncloud.org/ns}read-only', '0'),
			$this->property('{http://owncloud.org/ns}owner-principal', 'principals/users/bob'),
			$this->property('{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp', 'O:44:"Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp":0:{}'),
		]);

		$calendar = $this->getSharedCalendar();

		$this->assertFalse($calendar->isWritable());
		$this->assertTrue($calendar->isShared());
		$this->assertSame('opaque', $calendar->getSchedulingTransparency()?->getValue());
	}

	public function testUserPropertiesAreApplied(): void {
		$this->propertyMapper->method('findPropertiesByPathsAndUsers')->willReturn([
			$this->property('{DAV:}displayname', 'Alice (mine)'),
			$this->property('{http://apple.com/ns/ical/}calendar-color', '#ff0000'),
			$this->property('{http://owncloud.org/ns}calendar-enabled', '0'),
		]);

		$calendar = $this->getSharedCalendar();

		$this->assertSame('Alice (mine)', $calendar->getDisplayName());
		$this->assertSame('#ff0000', $calendar->getDisplayColor());
		$this->assertFalse($calendar->isEnabled());
		$this->assertFalse($calendar->isWritable());
	}

	private function allowPublicAccess(bool $ownerVisible = true): void {
		$this->publicCalendarAccess->method('areLinksAllowed')->willReturn(true);
		$this->publicCalendarAccess->method('isOwnerVisible')->willReturn($ownerVisible);
	}

	private function publicCalendarInfo(string $displayName = 'Team calendar (alice)'): array {
		return [
			'id' => 43,
			'uri' => 'public-token',
			'principaluri' => 'principals/users/alice',
			'{DAV:}displayname' => $displayName,
			'{http://apple.com/ns/ical/}calendar-color' => '#00ff00',
			'{http://owncloud.org/ns}owner-principal' => 'principals/users/alice',
			'{http://owncloud.org/ns}public' => true,
		];
	}

	public function testGetCalendarByPublicTokenReturnsNullForUnknownToken(): void {
		$this->allowPublicAccess();
		$this->backend->method('getPublicCalendar')->willThrowException(new NotFound());

		$this->assertNull($this->provider->getCalendarByPublicToken('unknown'));
	}

	public function testGetCalendarByPublicTokenReturnsReadOnlyPublicCalendar(): void {
		$this->allowPublicAccess();
		$this->backend->method('getPublicCalendar')->with('public-token')->willReturn($this->publicCalendarInfo());

		$calendar = $this->provider->getCalendarByPublicToken('public-token');

		$this->assertInstanceOf(PublicCalendarImpl::class, $calendar);
		$this->assertSame('43', $calendar->getKey());
		$this->assertSame('public-token', $calendar->getUri());
		$this->assertSame('public-token', $calendar->getPublicToken());
		$this->assertSame('Team calendar', $calendar->getDisplayName());
		$this->assertSame('#00ff00', $calendar->getDisplayColor());
		$this->assertSame('principals/users/alice', $calendar->getOwnerPrincipalUri());
		$this->assertSame(Constants::PERMISSION_READ, $calendar->getPermissions());
		$this->assertFalse($calendar->isWritable());
		$this->assertTrue($calendar->isShared());
		$this->assertFalse($calendar->isDeleted());
	}

	public function testPublicCalendarSearchUsesPublicCalendarInfo(): void {
		$this->allowPublicAccess();
		$calendarInfo = $this->publicCalendarInfo();
		$this->backend->method('getPublicCalendar')->willReturn($calendarInfo);
		$expectedCalendarInfo = $calendarInfo;
		$expectedCalendarInfo['{DAV:}displayname'] = 'Team calendar';
		$this->backend->expects($this->once())
			->method('search')
			->with($expectedCalendarInfo, 'abc', ['SUMMARY'], ['uid' => 'event'], 5, 10)
			->willReturn(['result']);

		$calendar = $this->provider->getCalendarByPublicToken('public-token');

		$this->assertSame(['result'], $calendar->search('abc', ['SUMMARY'], ['uid' => 'event'], 5, 10));
	}

	public function testGetCalendarByPublicTokenKeepsLegitimateOwnerSuffixInName(): void {
		$this->allowPublicAccess();
		$this->backend->method('getPublicCalendar')->willReturn($this->publicCalendarInfo('Team (alice) (alice)'));

		$calendar = $this->provider->getCalendarByPublicToken('public-token');

		$this->assertSame('Team (alice)', $calendar->getDisplayName());
	}

	public function testGetCalendarByPublicTokenReturnsNullWhenLinksAreDisabled(): void {
		$publicCalendarAccess = $this->createMock(PublicCalendarAccess::class);
		$publicCalendarAccess->method('areLinksAllowed')->willReturn(false);
		$provider = new CalendarProvider(
			$this->backend,
			$this->createMock(IL10N::class),
			$this->createMock(IConfig::class),
			$this->createMock(LoggerInterface::class),
			$this->propertyMapper,
			$publicCalendarAccess,
		);
		$this->backend->expects($this->never())->method('getPublicCalendar');

		$this->assertNull($provider->getCalendarByPublicToken('public-token'));
	}

	public function testGetCalendarByPublicTokenReturnsNullWhenOwnerIsHidden(): void {
		$this->allowPublicAccess(false);
		$this->backend->method('getPublicCalendar')->willReturn($this->publicCalendarInfo());

		$this->assertNull($this->provider->getCalendarByPublicToken('public-token'));
	}

}
