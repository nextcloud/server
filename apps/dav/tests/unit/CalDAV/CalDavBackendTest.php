<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\CalDAV;

use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use OCA\DAV\CalDAV\BirthdayService;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Calendar;
use OCA\DAV\CalDAV\Federation\FederatedCalendarEntity;
use OCA\DAV\Connector\Sabre\Principal;
use OCA\DAV\DAV\CustomPropertiesBackend;
use OCA\DAV\DAV\CustomPropertiesService;
use OCA\DAV\DAV\Sharing\Backend as DavSharingBackend;
use OCA\DAV\DAV\Sharing\Plugin as SharingPlugin;
use OCA\DAV\DAV\Sharing\SharingMapper;
use OCA\DAV\Events\CalendarDeletedEvent;
use OCA\DAV\Events\SubscriptionUpdatedEvent;
use OCA\DAV\Exception\UidConflict;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use OCP\Server;
use Psr\Log\NullLogger;
use Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Xml\Property\Complex;
use Sabre\DAV\Xml\Property\Href;
use Sabre\DAVACL\IACL;
use function time;

/**
 * Class CalDavBackendTest
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class CalDavBackendTest extends AbstractCalDavBackend {
	public function testCalendarOperations(): void {
		$calendarId = $this->createTestCalendar();

		// update its display name
		$patch = new PropPatch([
			'{DAV:}displayname' => 'Unit test',
			'{urn:ietf:params:xml:ns:caldav}calendar-description' => 'Calendar used for unit testing'
		]);
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->updateCalendar($calendarId, $patch);
		$patch->commit();
		$this->assertEquals(1, $this->backend->getCalendarsForUserCount(self::UNIT_TEST_USER));
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $calendars);
		$this->assertEquals('Unit test', $calendars[0]['{DAV:}displayname']);
		$this->assertEquals('Calendar used for unit testing', $calendars[0]['{urn:ietf:params:xml:ns:caldav}calendar-description']);
		$this->assertEquals('User\'s displayname', $calendars[0]['{http://nextcloud.com/ns}owner-displayname']);

		// delete the address book
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->deleteCalendar($calendars[0]['id'], true);
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		self::assertEmpty($calendars);
	}

	public static function providesSharingData(): array {
		return [
			[true, true, true, false, [
				[
					'href' => 'principal:' . self::UNIT_TEST_USER1,
					'readOnly' => false
				],
				[
					'href' => 'principal:' . self::UNIT_TEST_GROUP,
					'readOnly' => true
				]
			], [
				self::UNIT_TEST_USER1,
				self::UNIT_TEST_GROUP,
			]],
			[true, true, true, false, [
				[
					'href' => 'principal:' . self::UNIT_TEST_GROUP,
					'readOnly' => true,
				],
				[
					'href' => 'principal:' . self::UNIT_TEST_GROUP2,
					'readOnly' => false,
				],
			], [
				self::UNIT_TEST_GROUP,
				self::UNIT_TEST_GROUP2,
			]],
			[true, true, true, true, [
				[
					'href' => 'principal:' . self::UNIT_TEST_GROUP,
					'readOnly' => false,
				],
				[
					'href' => 'principal:' . self::UNIT_TEST_GROUP2,
					'readOnly' => true,
				],
			], [
				self::UNIT_TEST_GROUP,
				self::UNIT_TEST_GROUP2,
			]],
			[true, false, false, false, [
				[
					'href' => 'principal:' . self::UNIT_TEST_USER1,
					'readOnly' => true
				],
			], [
				self::UNIT_TEST_USER1,
			]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesSharingData')]
	public function testCalendarSharing($userCanRead, $userCanWrite, $groupCanRead, $groupCanWrite, $add, $principals): void {
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$config = $this->createMock(IConfig::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});

		$this->userManager->expects($this->any())
			->method('userExists')
			->willReturn(true);
		$this->groupManager->expects($this->any())
			->method('groupExists')
			->willReturn(true);
		$calendarId = $this->createTestCalendar();
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $calendars);
		$calendar = new Calendar($this->backend, $calendars[0], $l10n, $config, $logger);
		$this->backend->updateShares($calendar, $add, []);
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER1);
		$this->assertCount(1, $calendars);
		$calendar = new Calendar($this->backend, $calendars[0], $l10n, $config, $logger);
		$acl = $calendar->getACL();
		$this->assertAcl(self::UNIT_TEST_USER, '{DAV:}read', $acl);
		$this->assertAcl(self::UNIT_TEST_USER, '{DAV:}write', $acl);
		$this->assertAccess($userCanRead, self::UNIT_TEST_USER1, '{DAV:}read', $acl);
		$this->assertAccess($userCanWrite, self::UNIT_TEST_USER1, '{DAV:}write', $acl);
		$this->assertEquals(self::UNIT_TEST_USER, $calendar->getOwner());

		// test acls on the child
		$uri = static::getUniqueID('calobj');
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		/** @var IACL $child */
		$child = $calendar->getChild($uri);
		$acl = $child->getACL();
		$this->assertAcl(self::UNIT_TEST_USER, '{DAV:}read', $acl);
		$this->assertAcl(self::UNIT_TEST_USER, '{DAV:}write', $acl);
		$this->assertAccess($userCanRead, self::UNIT_TEST_USER1, '{DAV:}read', $acl);
		$this->assertAccess($userCanWrite, self::UNIT_TEST_USER1, '{DAV:}write', $acl);

		// delete the calendar
		$this->dispatcher->expects(self::exactly(2))
			->method('dispatchTyped')
			->with(self::callback(function ($event) {
				return $event instanceof CalendarDeletedEvent
					|| ($event instanceof CriticalActionPerformedEvent && $event->getOperation() === 'dav.calendar.deleted');
			}));
		$this->backend->deleteCalendar($calendars[0]['id'], true);
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		self::assertEmpty($calendars);
	}

	public function testCalendarObjectsOperations(): void {
		$calendarId = $this->createTestCalendar();

		// create a card
		$uri = static::getUniqueID('calobj');
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		// get all the calendar objects
		$calendarObjects = $this->backend->getCalendarObjects($calendarId);
		$this->assertCount(1, $calendarObjects);
		$this->assertEquals($calendarId, $calendarObjects[0]['calendarid']);
		$this->assertArrayHasKey('classification', $calendarObjects[0]);

		// get the calendar objects
		$calendarObject = $this->backend->getCalendarObject($calendarId, $uri);
		$this->assertNotNull($calendarObject);
		$this->assertArrayHasKey('id', $calendarObject);
		$this->assertArrayHasKey('uri', $calendarObject);
		$this->assertArrayHasKey('lastmodified', $calendarObject);
		$this->assertArrayHasKey('etag', $calendarObject);
		$this->assertArrayHasKey('size', $calendarObject);
		$this->assertArrayHasKey('classification', $calendarObject);
		$this->assertArrayHasKey('{' . SharingPlugin::NS_NEXTCLOUD . '}deleted-at', $calendarObject);
		$this->assertEquals($calData, $calendarObject['calendardata']);

		// update the card
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
END:VEVENT
END:VCALENDAR
EOD;
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->updateCalendarObject($calendarId, $uri, $calData);
		$calendarObject = $this->backend->getCalendarObject($calendarId, $uri);
		$this->assertEquals($calData, $calendarObject['calendardata']);

		// delete the card
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->deleteCalendarObject($calendarId, $uri);
		$calendarObjects = $this->backend->getCalendarObjects($calendarId);
		$this->assertCount(0, $calendarObjects);
	}

	public function testUpdatePropertiesHandlesFourByteIndexedParameters(): void {
		$this->dispatcher->expects(self::any())->method('dispatchTyped');
		$calendarId = $this->createTestCalendar();
		$uri = static::getUniqueID('calobj');
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
UID:indexed-parameter-four-byte-test
DTSTAMP:20240101T000000Z
DTSTART:20240101T100000Z
DTEND:20240101T110000Z
ATTENDEE;CN=Attendee 🙈:mailto:attendee@example.com
ORGANIZER;CN=Organizer 🙈:mailto:organizer@example.com
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->createCalendarObject($calendarId, $uri, $calData);
		$object = $this->backend->getCalendarObject($calendarId, $uri);
		self::assertNotNull($object);

		$supported = $this->db->supports4ByteText();
		$expectedValues = [
			'ATTENDEE' => 'Attendee ' . ($supported ? '🙈' : "\u{FFFD}"),
			'ORGANIZER' => 'Organizer ' . ($supported ? '🙈' : "\u{FFFD}"),
		];

		foreach ($expectedValues as $property => $expectedValue) {
			$query = $this->db->getQueryBuilder();
			$result = $query->select('value')
				->from('calendarobjects_props')
				->where($query->expr()->eq('objectid', $query->createNamedParameter((int)$object['id'])))
				->andWhere($query->expr()->eq('name', $query->createNamedParameter($property)))
				->andWhere($query->expr()->eq('parameter', $query->createNamedParameter('CN')))
				->setMaxResults(1)
				->executeQuery();
			$indexedValue = $result->fetchOne();
			$result->closeCursor();

			self::assertSame($expectedValue, $indexedValue, "$property CN index value");
		}
	}

	public function testMultipleCalendarObjectsWithSameUID(): void {
		$this->expectException(UidConflict::class);
		$this->expectExceptionMessage('Calendar object with uid already exists in this calendar collection.');

		$calendarId = $this->createTestCalendar();

		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-1
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$uri0 = static::getUniqueID('event');
		$uri1 = static::getUniqueID('event');
		$this->backend->createCalendarObject($calendarId, $uri0, $calData);
		$this->backend->createCalendarObject($calendarId, $uri1, $calData);
	}

	public function testCreateCalendarObjectWithSameUidAsObjectInTrashbin(): void {
		$calendarId = $this->createTestCalendar();

		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$uri = static::getUniqueID('event') . '.ics';
		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		// Soft-delete the object so it is moved to the trashbin but keeps its UID
		$this->backend->deleteCalendarObject($calendarId, $uri);
		$trashbinUri = str_replace('.ics', '-deleted.ics', $uri);
		$trashedObject = $this->backend->getCalendarObject($calendarId, $trashbinUri);
		$this->assertNotNull($trashedObject);

		// Recreating an object with the same UID must purge the trashbin entry
		// instead of violating the unique index on (calendarid, calendartype, uid)
		$newUri = static::getUniqueID('event') . '.ics';
		$this->backend->createCalendarObject($calendarId, $newUri, $calData);

		$this->assertNull($this->backend->getCalendarObject($calendarId, $trashbinUri));
		$newObject = $this->backend->getCalendarObject($calendarId, $newUri);
		$this->assertNotNull($newObject);
		$this->assertEquals($calData, $newObject['calendardata']);
	}

	public function testCreateCalendarObjectWithSameUriAsObjectInTrashbin(): void {
		$calendarId = $this->createTestCalendar();
		$uri = $this->createEvent($calendarId);
		$this->backend->deleteCalendarObject($calendarId, $uri);
		$trashbinUri = $uri . '-deleted';
		$this->assertNotNull($this->backend->getCalendarObject($calendarId, $trashbinUri));

		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
UID:other-uid
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
END:VEVENT
END:VCALENDAR
EOD;
		$this->expectException(Forbidden::class);
		$this->backend->createCalendarObject($calendarId, $trashbinUri, $calData);
	}

	public function testMoveCalendarObjectToCollectionWithSameUID(): void {
		$this->dispatcher->expects(self::any())->method('dispatchTyped');

		$this->backend->createCalendar(self::UNIT_TEST_USER, 'Source', []);
		$this->backend->createCalendar(self::UNIT_TEST_USER, 'Target', []);
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$sourceCalendarId = (int)$calendars[0]['id'];
		$targetCalendarId = (int)$calendars[1]['id'];

		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:move-conflict-1
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		// Same UID in two different collections is allowed; moving the source
		// into the target must then be rejected with the no-uid-conflict error.
		$this->backend->createCalendarObject($sourceCalendarId, 'source.ics', $calData);
		$this->backend->createCalendarObject($targetCalendarId, 'target.ics', $calData);
		$sourceObject = $this->backend->getCalendarObject($sourceCalendarId, 'source.ics');

		$this->expectException(UidConflict::class);
		$this->backend->moveCalendarObject(
			self::UNIT_TEST_USER,
			(int)$sourceObject['id'],
			self::UNIT_TEST_USER,
			$targetCalendarId,
			'moved.ics',
		);
	}

	public function testRecreateCalendarObjectReclaimsTrashedUid(): void {
		$this->dispatcher->expects(self::any())->method('dispatchTyped');
		$calendarId = $this->createTestCalendar();

		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:reclaim-1
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->createCalendarObject($calendarId, 'first.ics', $calData);
		// Soft-delete moves the object to the trashbin (deleted_at is set).
		$this->backend->deleteCalendarObject($calendarId, 'first.ics');
		self::assertCount(0, $this->backend->getCalendarObjects($calendarId));

		// Re-creating the same UID must reclaim the trashed entry instead of
		// raising a no-uid-conflict.
		$this->backend->createCalendarObject($calendarId, 'second.ics', $calData);
		$objects = $this->backend->getCalendarObjects($calendarId);
		self::assertCount(1, $objects);
		self::assertSame('second.ics', $objects[0]['uri']);
	}

	public function testCalendarObjectChangesAreAuditLogged(): void {
		$this->backend->createCalendar(self::UNIT_TEST_USER, 'Source', []);
		$this->backend->createCalendar(self::UNIT_TEST_USER, 'Target', []);
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$sourceCalendarId = (int)$calendars[0]['id'];
		$targetCalendarId = (int)$calendars[1]['id'];
		$auditEvents = $this->captureAuditEvents();

		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
UID:audit-1
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Secret meeting
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->createCalendarObject($sourceCalendarId, 'event.ics', $calData);
		$this->backend->updateCalendarObject($sourceCalendarId, 'event.ics', str_replace('Secret meeting', 'Other meeting', $calData));
		$this->backend->deleteCalendarObject($sourceCalendarId, 'event.ics');
		$trashedObject = $this->backend->getCalendarObject($sourceCalendarId, 'event-deleted.ics');
		$this->backend->restoreCalendarObject($trashedObject);
		$this->backend->moveCalendarObject(self::UNIT_TEST_USER, (int)$trashedObject['id'], self::UNIT_TEST_USER, $targetCalendarId, 'moved.ics');
		$this->backend->deleteCalendarObject($targetCalendarId, 'moved.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);

		$objectParameters = static fn (string $uri, int $calendarId): array => [
			'objectUri' => $uri,
			'calendarId' => $calendarId,
			'owner' => self::UNIT_TEST_USER,
		];
		$this->assertSame([
			['dav.calendar_object.created', 'Calendar object "%s" in calendar "%s" of "%s" was created', $objectParameters('event.ics', $sourceCalendarId)],
			['dav.calendar_object.updated', 'Calendar object "%s" in calendar "%s" of "%s" was updated', $objectParameters('event.ics', $sourceCalendarId)],
			['dav.calendar_object.trashed', 'Calendar object "%s" in calendar "%s" of "%s" was moved to trash', $objectParameters('event.ics', $sourceCalendarId)],
			['dav.calendar_object.restored', 'Calendar object "%s" in calendar "%s" of "%s" was restored from trash', $objectParameters('event.ics', $sourceCalendarId)],
			['dav.calendar_object.moved', 'Calendar object "%s" was moved from calendar "%s" to calendar "%s" of "%s"', [
				'objectUri' => 'moved.ics',
				'sourceCalendarId' => $sourceCalendarId,
				'targetCalendarId' => $targetCalendarId,
				'owner' => self::UNIT_TEST_USER,
			]],
			['dav.calendar_object.deleted', 'Calendar object "%s" in calendar "%s" of "%s" was deleted', $objectParameters('moved.ics', $targetCalendarId)],
		], array_map(
			static fn (CriticalActionPerformedEvent $event): array => [$event->getOperation(), $event->getLogMessage(), $event->getParameters()],
			$auditEvents->getArrayCopy(),
		));
	}

	public function testBirthdayCalendarObjectsAreNotAuditLogged(): void {
		$calendarId = $this->backend->createCalendar(self::UNIT_TEST_USER, BirthdayService::BIRTHDAY_CALENDAR_URI, []);
		$auditEvents = $this->captureAuditEvents();

		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
UID:birthday-1
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Birthday
DTSTART;VALUE=DATE:20130912
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->createCalendarObject($calendarId, 'birthday.ics', $calData);
		$this->backend->updateCalendarObject($calendarId, 'birthday.ics', str_replace('Birthday', 'Anniversary', $calData));
		$this->backend->deleteCalendarObject($calendarId, 'birthday.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);

		$this->assertCount(0, $auditEvents);
	}

	public function testCalendarLifecycleIsAuditLogged(): void {
		$auditEvents = $this->captureAuditEvents();

		$calendarId = $this->createTestCalendar();
		$calendar = new Calendar($this->backend, $this->backend->getCalendarById($calendarId), $this->createMock(IL10N::class), $this->createMock(IConfig::class), new NullLogger());
		$publicUri = $this->backend->setPublishStatus(true, $calendar);
		$this->backend->setPublishStatus(false, $calendar);
		$this->backend->deleteCalendar($calendarId);
		$this->backend->restoreCalendar($calendarId);
		$this->backend->deleteCalendar($calendarId, true);

		$calendarParameters = [
			'calendarId' => $calendarId,
			'owner' => self::UNIT_TEST_USER,
		];
		$this->assertSame([
			['dav.calendar.created', $calendarParameters + ['uri' => 'Example']],
			['dav.calendar.published', $calendarParameters],
			['dav.calendar.unpublished', $calendarParameters],
			['dav.calendar.trashed', $calendarParameters],
			['dav.calendar.restored', $calendarParameters],
			['dav.calendar.deleted', $calendarParameters + ['sharees' => '']],
		], array_map(
			static fn (CriticalActionPerformedEvent $event): array => [$event->getOperation(), $event->getParameters()],
			$auditEvents->getArrayCopy(),
		));
		foreach ($auditEvents as $event) {
			$this->assertStringNotContainsString($publicUri, json_encode($event->getParameters()));
		}
	}

	public function testMultiCalendarObjects(): void {
		$calendarId = $this->createTestCalendar();

		// create an event
		$calData = [];
		$calData[] = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-1
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$calData[] = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-2
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$calData[] = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-3
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$uri0 = static::getUniqueID('card');
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->createCalendarObject($calendarId, $uri0, $calData[0]);
		$uri1 = static::getUniqueID('card');
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->createCalendarObject($calendarId, $uri1, $calData[1]);
		$uri2 = static::getUniqueID('card');
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->createCalendarObject($calendarId, $uri2, $calData[2]);

		// get all the cards
		$calendarObjects = $this->backend->getCalendarObjects($calendarId);
		$this->assertCount(3, $calendarObjects);

		// get the cards
		$calendarObjects = $this->backend->getMultipleCalendarObjects($calendarId, [$uri1, $uri2]);
		$this->assertCount(2, $calendarObjects);
		foreach ($calendarObjects as $card) {
			$this->assertArrayHasKey('id', $card);
			$this->assertArrayHasKey('uri', $card);
			$this->assertArrayHasKey('lastmodified', $card);
			$this->assertArrayHasKey('etag', $card);
			$this->assertArrayHasKey('size', $card);
			$this->assertArrayHasKey('classification', $card);
		}

		usort($calendarObjects, function ($a, $b) {
			return $a['id'] - $b['id'];
		});

		$this->assertEquals($calData[1], $calendarObjects[0]['calendardata']);
		$this->assertEquals($calData[2], $calendarObjects[1]['calendardata']);

		// delete the card
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->deleteCalendarObject($calendarId, $uri0);
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->deleteCalendarObject($calendarId, $uri1);
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');
		$this->backend->deleteCalendarObject($calendarId, $uri2);
		$calendarObjects = $this->backend->getCalendarObjects($calendarId);
		$this->assertCount(0, $calendarObjects);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesCalendarQueryParameters')]
	public function testCalendarQuery($expectedEventsInResult, $propFilters, $compFilter): void {
		$calendarId = $this->createTestCalendar();
		$events = [];
		$events[0] = $this->createEvent($calendarId, '20130912T130000Z', '20130912T140000Z');
		$events[1] = $this->createEvent($calendarId, '20130912T150000Z', '20130912T170000Z');
		$events[2] = $this->createEvent($calendarId, '20130912T173000Z', '20130912T220000Z');
		if (PHP_INT_SIZE > 8) {
			$events[3] = $this->createEvent($calendarId, '21130912T130000Z', '22130912T130000Z');
		} else {
			/* On 32bit we do not support events after 2038 */
			$events[3] = $this->createEvent($calendarId, '20370912T130000Z', '20370912T130000Z');
		}

		$result = $this->backend->calendarQuery($calendarId, [
			'name' => '',
			'prop-filters' => $propFilters,
			'comp-filters' => $compFilter
		]);

		$expectedEventsInResult = array_map(function ($index) use ($events) {
			return $events[$index];
		}, $expectedEventsInResult);
		$this->assertEqualsCanonicalizing($expectedEventsInResult, $result);
	}

	public function testGetCalendarObjectByUID(): void {
		$calendarId = $this->createTestCalendar();
		$uri = static::getUniqueID('calobj');
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		$co = $this->backend->getCalendarObjectByUID(self::UNIT_TEST_USER, '47d15e3ec8');
		$this->assertNotNull($co);
	}

	public static function providesCalendarQueryParameters(): array {
		return [
			'all' => [[0, 1, 2, 3], [], []],
			'only-todos' => [[], ['name' => 'VTODO'], []],
			'only-events' => [[0, 1, 2, 3], [], [['name' => 'VEVENT', 'is-not-defined' => false, 'comp-filters' => [], 'time-range' => ['start' => null, 'end' => null], 'prop-filters' => []]],],
			'start' => [[1, 2, 3], [], [['name' => 'VEVENT', 'is-not-defined' => false, 'comp-filters' => [], 'time-range' => ['start' => new DateTime('2013-09-12 14:00:00', new DateTimeZone('UTC')), 'end' => null], 'prop-filters' => []]],],
			'end' => [[0], [], [['name' => 'VEVENT', 'is-not-defined' => false, 'comp-filters' => [], 'time-range' => ['start' => null, 'end' => new DateTime('2013-09-12 14:00:00', new DateTimeZone('UTC'))], 'prop-filters' => []]],],
			'future' => [[3], [], [['name' => 'VEVENT', 'is-not-defined' => false, 'comp-filters' => [], 'time-range' => ['start' => new DateTime('2036-09-12 14:00:00', new DateTimeZone('UTC')), 'end' => null], 'prop-filters' => []]],],
		];
	}

	public function testCalendarSynchronization(): void {

		// construct calendar for testing
		$calendarId = $this->createTestCalendar();

		/** test fresh sync state with NO events in calendar */
		// construct test state
		$stateTest = ['syncToken' => 1, 'added' => [], 'modified' => [], 'deleted' => []];
		// retrieve live state
		$stateLive = $this->backend->getChangesForCalendar($calendarId, '', 1);
		// test live state
		$this->assertEquals($stateTest, $stateLive, 'Failed test fresh sync state with NO events in calendar');

		/** test delta sync state with NO events in calendar */
		// construct test state
		$stateTest = ['syncToken' => 1, 'added' => [], 'modified' => [], 'deleted' => []];
		// retrieve live state
		$stateLive = $this->backend->getChangesForCalendar($calendarId, '2', 1);
		// test live state
		$this->assertEquals($stateTest, $stateLive, 'Failed test delta sync state with NO events in calendar');

		/** add events to calendar */
		$event1 = $this->createEvent($calendarId, '20240701T130000Z', '20240701T140000Z');
		$event2 = $this->createEvent($calendarId, '20240701T140000Z', '20240701T150000Z');
		$event3 = $this->createEvent($calendarId, '20240701T150000Z', '20240701T160000Z');

		/** test fresh sync state with events in calendar */
		// construct expected state
		$stateTest = ['syncToken' => 4, 'added' => [$event1, $event2, $event3], 'modified' => [], 'deleted' => []];
		sort($stateTest['added']);
		// retrieve live state
		$stateLive = $this->backend->getChangesForCalendar($calendarId, '', 1);
		// sort live state results
		sort($stateLive['added']);
		sort($stateLive['modified']);
		sort($stateLive['deleted']);
		// test live state
		$this->assertEquals($stateTest, $stateLive, 'Failed test fresh sync state with events in calendar');

		/** test delta sync state with events in calendar */
		// construct expected state
		$stateTest = ['syncToken' => 4, 'added' => [$event2, $event3], 'modified' => [], 'deleted' => []];
		sort($stateTest['added']);
		// retrieve live state
		$stateLive = $this->backend->getChangesForCalendar($calendarId, '2', 1);
		// sort live state results
		sort($stateLive['added']);
		sort($stateLive['modified']);
		sort($stateLive['deleted']);
		// test live state
		$this->assertEquals($stateTest, $stateLive, 'Failed test delta sync state with events in calendar');

		/** modify/delete events in calendar */
		$this->deleteEvent($calendarId, $event1);
		$this->modifyEvent($calendarId, $event2, '20250701T140000Z', '20250701T150000Z');

		/** test fresh sync state with modified/deleted events in calendar */
		// construct expected state
		$stateTest = ['syncToken' => 6, 'added' => [$event2, $event3], 'modified' => [], 'deleted' => []];
		sort($stateTest['added']);
		// retrieve live state
		$stateLive = $this->backend->getChangesForCalendar($calendarId, '', 1);
		// sort live state results
		sort($stateLive['added']);
		sort($stateLive['modified']);
		sort($stateLive['deleted']);
		// test live state
		$this->assertEquals($stateTest, $stateLive, 'Failed test fresh sync state with modified/deleted events in calendar');

		/** test delta sync state with modified/deleted events in calendar */
		// construct expected state
		$stateTest = ['syncToken' => 6, 'added' => [$event3], 'modified' => [$event2], 'deleted' => [$event1]];
		// retrieve live state
		$stateLive = $this->backend->getChangesForCalendar($calendarId, '3', 1);
		// test live state
		$this->assertEquals($stateTest, $stateLive, 'Failed test delta sync state with modified/deleted events in calendar');

		/** test delta sync state with modified/deleted events in calendar and invalid token */
		// construct expected state
		$stateTest = ['syncToken' => 6, 'added' => [], 'modified' => [], 'deleted' => []];
		// retrieve live state
		$stateLive = $this->backend->getChangesForCalendar($calendarId, '6', 1);
		// test live state
		$this->assertEquals($stateTest, $stateLive, 'Failed test delta sync state with modified/deleted events in calendar and invalid token');

	}

	public function testPublications(): void {
		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped');

		$this->backend->createCalendar(self::UNIT_TEST_USER, 'Example', []);

		$calendarInfo = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER)[0];

		/** @var IL10N|\PHPUnit\Framework\MockObject\MockObject $l10n */
		$l10n = $this->createMock(IL10N::class);
		$config = $this->createMock(IConfig::class);
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$calendar = new Calendar($this->backend, $calendarInfo, $l10n, $config, $logger);
		$calendar->setPublishStatus(true);
		$this->assertNotEquals(false, $calendar->getPublishStatus());

		$publicCalendars = $this->backend->getPublicCalendars();
		$this->assertCount(1, $publicCalendars);
		$this->assertEquals(true, $publicCalendars[0]['{http://owncloud.org/ns}public']);
		$this->assertEquals('User\'s displayname', $publicCalendars[0]['{http://nextcloud.com/ns}owner-displayname']);

		$publicCalendarURI = $publicCalendars[0]['uri'];
		$publicCalendar = $this->backend->getPublicCalendar($publicCalendarURI);
		$this->assertEquals(true, $publicCalendar['{http://owncloud.org/ns}public']);

		$calendar->setPublishStatus(false);
		$this->assertEquals(false, $calendar->getPublishStatus());

		$this->expectException(NotFound::class);
		$this->backend->getPublicCalendar($publicCalendarURI);
	}

	public function testCalendarInTrashbinIsOnlyAvailableToOwner(): void {
		$l10n = $this->createMock(IL10N::class);
		$config = $this->createMock(IConfig::class);
		$logger = new NullLogger();
		$this->userManager->method('userExists')->willReturn(true);
		$this->principal->method('findByUri')->willReturn(self::UNIT_TEST_USER1);

		$calendarId = $this->createTestCalendar();
		$calendar = new Calendar($this->backend, $this->backend->getCalendarById($calendarId), $l10n, $config, $logger);
		$this->backend->updateShares($calendar, [
			['href' => 'principal:' . self::UNIT_TEST_USER1, 'readOnly' => false],
		], []);
		$calendar->setPublishStatus(true);
		$publicUri = $calendar->getPublishStatus();
		$remotePrincipal = 'principals/remote-users/' . $this->getUniqueID('remote');
		$token = $this->getUniqueID('token');
		(new SharingMapper($this->db))->shareWithToken($calendarId, 'calendar', DavSharingBackend::ACCESS_READ, $remotePrincipal, $token);
		$objectUri = $this->createEvent($calendarId);
		$objectId = (int)$this->backend->getCalendarObject($calendarId, $objectUri)['id'];
		$this->backend->deleteCalendarObject($calendarId, $objectUri);

		$isThisCalendar = static fn (array $c): bool => (int)$c['id'] === $calendarId;
		$assertAvailableToOthers = function (bool $available) use ($isThisCalendar, $publicUri, $remotePrincipal, $token, $objectId): void {
			$this->assertCount($available ? 1 : 0, $this->backend->getCalendarsForUser(self::UNIT_TEST_USER1));
			$this->assertCount($available ? 1 : 0, array_filter($this->backend->getPublicCalendars(), $isThisCalendar));
			$this->assertCount($available ? 1 : 0, (new SharingMapper($this->db))->getSharedCalendarsForRemoteUser($remotePrincipal, $token));
			$this->assertSame($available, $this->backend->getDeletedCalendarObjectByIdForPrincipal($objectId, self::UNIT_TEST_USER1) !== null);
			try {
				$this->backend->getPublicCalendar($publicUri);
				$this->assertTrue($available);
			} catch (NotFound) {
				$this->assertFalse($available);
			}
		};

		$assertAvailableToOthers(true);

		$this->backend->deleteCalendar($calendarId);
		$ownCalendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $ownCalendars);
		$this->assertNotNull($ownCalendars[0]['{http://nextcloud.com/ns}deleted-at']);
		$assertAvailableToOthers(false);

		$this->backend->restoreCalendar($calendarId);
		$assertAvailableToOthers(true);
	}

	public static function dataCalendarSharedByDisabledOwner(): array {
		return [
			'owner enabled' => [true, true, true],
			'owner disabled' => [false, true, false],
			'owner disabled, hiding turned off' => [false, false, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataCalendarSharedByDisabledOwner')]
	public function testCalendarSharedByDisabledOwner(bool $ownerEnabled, bool $hideDisabledUserShares, bool $available): void {
		$this->userManager->method('userExists')->willReturn(true);
		$this->principal->method('findByUri')->willReturn(self::UNIT_TEST_USER1);
		$owner = $this->createMock(IUser::class);
		$owner->method('isEnabled')->willReturn($ownerEnabled);
		$this->userManager->method('get')->willReturnMap([['caldav-unit-test', $owner]]);
		$this->appConfig->method('getValueBool')
			->willReturnMap([['files_sharing', 'hide_disabled_user_shares', true, false, $hideDisabledUserShares]]);

		$calendarId = $this->createTestCalendar();
		$calendar = new Calendar($this->backend, $this->backend->getCalendarById($calendarId), $this->createMock(IL10N::class), $this->createMock(IConfig::class), new NullLogger());
		$this->backend->updateShares($calendar, [
			['href' => 'principal:' . self::UNIT_TEST_USER1, 'readOnly' => false],
		], []);
		$this->createEvent($calendarId);
		$deletedUri = $this->createEvent($calendarId);
		$deletedId = (int)$this->backend->getCalendarObject($calendarId, $deletedUri)['id'];
		$this->backend->deleteCalendarObject($calendarId, $deletedUri);

		$isThisCalendar = static fn (array $c): bool => (int)$c['id'] === $calendarId;
		$isDeletedObject = static fn (array $o): bool => (int)$o['id'] === $deletedId;

		// the sharee, directly and through the trash bin
		$this->assertCount($available ? 1 : 0, array_filter($this->backend->getCalendarsForUser(self::UNIT_TEST_USER1), $isThisCalendar));
		$this->assertCount($available ? 1 : 0, array_filter($this->backend->getDeletedCalendarObjectsByPrincipal(self::UNIT_TEST_USER1), $isDeletedObject));
		$this->assertSame($available, $this->backend->getDeletedCalendarObjectByIdForPrincipal($deletedId, self::UNIT_TEST_USER1) !== null);

		// the owner keeps their own calendar and trash bin
		$this->assertCount(1, array_filter($this->backend->getCalendarsForUser(self::UNIT_TEST_USER), $isThisCalendar));
		$this->assertCount(1, array_filter($this->backend->getDeletedCalendarObjectsByPrincipal(self::UNIT_TEST_USER), $isDeletedObject));
	}

	public function testSubscriptions(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{http://calendarserver.org/ns/}source' => new Href('test-source'),
			'{http://apple.com/ns/ical/}calendar-color' => '#1C4587',
			'{http://calendarserver.org/ns/}subscribed-strip-todos' => ''
		]);

		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $subscriptions);
		$this->assertEquals('#1C4587', $subscriptions[0]['{http://apple.com/ns/ical/}calendar-color']);
		$this->assertEquals(true, $subscriptions[0]['{http://calendarserver.org/ns/}subscribed-strip-todos']);
		$this->assertEquals($id, $subscriptions[0]['id']);

		$patch = new PropPatch([
			'{DAV:}displayname' => 'Unit test',
			'{http://apple.com/ns/ical/}calendar-color' => '#ac0606',
		]);
		$this->backend->updateSubscription($id, $patch);
		$patch->commit();

		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $subscriptions);
		$this->assertEquals($id, $subscriptions[0]['id']);
		$this->assertEquals('Unit test', $subscriptions[0]['{DAV:}displayname']);
		$this->assertEquals('#ac0606', $subscriptions[0]['{http://apple.com/ns/ical/}calendar-color']);

		$this->backend->deleteSubscription($id);
		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertCount(0, $subscriptions);
	}

	public function testSubscriptionsHugeProps(): void {
		$first_longname = 'This is a very long name, longer than 100 characters, used on purpose with the intention to test truncation';
		$second_longname = 'Another very long name, longer than 100 characters, used to test truncation while updating the subscription';

		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{DAV:}displayname' => $first_longname,
			'{http://calendarserver.org/ns/}source' => new Href('test-source'),
			'{http://apple.com/ns/ical/}calendar-color' => '#1C4587',
			'{http://calendarserver.org/ns/}subscribed-strip-todos' => ''
		]);

		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertEquals(mb_substr($first_longname, 0, 100), $subscriptions[0]['{DAV:}displayname']);

		$patch = new PropPatch([
			'{DAV:}displayname' => $second_longname,
		]);
		$this->backend->updateSubscription($id, $patch);
		$patch->commit();

		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertEquals(mb_substr($second_longname, 0, 100), $subscriptions[0]['{DAV:}displayname']);
	}

	public function testSubscriptionsRemoveStringProp(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{DAV:}displayname' => 'Subscription',
			'{http://calendarserver.org/ns/}source' => new Href('test-source'),
			'{http://apple.com/ns/ical/}refreshrate' => null,
		]);

		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertNull($subscriptions[0]['{http://apple.com/ns/ical/}refreshrate']);

		$patch = new PropPatch([
			'{DAV:}displayname' => null,
		]);
		$this->backend->updateSubscription($id, $patch);
		$patch->commit();

		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertNull($subscriptions[0]['{DAV:}displayname']);
	}

	public function testSubscriptionPassword(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{http://calendarserver.org/ns/}source' => new Href('webcal://us%40er:p%23ss@example.com/cal.ics'),
		]);

		$this->assertSame('webcal://us%40er@example.com/cal.ics', $this->backend->getSubscriptionById($id)['source']);
		$this->assertSame('p#ss', $this->backend->getSubscriptionPassword($id));

		// unchanged source without password keeps the password
		$patch = new PropPatch([
			'{http://calendarserver.org/ns/}source' => new Href('webcal://us%40er@example.com/cal.ics'),
		]);
		$this->backend->updateSubscription($id, $patch);
		$patch->commit();
		$this->assertSame('p#ss', $this->backend->getSubscriptionPassword($id));

		$patch = new PropPatch([
			'{http://calendarserver.org/ns/}source' => new Href('webcal://other:secret@example.com/cal.ics'),
		]);
		$this->backend->updateSubscription($id, $patch);
		$patch->commit();
		$this->assertSame('webcal://other@example.com/cal.ics', $this->backend->getSubscriptionById($id)['source']);
		$this->assertSame('secret', $this->backend->getSubscriptionPassword($id));

		// changed source without password drops the password
		$patch = new PropPatch([
			'{http://calendarserver.org/ns/}source' => new Href('webcal://other@example.org/cal.ics'),
		]);
		$this->backend->updateSubscription($id, $patch);
		$patch->commit();
		$this->assertSame('webcal://other@example.org/cal.ics', $this->backend->getSubscriptionById($id)['source']);
		$this->assertNull($this->backend->getSubscriptionPassword($id));

		$this->backend->deleteSubscription($id);
	}

	public function testSubscriptionPasswordIsNotListed(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{http://calendarserver.org/ns/}source' => new Href('https://user:pass@example.com/cal.ics'),
		]);

		$subscriptions = $this->backend->getSubscriptionsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $subscriptions);
		$this->assertSame('https://user@example.com/cal.ics', $subscriptions[0]['source']);
		$this->assertArrayNotHasKey('password', $subscriptions[0]);

		$this->backend->deleteSubscription($id);
	}

	public function testSubscriptionPasswordInvalidUtf8(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{http://calendarserver.org/ns/}source' => new Href('https://user:p%E4ss@example.com/cal.ics'),
		]);

		$this->assertSame("p\xE4ss", $this->backend->getSubscriptionPassword($id));

		$this->backend->deleteSubscription($id);
	}

	public function testSubscriptionUpdatedEventHasNoPassword(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{http://calendarserver.org/ns/}source' => new Href('https://example.com/cal.ics'),
		]);

		$event = null;
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $dispatched) use (&$event): void {
			if ($dispatched instanceof SubscriptionUpdatedEvent) {
				$event = $dispatched;
			}
		});

		$patch = new PropPatch([
			'{http://calendarserver.org/ns/}source' => new Href('https://user:pass@example.com/new.ics'),
		]);
		$this->backend->updateSubscription($id, $patch);
		$patch->commit();

		$this->assertInstanceOf(SubscriptionUpdatedEvent::class, $event);
		$this->assertSame('https://user@example.com/new.ics', $event->getMutations()['{http://calendarserver.org/ns/}source']->getHref());

		$this->backend->deleteSubscription($id);
	}

	public function testUndecryptableSubscriptionPassword(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{http://calendarserver.org/ns/}source' => new Href('https://user:pass@example.com/cal.ics'),
		]);
		$query = $this->db->getQueryBuilder();
		$query->update('calendarsubscriptions')
			->set('password', $query->createNamedParameter('garbage'))
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$this->assertNull($this->backend->getSubscriptionPassword($id));

		$this->backend->deleteSubscription($id);
	}

	public function testSubscriptionWithoutPassword(): void {
		$id = $this->backend->createSubscription(self::UNIT_TEST_USER, 'Subscription', [
			'{http://calendarserver.org/ns/}source' => new Href('https://user@example.com/cal.ics'),
		]);

		$this->assertSame('https://user@example.com/cal.ics', $this->backend->getSubscriptionById($id)['source']);
		$this->assertNull($this->backend->getSubscriptionPassword($id));

		$this->backend->deleteSubscription($id);
	}

	public static function providesSchedulingData(): array {
		$data = <<<EOS
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Sabre//Sabre VObject 3.5.0//EN
CALSCALE:GREGORIAN
METHOD:REQUEST
BEGIN:VTIMEZONE
TZID:Europe/Warsaw
BEGIN:DAYLIGHT
TZOFFSETFROM:+0100
TZOFFSETTO:+0200
TZNAME:CEST
DTSTART:19700329T020000
RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=3
END:DAYLIGHT
BEGIN:STANDARD
TZOFFSETFROM:+0200
TZOFFSETTO:+0100
TZNAME:CET
DTSTART:19701025T030000
RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10
END:STANDARD
END:VTIMEZONE
BEGIN:VEVENT
CREATED:20170320T131655Z
LAST-MODIFIED:20170320T135019Z
DTSTAMP:20170320T135019Z
UID:7e908a6d-4c4e-48d7-bd62-59ab80fbf1a3
SUMMARY:TEST Z pg_escape_bytea
ORGANIZER;RSVP=TRUE;PARTSTAT=ACCEPTED;ROLE=CHAIR:mailto:k.klimczak@gromar.e
 u
ATTENDEE;RSVP=TRUE;CN=Zuzanna Leszek;PARTSTAT=NEEDS-ACTION;ROLE=REQ-PARTICI
 PANT:mailto:z.leszek@gromar.eu
ATTENDEE;RSVP=TRUE;CN=Marcin Pisarski;PARTSTAT=NEEDS-ACTION;ROLE=REQ-PARTIC
 IPANT:mailto:m.pisarski@gromar.eu
ATTENDEE;RSVP=TRUE;PARTSTAT=NEEDS-ACTION;ROLE=REQ-PARTICIPANT:mailto:klimcz
 ak.k@gmail.com
ATTENDEE;RSVP=TRUE;PARTSTAT=NEEDS-ACTION;ROLE=REQ-PARTICIPANT:mailto:k_klim
 czak@tlen.pl
DTSTART;TZID=Europe/Warsaw:20170325T150000
DTEND;TZID=Europe/Warsaw:20170325T160000
TRANSP:OPAQUE
DESCRIPTION:Magiczna treść uzyskana za pomocą magicznego proszku.\n\nę
 żźćńłóÓŻŹĆŁĘ€śśśŚŚ\n               \,\,))))))))\;\,\n
           __))))))))))))))\,\n \\|/       -\\(((((''''((((((((.\n -*-==///
 ///((''  .     `))))))\,\n /|\\      ))| o    \;-.    '(((((
                     \,(\,\n          ( `|    /  )    \;))))'
                  \,_))^\;(~\n             |   |   |   \,))((((_     _____-
 -----~~~-.        %\,\;(\;(>'\;'~\n             o_)\;   \;    )))(((` ~---
 ~  `::           \\      %%~~)(v\;(`('~\n                   \;    ''''````
          `:       `:::|\\\,__\,%%    )\;`'\; ~\n                  |   _
              )     /      `:|`----'     `-'\n            ______/\\/~    |
                 /        /\n          /~\;\;.____/\;\;'  /          ___--\
 ,-(   `\;\;\;/\n         / //  _\;______\;'------~~~~~    /\;\;/\\    /\n
        //  | |                        / \;   \\\;\;\,\\\n       (<_  | \;
                      /'\,/-----'  _>\n        \\_| ||_
  //~\;~~~~~~~~~\n            `\\_|                   (\,~~  -Tua Xiong\n
                                   \\~\\\n
     ~~\n\n
SEQUENCE:1
X-MOZ-GENERATION:1
END:VEVENT
END:VCALENDAR
EOS;

		return [
			'no data' => [''],
			'failing on postgres' => [$data]
		];
	}

	/**
	 * @param $objectData
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesSchedulingData')]
	public function testScheduling($objectData): void {
		$this->backend->createSchedulingObject(self::UNIT_TEST_USER, 'Sample Schedule', $objectData);

		$sos = $this->backend->getSchedulingObjects(self::UNIT_TEST_USER);
		$this->assertCount(1, $sos);

		$so = $this->backend->getSchedulingObject(self::UNIT_TEST_USER, 'Sample Schedule');
		$this->assertNotNull($so);

		$this->backend->deleteSchedulingObject(self::UNIT_TEST_USER, 'Sample Schedule');

		$sos = $this->backend->getSchedulingObjects(self::UNIT_TEST_USER);
		$this->assertCount(0, $sos);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesCalDataForGetDenormalizedData')]
	public function testGetDenormalizedData($expected, $key, $calData): void {
		try {
			$actual = $this->backend->getDenormalizedData($calData);
			$this->assertEquals($expected, $actual[$key]);
		} catch (\Throwable $e) {
			if (($e->getMessage() === 'Epoch doesn\'t fit in a PHP integer') && (PHP_INT_SIZE < 8)) {
				$this->markTestSkipped('This fail on 32bits because of PHP limitations in DateTime');
			}
			throw $e;
		}
	}

	public static function providesCalDataForGetDenormalizedData(): array {
		return [
			'first occurrence before unix epoch starts' => [(new DateTime('1604-02-21T10:00:00Z'))->getTimestamp(), 'firstOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Sabre//Sabre VObject 4.1.1//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:413F269B-B51B-46B1-AFB6-40055C53A4DC\r\nDTSTAMP:20160309T095056Z\r\nDTSTART;VALUE=DATE:16040222\r\nDTEND;VALUE=DATE:16040223\r\nRRULE:FREQ=YEARLY\r\nSUMMARY:SUMMARY\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'no first occurrence because yearly' => [null, 'firstOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Sabre//Sabre VObject 4.1.1//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:413F269B-B51B-46B1-AFB6-40055C53A4DC\r\nDTSTAMP:20160309T095056Z\r\nRRULE:FREQ=YEARLY\r\nSUMMARY:SUMMARY\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],

			'last occurrence is max when only last VEVENT in group is weekly' => [(new DateTime(CalDavBackend::MAX_DATE))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Sabre//Sabre VObject 4.3.0//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nDTSTART;TZID=America/Los_Angeles:20200812T103000\r\nDTEND;TZID=America/Los_Angeles:20200812T110000\r\nDTSTAMP:20200927T180638Z\r\nUID:asdfasdfasdf@google.com\r\nRECURRENCE-ID;TZID=America/Los_Angeles:20200811T123000\r\nCREATED:20200626T181848Z\r\nLAST-MODIFIED:20200922T192707Z\r\nSUMMARY:Weekly 1:1\r\nTRANSP:OPAQUE\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nDTSTART;TZID=America/Los_Angeles:20200728T123000\r\nDTEND;TZID=America/Los_Angeles:20200728T130000\r\nEXDATE;TZID=America/Los_Angeles:20200818T123000\r\nRRULE:FREQ=WEEKLY;BYDAY=TU\r\nDTSTAMP:20200927T180638Z\r\nUID:asdfasdfasdf@google.com\r\nCREATED:20200626T181848Z\r\nDESCRIPTION:Setting up recurring time on our calendars\r\nLAST-MODIFIED:20200922T192707Z\r\nSUMMARY:Weekly 1:1\r\nTRANSP:OPAQUE\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],

			'last occurrence before unix epoch starts' => [(new DateTime('1911-03-25T12:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Sabre//Sabre VObject 4.3.0//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:19110324\r\nDTEND;VALUE=DATE:19110325\r\nDTSTAMP:20200927T180638Z\r\nUID:asdfasdfasdf@google.com\r\nCREATED:20200626T181848Z\r\nDESCRIPTION:Very old event\r\nLAST-MODIFIED:20200922T192707Z\r\nSUMMARY:Some old event\r\nTRANSP:OPAQUE\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],

			'first occurrence is found when not first VEVENT in group' => [(new DateTime('2020-09-01T110000', new DateTimeZone('America/Los_Angeles')))->getTimestamp(), 'firstOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Sabre//Sabre VObject 4.3.0//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nDTSTART;TZID=America/Los_Angeles:20201013T110000\r\nDTEND;TZID=America/Los_Angeles:20201013T120000\r\nDTSTAMP:20200927T180638Z\r\nUID:asdf0000@google.com\r\nRECURRENCE-ID;TZID=America/Los_Angeles:20201013T110000\r\nCREATED:20160330T034726Z\r\nLAST-MODIFIED:20200925T042014Z\r\nSTATUS:CONFIRMED\r\nTRANSP:OPAQUE\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nDTSTART;TZID=America/Los_Angeles:20200901T110000\r\nDTEND;TZID=America/Los_Angeles:20200901T120000\r\nRRULE:FREQ=WEEKLY;BYDAY=TU\r\nEXDATE;TZID=America/Los_Angeles:20200922T110000\r\nEXDATE;TZID=America/Los_Angeles:20200915T110000\r\nEXDATE;TZID=America/Los_Angeles:20200908T110000\r\nDTSTAMP:20200927T180638Z\r\nUID:asdf0000@google.com\r\nCREATED:20160330T034726Z\r\nLAST-MODIFIED:20200915T162810Z\r\nSTATUS:CONFIRMED\r\nTRANSP:OPAQUE\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],

			'CLASS:PRIVATE' => [CalDavBackend::CLASSIFICATION_PRIVATE, 'classification', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dmfs.org//mimedir.icalendar//EN\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nX-LIC-LOCATION:Europe/Berlin\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nBEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\nDTSTART;TZID=Europe/Berlin:20160419T130000\r\nSUMMARY:Test\r\nCLASS:PRIVATE\r\nTRANSP:OPAQUE\r\nSTATUS:CONFIRMED\r\nDTEND;TZID=Europe/Berlin:20160419T140000\r\nLAST-MODIFIED:20160419T074202Z\r\nDTSTAMP:20160419T074202Z\r\nCREATED:20160419T074202Z\r\nUID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310\r\nEND:VEVENT\r\nEND:VCALENDAR"],

			'CLASS:PUBLIC' => [CalDavBackend::CLASSIFICATION_PUBLIC, 'classification', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dmfs.org//mimedir.icalendar//EN\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nX-LIC-LOCATION:Europe/Berlin\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nBEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\nDTSTART;TZID=Europe/Berlin:20160419T130000\r\nSUMMARY:Test\r\nCLASS:PUBLIC\r\nTRANSP:OPAQUE\r\nSTATUS:CONFIRMED\r\nDTEND;TZID=Europe/Berlin:20160419T140000\r\nLAST-MODIFIED:20160419T074202Z\r\nDTSTAMP:20160419T074202Z\r\nCREATED:20160419T074202Z\r\nUID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310\r\nEND:VEVENT\r\nEND:VCALENDAR"],

			'CLASS:CONFIDENTIAL' => [CalDavBackend::CLASSIFICATION_CONFIDENTIAL, 'classification', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dmfs.org//mimedir.icalendar//EN\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nX-LIC-LOCATION:Europe/Berlin\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nBEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\nDTSTART;TZID=Europe/Berlin:20160419T130000\r\nSUMMARY:Test\r\nCLASS:CONFIDENTIAL\r\nTRANSP:OPAQUE\r\nSTATUS:CONFIRMED\r\nDTEND;TZID=Europe/Berlin:20160419T140000\r\nLAST-MODIFIED:20160419T074202Z\r\nDTSTAMP:20160419T074202Z\r\nCREATED:20160419T074202Z\r\nUID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310\r\nEND:VEVENT\r\nEND:VCALENDAR"],

			'no class set -> public' => [CalDavBackend::CLASSIFICATION_PUBLIC, 'classification', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dmfs.org//mimedir.icalendar//EN\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nX-LIC-LOCATION:Europe/Berlin\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nBEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\nDTSTART;TZID=Europe/Berlin:20160419T130000\r\nSUMMARY:Test\r\nTRANSP:OPAQUE\r\nDTEND;TZID=Europe/Berlin:20160419T140000\r\nLAST-MODIFIED:20160419T074202Z\r\nDTSTAMP:20160419T074202Z\r\nCREATED:20160419T074202Z\r\nUID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310\r\nEND:VEVENT\r\nEND:VCALENDAR"],

			'unknown class -> private' => [CalDavBackend::CLASSIFICATION_PRIVATE, 'classification', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dmfs.org//mimedir.icalendar//EN\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nX-LIC-LOCATION:Europe/Berlin\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nBEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\nDTSTART;TZID=Europe/Berlin:20160419T130000\r\nSUMMARY:Test\r\nCLASS:VERTRAULICH\r\nTRANSP:OPAQUE\r\nSTATUS:CONFIRMED\r\nDTEND;TZID=Europe/Berlin:20160419T140000\r\nLAST-MODIFIED:20160419T074202Z\r\nDTSTAMP:20160419T074202Z\r\nCREATED:20160419T074202Z\r\nUID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310\r\nEND:VEVENT\r\nEND:VCALENDAR"],

			// VTODO component type
			'VTODO uid' => ['20070313T123432Z-456553@example.com', 'uid', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VTODO\r\nUID:20070313T123432Z-456553@example.com\r\nDTSTAMP:20070313T123432Z\r\nDUE;VALUE=DATE:20070501\r\nSUMMARY:Submit Quebec Income Tax Return for 2006\r\nCLASS:CONFIDENTIAL\r\nSTATUS:NEEDS-ACTION\r\nEND:VTODO\r\nEND:VCALENDAR\r\n"],
			'VTODO componentType' => ['VTODO', 'componentType', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VTODO\r\nUID:20070313T123432Z-456553@example.com\r\nDTSTAMP:20070313T123432Z\r\nDUE;VALUE=DATE:20070501\r\nSUMMARY:Submit Quebec Income Tax Return for 2006\r\nCLASS:CONFIDENTIAL\r\nSTATUS:NEEDS-ACTION\r\nEND:VTODO\r\nEND:VCALENDAR\r\n"],
			'VTODO classification' => [CalDavBackend::CLASSIFICATION_CONFIDENTIAL, 'classification', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VTODO\r\nUID:20070313T123432Z-456553@example.com\r\nDTSTAMP:20070313T123432Z\r\nDUE;VALUE=DATE:20070501\r\nSUMMARY:Submit Quebec Income Tax Return for 2006\r\nCLASS:CONFIDENTIAL\r\nSTATUS:NEEDS-ACTION\r\nEND:VTODO\r\nEND:VCALENDAR\r\n"],
			'VTODO with DTSTART and DUE takes DUE as last occurrence' => [(new DateTime('2024-03-01T17:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VTODO\r\nUID:vtodo-with-due@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDUE:20240301T170000Z\r\nSUMMARY:Task with start and due\r\nEND:VTODO\r\nEND:VCALENDAR\r\n"],
			'VTODO with only DUE and no DTSTART has no occurrences' => [0, 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VTODO\r\nUID:vtodo-due-only@example.com\r\nDTSTAMP:20240301T080000Z\r\nDUE:20240301T170000Z\r\nSUMMARY:Task with due only\r\nEND:VTODO\r\nEND:VCALENDAR\r\n"],

			// VJOURNAL component type
			'VJOURNAL uid' => ['19970901T130000Z-123405@example.com', 'uid', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VJOURNAL\r\nUID:19970901T130000Z-123405@example.com\r\nDTSTAMP:19970901T130000Z\r\nDTSTART;VALUE=DATE:19970317\r\nSUMMARY:Staff meeting minutes\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n"],
			'VJOURNAL componentType' => ['VJOURNAL', 'componentType', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VJOURNAL\r\nUID:19970901T130000Z-123405@example.com\r\nDTSTAMP:19970901T130000Z\r\nDTSTART;VALUE=DATE:19970317\r\nSUMMARY:Staff meeting minutes\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n"],
			'VJOURNAL without CLASS -> public' => [CalDavBackend::CLASSIFICATION_PUBLIC, 'classification', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VJOURNAL\r\nUID:19970901T130000Z-123405@example.com\r\nDTSTAMP:19970901T130000Z\r\nDTSTART;VALUE=DATE:19970317\r\nSUMMARY:Staff meeting minutes\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n"],
			'VJOURNAL last occurrence equals first occurrence (not a VEVENT)' => [(new DateTime('1997-03-17T09:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VJOURNAL\r\nUID:19970901T130000Z-123405@example.com\r\nDTSTAMP:19970901T130000Z\r\nDTSTART:19970317T090000Z\r\nSUMMARY:Staff meeting minutes\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n"],
			'all-day VJOURNAL last occurrence is its date, covering UTC-12' => [(new DateTime('1997-03-17T12:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VJOURNAL\r\nUID:19970901T130000Z-123405@example.com\r\nDTSTAMP:19970901T130000Z\r\nDTSTART;VALUE=DATE:19970317\r\nSUMMARY:Staff meeting minutes\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n"],

			// Additional VEVENT branches
			'VEVENT with DURATION instead of DTEND' => [(new DateTime('2024-03-01T11:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:vevent-duration@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDURATION:PT2H\r\nSUMMARY:Event with duration\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'all-day VEVENT without DTEND defaults to one day' => [(new DateTime('2024-03-02T12:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:vevent-allday@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART;VALUE=DATE:20240301\r\nSUMMARY:All day event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'VEVENT with RDATE only (no RRULE) uses latest RDATE as last occurrence' => [(new DateTime('2024-03-10T09:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:vevent-rdate-only@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nRDATE:20240305T090000Z,20240310T090000Z\r\nSUMMARY:Event with RDATE only\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'VEVENT with RDATE only and a DURATION includes duration of the last occurrence' => [(new DateTime('2024-03-10T09:30:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:vevent-rdate-duration@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDURATION:PT30M\r\nRDATE:20240305T090000Z,20240310T090000Z\r\nSUMMARY:Event with RDATE and duration\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'VEVENT with RRULE COUNT and DTEND includes duration of the last occurrence' => [(new DateTime('2024-03-03T10:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:vevent-rrule-count-dtend@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Event with RRULE count and DTEND\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			// Floating times and dates cover every time zone, from UTC+14 to UTC-12
			'floating time first occurrence covers UTC+14' => [(new DateTime('2024-02-29T19:00:00Z'))->getTimestamp(), 'firstOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000\r\nDTEND:20240301T100000\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'floating time last occurrence covers UTC-12' => [(new DateTime('2024-03-01T22:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000\r\nDTEND:20240301T100000\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'all-day first occurrence covers UTC+14' => [(new DateTime('2024-02-29T10:00:00Z'))->getTimestamp(), 'firstOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART;VALUE=DATE:20240301\r\nDTEND;VALUE=DATE:20240302\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'all-day last occurrence covers UTC-12' => [(new DateTime('2024-03-02T12:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART;VALUE=DATE:20240301\r\nDTEND;VALUE=DATE:20240302\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'recurring all-day last occurrence covers UTC-12' => [(new DateTime('2024-03-04T12:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART;VALUE=DATE:20240301\r\nDTEND;VALUE=DATE:20240302\r\nRRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'infinite floating recurrence keeps the maximum last occurrence' => [(new DateTime(CalDavBackend::MAX_DATE))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000\r\nDTEND:20240301T100000\r\nRRULE:FREQ=WEEKLY\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'floating end widens a start with a time zone' => [(new DateTime('2024-03-01T09:00:00Z'))->getTimestamp() - 14 * 3600, 'firstOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T100000\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'time zone start and end are not widened' => [(new DateTime('2024-03-01T10:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:floating@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T100000Z\r\nSUMMARY:Floating\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'component without UID' => [null, 'uid', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nSUMMARY:Event without UID\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],

			// Recurrence exception without an accompanying master, e.g. an iTip
			// REQUEST for an attendee that was only added to a single occurrence
			'exception without master resolves componentType from the exception' => ['VEVENT', 'componentType', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:exception-only@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T100000Z\r\nRECURRENCE-ID:20240301T090000Z\r\nSUMMARY:Occurrence exception without a master\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'exception without master keeps its own uid' => ['exception-only@example.com', 'uid', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:exception-only@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T100000Z\r\nRECURRENCE-ID:20240301T090000Z\r\nSUMMARY:Occurrence exception without a master\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'exception without master uses its own DTSTART/DTEND for occurrence range' => [(new DateTime('2024-03-01T10:00:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:exception-only@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T100000Z\r\nRECURRENCE-ID:20240301T090000Z\r\nSUMMARY:Occurrence exception without a master\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],

			// Multiple recurrence exceptions without a master, e.g. an attendee
			// added to several specific occurrences of a recurring event at once
			'multiple exceptions without master use earliest DTSTART as firstOccurence' => [(new DateTime('2024-03-01T09:00:00Z'))->getTimestamp(), 'firstOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:multi-exception@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T150000Z\r\nRECURRENCE-ID:20240301T090000Z\r\nSUMMARY:Long occurrence\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:multi-exception@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240305T090000Z\r\nDTEND:20240305T093000Z\r\nRECURRENCE-ID:20240305T090000Z\r\nSUMMARY:Short later occurrence\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'multiple exceptions without master use latest DTEND as lastOccurence regardless of which exception is earliest' => [(new DateTime('2024-03-05T09:30:00Z'))->getTimestamp(), 'lastOccurence', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:multi-exception@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T150000Z\r\nRECURRENCE-ID:20240301T090000Z\r\nSUMMARY:Long occurrence\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:multi-exception@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240305T090000Z\r\nDTEND:20240305T093000Z\r\nRECURRENCE-ID:20240305T090000Z\r\nSUMMARY:Short later occurrence\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
			'multiple exceptions without master resolve uid' => ['multi-exception@example.com', 'uid', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VEVENT\r\nUID:multi-exception@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T150000Z\r\nRECURRENCE-ID:20240301T090000Z\r\nSUMMARY:Long occurrence\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:multi-exception@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240305T090000Z\r\nDTEND:20240305T093000Z\r\nRECURRENCE-ID:20240305T090000Z\r\nSUMMARY:Short later occurrence\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"],
		];
	}

	public function testGetDenormalizedDataRejectsObjectWithOnlyUnsupportedBaseComponent(): void {
		// A VFREEBUSY is a valid getBaseComponent() candidate (it's neither VTIMEZONE
		// nor carries RECURRENCE-ID), but it's not a type the extraction logic supports.
		$calData = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SabreDAV//SabreDAV//EN\r\nCALSCALE:GREGORIAN\r\nBEGIN:VFREEBUSY\r\nUID:freebusy-only@example.com\r\nDTSTAMP:20240301T080000Z\r\nDTSTART:20240301T090000Z\r\nDTEND:20240301T100000Z\r\nEND:VFREEBUSY\r\nEND:VCALENDAR\r\n";

		$this->expectException(BadRequest::class);
		$this->expectExceptionMessage('A valid calendar object must contain at least one VJOURNAL, VEVENT, or VTODO component type');

		$this->backend->getDenormalizedData($calData);
	}

	public function testCalendarSearch(): void {
		$calendarId = $this->createTestCalendar();

		$uri = static::getUniqueID('calobj');
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		$search1 = $this->backend->calendarSearch(self::UNIT_TEST_USER, [
			'comps' => [
				'VEVENT',
				'VTODO'
			],
			'props' => [
				'SUMMARY',
				'LOCATION'
			],
			'search-term' => 'Test',
		]);
		$this->assertEquals(count($search1), 1);

		// update the card
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:123 Event 🙈
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
ATTENDEE;CN=test:mailto:foo@bar.com
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->updateCalendarObject($calendarId, $uri, $calData);

		$search2 = $this->backend->calendarSearch(self::UNIT_TEST_USER, [
			'comps' => [
				'VEVENT',
				'VTODO'
			],
			'props' => [
				'SUMMARY',
				'LOCATION'
			],
			'search-term' => 'Test',
		]);
		$this->assertEquals(count($search2), 0);

		$search3 = $this->backend->calendarSearch(self::UNIT_TEST_USER, [
			'comps' => [
				'VEVENT',
				'VTODO'
			],
			'props' => [
				'SUMMARY',
				'LOCATION'
			],
			'params' => [
				[
					'property' => 'ATTENDEE',
					'parameter' => 'CN'
				]
			],
			'search-term' => 'Test',
		]);
		$this->assertEquals(count($search3), 1);

		// t matches both summary and attendee's CN, but we want unique results
		$search4 = $this->backend->calendarSearch(self::UNIT_TEST_USER, [
			'comps' => [
				'VEVENT',
				'VTODO'
			],
			'props' => [
				'SUMMARY',
				'LOCATION'
			],
			'params' => [
				[
					'property' => 'ATTENDEE',
					'parameter' => 'CN'
				]
			],
			'search-term' => 't',
		]);
		$this->assertEquals(count($search4), 1);

		$this->backend->deleteCalendarObject($calendarId, $uri);

		$search5 = $this->backend->calendarSearch(self::UNIT_TEST_USER, [
			'comps' => [
				'VEVENT',
				'VTODO'
			],
			'props' => [
				'SUMMARY',
				'LOCATION'
			],
			'params' => [
				[
					'property' => 'ATTENDEE',
					'parameter' => 'CN'
				]
			],
			'search-term' => 't',
		]);
		$this->assertEquals(count($search5), 0);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'searchDataProvider')]
	public function testSearch(bool $isShared, array $searchOptions, int $count): void {
		$calendarId = $this->createTestCalendar();

		$uris = [];
		$calData = [];

		$uris[] = static::getUniqueID('calobj');
		$calData[] = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-1
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$uris[] = static::getUniqueID('calobj');
		$calData[] = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-2
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:123
LOCATION:Test
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$uris[] = static::getUniqueID('calobj');
		$calData[] = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-3
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:123
ATTENDEE;CN=test:mailto:foo@bar.com
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PRIVATE
END:VEVENT
END:VCALENDAR
EOD;

		$uris[] = static::getUniqueID('calobj');
		$calData[] = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8-4
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:123
ATTENDEE;CN=foobar:mailto:test@bar.com
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:CONFIDENTIAL
END:VEVENT
END:VCALENDAR
EOD;

		$uriCount = count($uris);
		for ($i = 0; $i < $uriCount; $i++) {
			$this->backend->createCalendarObject($calendarId,
				$uris[$i], $calData[$i]);
		}

		$calendarInfo = [
			'id' => $calendarId,
			'principaluri' => 'user1',
			'{http://owncloud.org/ns}owner-principal' => $isShared ? 'user2' : 'user1',
		];

		$result = $this->backend->search($calendarInfo, 'Test',
			['SUMMARY', 'LOCATION', 'ATTENDEE'], $searchOptions, null, null);

		$this->assertCount($count, $result);
	}

	public static function searchDataProvider(): array {
		return [
			[false, [], 4],
			[true, ['timerange' => ['start' => new DateTime('2013-09-12 13:00:00'), 'end' => new DateTime('2013-09-12 14:00:00')]], 2],
			[true, ['timerange' => ['start' => new DateTime('2013-09-12 15:00:00'), 'end' => new DateTime('2013-09-12 16:00:00')]], 0],
		];
	}

	public function testSameUriSameIdForDifferentCalendarTypes(): void {
		$calendarId = $this->createTestCalendar();
		$subscriptionId = $this->createTestSubscription();

		$uri = static::getUniqueID('calobj');
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$calData2 = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event 123
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->createCalendarObject($calendarId, $uri, $calData);
		$this->backend->createCalendarObject($subscriptionId, $uri, $calData2, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION);

		$this->assertEquals($calData, $this->backend->getCalendarObject($calendarId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR)['calendardata']);
		$this->assertEquals($calData2, $this->backend->getCalendarObject($subscriptionId, $uri, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION)['calendardata']);
	}

	public function testPurgeAllCachedEventsForSubscription(): void {
		$subscriptionId = $this->createTestSubscription();
		$uri = static::getUniqueID('calobj');
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:ownCloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->createCalendarObject($subscriptionId, $uri, $calData, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION);
		$this->backend->purgeAllCachedEventsForSubscription($subscriptionId);

		$this->assertEquals(null, $this->backend->getCalendarObject($subscriptionId, $uri, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION));
	}

	public static function providesPurgeInvitationsData(): array {
		$all = ['mailto:other@example.org', 'mailto:user@example.org'];
		$other = ['mailto:other@example.org'];
		return [
			'own event' => [CalDavBackend::CALENDAR_TYPE_CALENDAR, false, 'user@example.org', 1, $other],
			'own event, mixed-case address' => [CalDavBackend::CALENDAR_TYPE_CALENDAR, false, 'User@Example.org', 1, $other],
			'own calendar' => [CalDavBackend::CALENDAR_TYPE_CALENDAR, true, 'user@example.org', 1, $other],
			'owner without address' => [CalDavBackend::CALENDAR_TYPE_CALENDAR, false, null, 0, $all],
			'address claimed by two accounts' => [CalDavBackend::CALENDAR_TYPE_CALENDAR, false, 'user@example.org', 2, $all],
			'calendar of two accounts with the same address' => [CalDavBackend::CALENDAR_TYPE_CALENDAR, true, 'user@example.org', 2, $all],
			'cached event of a subscription' => [CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION, false, 'user@example.org', 1, $all],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesPurgeInvitationsData')]
	public function testPurgeInvitationsOfCalendarOwnerOnly(int $calendarType, bool $deleteCalendar, ?string $ownerEmail, int $usersWithEmail, array $expected): void {
		$this->userManager->method('getByEmail')
			->willReturnCallback(fn (string $email) => strtolower($email) === 'user@example.org'
				? array_fill(0, $usersWithEmail, $this->createMock(IUser::class))
				: []);
		$principal = $this->createMock(Principal::class);
		$principal->method('getPrincipalPropertiesByPath')
			->willReturn($ownerEmail === null ? [] : ['{http://sabredav.org/ns}email-address' => $ownerEmail]);
		$backend = new CalDavBackend(
			$this->db,
			$principal,
			$this->userManager,
			$this->createMock(ISecureRandom::class),
			new NullLogger(),
			$this->dispatcher,
			$this->createMock(IConfig::class),
			$this->appConfig,
			$this->sharingBackend,
			$this->federatedCalendarMapper,
			Server::get(CustomPropertiesService::class),
			$this->cacheFactory,
			Server::get(ICrypto::class),
		);
		$calendarId = $calendarType === CalDavBackend::CALENDAR_TYPE_CALENDAR ? $this->createTestCalendar() : $this->createTestSubscription();
		$uri = static::getUniqueID('calobj');
		$uid = static::getUniqueID('uid');
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
UID:$uid
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
END:VEVENT
END:VCALENDAR
EOD;
		$backend->createCalendarObject($calendarId, $uri, $calData, $calendarType);
		foreach (['mailto:user@example.org', 'mailto:other@example.org'] as $organizer) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('calendar_invitations')
				->values([
					'uid' => $qb->createNamedParameter($uid),
					'attendee' => $qb->createNamedParameter('mailto:attendee@example.org'),
					'organizer' => $qb->createNamedParameter($organizer),
					'token' => $qb->createNamedParameter(static::getUniqueID('token')),
					'expiration' => $qb->createNamedParameter(time() + 3600),
				])
				->executeStatement();
		}

		if ($deleteCalendar) {
			$backend->deleteCalendar($calendarId, true);
		} else {
			$backend->deleteCalendarObject($calendarId, $uri, $calendarType, true);
		}

		$qb = $this->db->getQueryBuilder();
		$organizers = $qb->select('organizer')
			->from('calendar_invitations')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->orderBy('organizer')
			->executeQuery()
			->fetchFirstColumn();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('calendar_invitations')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->executeStatement();
		$this->assertEquals($expected, $organizers);
	}

	public function testCalendarMovement(): void {
		$this->backend->createCalendar(self::UNIT_TEST_USER, 'Example', []);

		$this->assertCount(1, $this->backend->getCalendarsForUser(self::UNIT_TEST_USER));

		$calendarInfoUser = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER)[0];

		$this->backend->moveCalendar('Example', self::UNIT_TEST_USER, self::UNIT_TEST_USER1);
		$this->assertCount(0, $this->backend->getCalendarsForUser(self::UNIT_TEST_USER));
		$this->assertCount(1, $this->backend->getCalendarsForUser(self::UNIT_TEST_USER1));

		$calendarInfoUser1 = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER1)[0];
		$this->assertEquals($calendarInfoUser['id'], $calendarInfoUser1['id']);
		$this->assertEquals($calendarInfoUser['uri'], $calendarInfoUser1['uri']);
	}

	public function testSearchPrincipal(): void {
		$myPublic = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20160419T130000
SUMMARY:My Test (public)
CLASS:PUBLIC
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20160419T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-1
END:VEVENT
END:VCALENDAR
EOD;
		$myPrivate = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20160419T130000
SUMMARY:My Test (private)
CLASS:PRIVATE
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20160419T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-2
END:VEVENT
END:VCALENDAR
EOD;
		$myConfidential = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20160419T130000
SUMMARY:My Test (confidential)
CLASS:CONFIDENTIAL
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20160419T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-3
END:VEVENT
END:VCALENDAR
EOD;

		$sharerPublic = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20160419T130000
SUMMARY:Sharer Test (public)
CLASS:PUBLIC
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20160419T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-4
END:VEVENT
END:VCALENDAR
EOD;
		$sharerPrivate = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20160419T130000
SUMMARY:Sharer Test (private)
CLASS:PRIVATE
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20160419T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-5
END:VEVENT
END:VCALENDAR
EOD;
		$sharerConfidential = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20160419T130000
SUMMARY:Sharer Test (confidential)
CLASS:CONFIDENTIAL
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20160419T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-6
END:VEVENT
END:VCALENDAR
EOD;

		$l10n = $this->createMock(IL10N::class);
		$l10n
			->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});
		$config = $this->createMock(IConfig::class);
		$this->userManager->expects($this->any())
			->method('userExists')
			->willReturn(true);
		$this->groupManager->expects($this->any())
			->method('groupExists')
			->willReturn(true);
		$me = self::UNIT_TEST_USER;
		$sharer = self::UNIT_TEST_USER1;
		$this->backend->createCalendar($me, 'calendar-uri-me', []);
		$this->backend->createCalendar($sharer, 'calendar-uri-sharer', []);

		$myCalendars = $this->backend->getCalendarsForUser($me);
		$this->assertCount(1, $myCalendars);

		$sharerCalendars = $this->backend->getCalendarsForUser($sharer);
		$this->assertCount(1, $sharerCalendars);

		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$sharerCalendar = new Calendar($this->backend, $sharerCalendars[0], $l10n, $config, $logger);
		$this->backend->updateShares($sharerCalendar, [
			[
				'href' => 'principal:' . $me,
				'readOnly' => false,
			],
		], []);

		$this->assertCount(2, $this->backend->getCalendarsForUser($me));

		$this->backend->createCalendarObject($myCalendars[0]['id'], 'event0.ics', $myPublic);
		$this->backend->createCalendarObject($myCalendars[0]['id'], 'event1.ics', $myPrivate);
		$this->backend->createCalendarObject($myCalendars[0]['id'], 'event2.ics', $myConfidential);

		$this->backend->createCalendarObject($sharerCalendars[0]['id'], 'event3.ics', $sharerPublic);
		$this->backend->createCalendarObject($sharerCalendars[0]['id'], 'event4.ics', $sharerPrivate);
		$this->backend->createCalendarObject($sharerCalendars[0]['id'], 'event5.ics', $sharerConfidential);

		$mySearchResults = $this->backend->searchPrincipalUri($me, 'Test', ['VEVENT'], ['SUMMARY'], []);
		$sharerSearchResults = $this->backend->searchPrincipalUri($sharer, 'Test', ['VEVENT'], ['SUMMARY'], []);

		$this->assertCount(4, $mySearchResults);
		$this->assertCount(3, $sharerSearchResults);

		$this->assertEqualsCanonicalizing([$myPublic, $myPrivate, $myConfidential, $sharerPublic], array_column($mySearchResults, 'calendardata'));
		$this->assertEqualsCanonicalizing([$sharerPublic, $sharerPrivate, $sharerConfidential], array_column($sharerSearchResults, 'calendardata'));
	}

	private function insertProperty(string $userId, string $path, string $name, mixed $value): void {
		$type = CustomPropertiesBackend::PROPERTY_TYPE_STRING;
		if (is_object($value)) {
			$type = CustomPropertiesBackend::PROPERTY_TYPE_OBJECT;
			$value = str_replace(chr(0), '\x00', serialize($value));
		}

		$query = $this->db->getQueryBuilder();
		$query->insert('properties')
			->values([
				'userid' => $query->createNamedParameter($userId),
				'propertypath' => $query->createNamedParameter($path),
				'propertyname' => $query->createNamedParameter($name),
				'propertyvalue' => $query->createNamedParameter($value),
				'valuetype' => $query->createNamedParameter($type, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function deleteProperties(string ...$userIds): void {
		$query = $this->db->getQueryBuilder();
		$query->delete('properties')
			->where($query->expr()->in('userid', $query->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
	}

	public function testGetCalendarsAddsAdditionalProperties(): void {
		$this->userManager->expects($this->any())
			->method('userExists')
			->willReturn(true);

		$sharee = self::UNIT_TEST_USER;
		$sharer = self::UNIT_TEST_USER1;
		$transparencyKey = '{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp';
		$enabledKey = '{http://owncloud.org/ns}calendar-enabled';
		$readOnlyKey = '{http://owncloud.org/ns}read-only';

		$this->backend->createCalendar($sharee, 'calendar-uri-sharee', [
			$transparencyKey => new ScheduleCalendarTransp('opaque'),
		]);
		$this->backend->createCalendar($sharer, 'calendar-uri-sharer', [
			$transparencyKey => new ScheduleCalendarTransp('opaque'),
		]);
		$sharerCalendar = new Calendar($this->backend, $this->backend->getCalendarsForUser($sharer)[0], $this->createMock(IL10N::class), $this->createMock(IConfig::class), new NullLogger());
		$this->backend->updateShares($sharerCalendar, [
			[
				'href' => 'principal:' . $sharee,
				'readOnly' => true,
			],
		], []);

		$sharedPath = 'calendars/caldav-unit-test/calendar-uri-sharer_shared_by_caldav-unit-test1';
		$ownPath = 'calendars/caldav-unit-test/calendar-uri-sharee';
		try {
			// a sharee can override the transparency, read-only is never applied
			$this->insertProperty('caldav-unit-test', $sharedPath, $transparencyKey, new ScheduleCalendarTransp('opaque'));
			$this->insertProperty('caldav-unit-test', $sharedPath, $enabledKey, '0');
			$this->insertProperty('caldav-unit-test', $sharedPath, $readOnlyKey, '0');
			// on own calendars, stored properties never override the calendar's values
			$this->insertProperty('caldav-unit-test', $ownPath, $transparencyKey, new ScheduleCalendarTransp('transparent'));
			$this->insertProperty('caldav-unit-test', $ownPath, $enabledKey, '0');
			// properties stored by other users or on other paths are not applied
			$this->insertProperty('caldav-unit-test1', $sharedPath, '{http://apple.com/ns/ical/}calendar-color', '#ff0000');
			$this->insertProperty('caldav-unit-test', $ownPath . '/event.ics', '{http://apple.com/ns/ical/}calendar-color', '#00ff00');

			$calendars = [];
			foreach ($this->backend->getCalendarsForUser($sharee) as $calendar) {
				$calendars[$calendar['uri']] = $calendar;
			}
			$this->assertCount(2, $calendars);

			$shared = $calendars['calendar-uri-sharer_shared_by_caldav-unit-test1'];
			$this->assertSame('opaque', $shared[$transparencyKey]->getValue());
			$this->assertSame('0', $shared[$enabledKey]);
			$this->assertTrue($shared[$readOnlyKey]);
			$this->assertNotSame('#ff0000', $shared['{http://apple.com/ns/ical/}calendar-color'] ?? null);

			$own = $calendars['calendar-uri-sharee'];
			$this->assertSame('opaque', $own[$transparencyKey]->getValue());
			$this->assertSame('0', $own[$enabledKey]);
			$this->assertNotSame('#00ff00', $own['{http://apple.com/ns/ical/}calendar-color'] ?? null);

			$calendarByUri = $this->backend->getCalendarByUri($sharee, 'calendar-uri-sharee');
			$this->assertSame('opaque', $calendarByUri[$transparencyKey]->getValue());
			$this->assertSame('0', $calendarByUri[$enabledKey]);
			$ownCalendars = $this->backend->getUsersOwnCalendars($sharee);
			$this->assertCount(1, $ownCalendars);
			$this->assertSame('opaque', $ownCalendars[0][$transparencyKey]->getValue());
			$this->assertSame('0', $ownCalendars[0][$enabledKey]);

			// the sharer's view of the calendar is not affected
			$sharerCalendars = $this->backend->getCalendarsForUser($sharer);
			$this->assertSame('opaque', $sharerCalendars[0][$transparencyKey]->getValue());
			$this->assertArrayNotHasKey($enabledKey, $sharerCalendars[0]);
		} finally {
			$this->deleteProperties('caldav-unit-test', 'caldav-unit-test1');
		}
	}

	public function testGetCalendarsIgnoresUnlistedAndInvalidAdditionalProperties(): void {
		$this->userManager->expects($this->any())
			->method('userExists')
			->willReturn(true);

		$sharee = self::UNIT_TEST_USER;
		$sharer = self::UNIT_TEST_USER1;
		$ownerPrincipalKey = '{http://owncloud.org/ns}owner-principal';
		$publicKey = '{http://owncloud.org/ns}public';
		$displayNameKey = '{DAV:}displayname';
		$colorKey = '{http://apple.com/ns/ical/}calendar-color';

		$this->backend->createCalendar($sharee, 'calendar-uri-sharee', [
			$displayNameKey => 'Own',
			$colorKey => '#000000',
		]);
		$this->backend->createCalendar($sharer, 'calendar-uri-sharer', [
			$displayNameKey => 'Shared',
			$colorKey => '#000000',
		]);
		$sharerCalendar = new Calendar($this->backend, $this->backend->getCalendarsForUser($sharer)[0], $this->createMock(IL10N::class), $this->createMock(IConfig::class), new NullLogger());
		$this->backend->updateShares($sharerCalendar, [
			[
				'href' => 'principal:' . $sharee,
				'readOnly' => true,
			],
		], []);

		$sharedPath = 'calendars/caldav-unit-test/calendar-uri-sharer_shared_by_caldav-unit-test1';
		$ownPath = 'calendars/caldav-unit-test/calendar-uri-sharee';
		try {
			$this->insertProperty('caldav-unit-test', $ownPath, $ownerPrincipalKey, $sharer);
			$this->insertProperty('caldav-unit-test', $ownPath, $publicKey, '1');
			$this->insertProperty('caldav-unit-test', $ownPath, $displayNameKey, 'Stored');
			$this->insertProperty('caldav-unit-test', $ownPath, $colorKey, '#ff0000');
			$this->insertProperty('caldav-unit-test', $sharedPath, $publicKey, '1');
			$this->insertProperty('caldav-unit-test', $sharedPath, $displayNameKey, new Complex('<x/>'));
			$this->insertProperty('caldav-unit-test', $sharedPath, $colorKey, '#00ff00');

			$ownCalendars = [
				$this->backend->getCalendarByUri($sharee, 'calendar-uri-sharee'),
				$this->backend->getUsersOwnCalendars($sharee)[0],
			];
			foreach ($this->backend->getCalendarsForUser($sharee) as $calendar) {
				if ($calendar['uri'] === 'calendar-uri-sharee') {
					$ownCalendars[] = $calendar;
				} else {
					$shared = $calendar;
				}
			}

			$this->assertCount(3, $ownCalendars);
			foreach ($ownCalendars as $own) {
				$this->assertNotSame($sharer, $own[$ownerPrincipalKey] ?? null);
				$this->assertArrayNotHasKey($publicKey, $own);
				$this->assertSame('Own', $own[$displayNameKey]);
				$this->assertSame('#000000', $own[$colorKey]);
			}

			$this->assertArrayNotHasKey($publicKey, $shared);
			$this->assertIsString($shared[$displayNameKey]);
			$this->assertSame('#00ff00', $shared[$colorKey]);
		} finally {
			$this->deleteProperties('caldav-unit-test', 'caldav-unit-test1');
		}
	}

	/**
	 * @throws \OCP\DB\Exception
	 * @throws \Sabre\DAV\Exception\BadRequest
	 */
	public function testPruneOutdatedSyncTokens(): void {
		$calendarId = $this->createTestCalendar();
		$changes = $this->backend->getChangesForCalendar($calendarId, '', 1);
		$syncToken = $changes['syncToken'];

		$uri = static::getUniqueID('calobj');
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		// update the card
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:123 Event 🙈
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
ATTENDEE;CN=test:mailto:foo@bar.com
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->updateCalendarObject($calendarId, $uri, $calData);

		// Keep everything by using a retention duration larger than the row age
		$deleted = $this->backend->pruneOutdatedSyncTokens(0, time());
		self::assertSame(0, $deleted);

		// A retention duration of 0 means everything older than "now" is eligible
		$deleted = $this->backend->pruneOutdatedSyncTokens(0, 0);
		// At least one from the object creation and one from the object update
		$this->assertGreaterThanOrEqual(2, $deleted);
		$changes = $this->backend->getChangesForCalendar($calendarId, $syncToken, 1);
		$this->assertEmpty($changes['added']);
		$this->assertEmpty($changes['modified']);
		$this->assertEmpty($changes['deleted']);

		// Test that objects remain

		// Currently changes are empty
		$changes = $this->backend->getChangesForCalendar($calendarId, $syncToken, 100);
		$this->assertEquals(0, count($changes['added'] + $changes['modified'] + $changes['deleted']));

		// Create card
		$uri = static::getUniqueID('calobj');
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20230910T125139Z
UID:47d15e3ec9
LAST-MODIFIED;VALUE=DATE-TIME:20230910T125139Z
DTSTAMP;VALUE=DATE-TIME:20230910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20230912T130000Z
DTEND;VALUE=DATE-TIME:20230912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		// We now have one add
		$changes = $this->backend->getChangesForCalendar($calendarId, $syncToken, 100);
		$this->assertEquals(1, count($changes['added']));
		$this->assertEmpty($changes['modified']);
		$this->assertEmpty($changes['deleted']);

		// update the card
		$calData = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20230910T125139Z
UID:47d15e3ec9
LAST-MODIFIED;VALUE=DATE-TIME:20230910T125139Z
DTSTAMP;VALUE=DATE-TIME:20230910T125139Z
SUMMARY:123 Event 🙈
DTSTART;VALUE=DATE-TIME:20230912T130000Z
DTEND;VALUE=DATE-TIME:20230912T140000Z
ATTENDEE;CN=test:mailto:foo@bar.com
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->updateCalendarObject($calendarId, $uri, $calData);

		// One add, one modify, but shortened to modify
		$changes = $this->backend->getChangesForCalendar($calendarId, $syncToken, 100);
		$this->assertEmpty($changes['added']);
		$this->assertEquals(1, count($changes['modified']));
		$this->assertEmpty($changes['deleted']);

		// Delete all but last change
		$deleted = $this->backend->pruneOutdatedSyncTokens(1, 0);
		$this->assertEquals(1, $deleted); // We had two changes before, now one

		// Only update should remain
		$changes = $this->backend->getChangesForCalendar($calendarId, $syncToken, 100);
		$this->assertEmpty($changes['added']);
		$this->assertEquals(1, count($changes['modified']));
		$this->assertEmpty($changes['deleted']);

		// Check that no crash occurs when prune is called without current changes
		$deleted = $this->backend->pruneOutdatedSyncTokens(1, 0);
		self::assertSame(0, $deleted);
	}

	/**
	 * @throws \OCP\DB\Exception
	 * @throws \Sabre\DAV\Exception\BadRequest
	 */
	public function testGetChangesForCalendarReportsRecreatedObjectAsAdded(): void {
		$calendarId = $this->createTestCalendar();
		$syncToken = $this->backend->getChangesForCalendar($calendarId, '', 1)['syncToken'];

		$uri = static::getUniqueID('calobj');
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
UID:47d15e3ec7
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
END:VEVENT
END:VCALENDAR
EOD;

		$this->backend->createCalendarObject($calendarId, $uri, $calData);
		$this->backend->deleteCalendarObject($calendarId, $uri);
		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		$changes = $this->backend->getChangesForCalendar($calendarId, $syncToken, 100);
		$this->assertSame([$uri], $changes['added']);
		$this->assertSame([], $changes['modified']);
		$this->assertNotContains($uri, $changes['deleted']);
	}

	/**
	 * @throws \OCP\DB\Exception
	 * @throws \Sabre\DAV\Exception\BadRequest
	 */
	public function testGetChangesForCalendarReturnsOneLatestOperationPerUri(): void {
		$calendarId = $this->createTestCalendar();
		$syncToken = $this->backend->getChangesForCalendar($calendarId, '', 1)['syncToken'];

		$calDataModified = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
UID:47d15e3ec8
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
END:VEVENT
END:VCALENDAR
EOD;
		$calDataDeleted = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
UID:47d15e3ec9
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
END:VEVENT
END:VCALENDAR
EOD;

		$uriModified = static::getUniqueID('calobj');
		$uriDeleted = static::getUniqueID('calobj');
		// several changes per uri, the latest one must win
		$this->backend->createCalendarObject($calendarId, $uriModified, $calDataModified);
		$this->backend->updateCalendarObject($calendarId, $uriModified, $calDataModified);
		$this->backend->updateCalendarObject($calendarId, $uriModified, $calDataModified);
		$this->backend->createCalendarObject($calendarId, $uriDeleted, $calDataDeleted);
		$this->backend->deleteCalendarObject($calendarId, $uriDeleted);

		$changes = $this->backend->getChangesForCalendar($calendarId, $syncToken, 100);
		$this->assertSame([], $changes['added']);
		$this->assertSame([$uriModified], $changes['modified']);
		$this->assertSame([$uriDeleted], $changes['deleted']);
	}

	public function testSearchAndExpandRecurrences(): void {
		$calendarId = $this->createTestCalendar();
		$calendarInfo = [
			'id' => $calendarId,
			'principaluri' => 'user1',
			'{http://owncloud.org/ns}owner-principal' => 'user1',
		];

		$calData = <<<'EOD'
BEGIN:VCALENDAR
PRODID:-//IDN nextcloud.com//Calendar app 4.5.0-alpha.2//EN
CALSCALE:GREGORIAN
VERSION:2.0
BEGIN:VEVENT
CREATED:20230921T133401Z
DTSTAMP:20230921T133448Z
LAST-MODIFIED:20230921T133448Z
SEQUENCE:2
UID:7b7d5d12-683c-48ce-973a-b3e1cb0bae2a
DTSTART;VALUE=DATE:20230912
DTEND;VALUE=DATE:20230913
STATUS:CONFIRMED
SUMMARY:Daily Event
RRULE:FREQ=DAILY
END:VEVENT
END:VCALENDAR
EOD;
		$uri = static::getUniqueID('calobj');
		$this->backend->createCalendarObject($calendarId, $uri, $calData);

		$start = new DateTimeImmutable('2023-09-20T00:00:00Z');
		$end = $start->add(new DateInterval('P14D'));

		$results = $this->backend->search(
			$calendarInfo,
			'',
			[],
			[
				'timerange' => [
					'start' => $start,
					'end' => $end,
				]
			],
			null,
			null,
		);

		$this->assertCount(1, $results);
		$this->assertCount(14, $results[0]['objects']);
		foreach ($results as $result) {
			foreach ($result['objects'] as $object) {
				$this->assertEquals($object['UID'][0], '7b7d5d12-683c-48ce-973a-b3e1cb0bae2a');
				$this->assertEquals($object['SUMMARY'][0], 'Daily Event');
				$this->assertGreaterThanOrEqual(
					$start->getTimestamp(),
					$object['DTSTART'][0]->getTimestamp(),
					'Recurrence starting before requested start',
				);
				$this->assertLessThanOrEqual(
					$end->getTimestamp(),
					$object['DTSTART'][0]->getTimestamp(),
					'Recurrence starting after requested end',
				);
			}
		}
	}

	public function testRestoreChanges(): void {
		$calendarId = $this->createTestCalendar();
		$uri1 = static::getUniqueID('calobj1') . '.ics';
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->createCalendarObject($calendarId, $uri1, $calData);
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec8
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event – UPDATED
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
SEQUENCE:1
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->updateCalendarObject($calendarId, $uri1, $calData);
		$uri2 = static::getUniqueID('calobj2') . '.ics';
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3ec9
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->createCalendarObject($calendarId, $uri2, $calData);
		$changesBefore = $this->backend->getChangesForCalendar($calendarId, null, 1);
		$this->backend->deleteCalendarObject($calendarId, $uri2);
		$uri3 = static::getUniqueID('calobj3') . '.ics';
		$calData = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20130910T125139Z
UID:47d15e3e10
LAST-MODIFIED;VALUE=DATE-TIME:20130910T125139Z
DTSTAMP;VALUE=DATE-TIME:20130910T125139Z
SUMMARY:Test Event
DTSTART;VALUE=DATE-TIME:20130912T130000Z
DTEND;VALUE=DATE-TIME:20130912T140000Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;
		$this->backend->createCalendarObject($calendarId, $uri3, $calData);
		$deleteChanges = $this->db->getQueryBuilder();
		$deleteChanges->delete('calendarchanges')
			->where($deleteChanges->expr()->eq('calendarid', $deleteChanges->createNamedParameter($calendarId)));
		$deleteChanges->executeStatement();

		$this->backend->restoreChanges($calendarId);

		$changesAfter = $this->backend->getChangesForCalendar($calendarId, $changesBefore['syncToken'], 1);
		self::assertEquals([], $changesAfter['added']);
		self::assertEqualsCanonicalizing([$uri1, $uri3], $changesAfter['modified']);
		self::assertEquals([$uri2], $changesAfter['deleted']);
	}

	public function testSearchWithLimitAndTimeRange(): void {
		$calendarId = $this->createTestCalendar();
		$calendarInfo = [
			'id' => $calendarId,
			'principaluri' => 'user1',
			'{http://owncloud.org/ns}owner-principal' => 'user1',
		];

		$testFiles = [
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-1.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-2.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-3.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-4.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-5.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-6.ics',
		];

		foreach ($testFiles as $testFile) {
			$objectUri = static::getUniqueID('search-limit-timerange-');
			$calendarData = \file_get_contents($testFile);
			$this->backend->createCalendarObject($calendarId, $objectUri, $calendarData);
		}

		$start = new DateTimeImmutable('2024-05-06T00:00:00Z');
		$end = $start->add(new DateInterval('P14D'));

		$results = $this->backend->search(
			$calendarInfo,
			'',
			[],
			[
				'timerange' => [
					'start' => $start,
					'end' => $end,
				]
			],
			4,
			null,
		);

		$this->assertCount(2, $results);

		$this->assertEquals('Cake Tasting', $results[0]['objects'][0]['SUMMARY'][0]);
		$this->assertGreaterThanOrEqual(
			$start->getTimestamp(),
			$results[0]['objects'][0]['DTSTART'][0]->getTimestamp(),
			'Recurrence starting before requested start',
		);

		$this->assertEquals('Pasta Day', $results[1]['objects'][0]['SUMMARY'][0]);
		$this->assertGreaterThanOrEqual(
			$start->getTimestamp(),
			$results[1]['objects'][0]['DTSTART'][0]->getTimestamp(),
			'Recurrence starting before requested start',
		);
	}

	public function testSearchWithLimitAndTimeRangeShouldNotReturnMoreObjectsThenLimit(): void {
		$calendarId = $this->createTestCalendar();
		$calendarInfo = [
			'id' => $calendarId,
			'principaluri' => 'user1',
			'{http://owncloud.org/ns}owner-principal' => 'user1',
		];

		$testFiles = [
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-1.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-2.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-3.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-4.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-5.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-6.ics',
		];

		foreach ($testFiles as $testFile) {
			$objectUri = static::getUniqueID('search-limit-timerange-');
			$calendarData = \file_get_contents($testFile);
			$this->backend->createCalendarObject($calendarId, $objectUri, $calendarData);
		}

		$start = new DateTimeImmutable('2024-05-06T00:00:00Z');
		$end = $start->add(new DateInterval('P14D'));

		$results = $this->backend->search(
			$calendarInfo,
			'',
			[],
			[
				'timerange' => [
					'start' => $start,
					'end' => $end,
				]
			],
			1,
			null,
		);

		$this->assertCount(1, $results);

		$this->assertEquals('Cake Tasting', $results[0]['objects'][0]['SUMMARY'][0]);
		$this->assertGreaterThanOrEqual(
			$start->getTimestamp(),
			$results[0]['objects'][0]['DTSTART'][0]->getTimestamp(),
			'Recurrence starting before requested start',
		);
	}

	public function testSearchWithLimitAndTimeRangeShouldReturnObjectsInTheSameOrder(): void {
		$calendarId = $this->createTestCalendar();
		$calendarInfo = [
			'id' => $calendarId,
			'principaluri' => 'user1',
			'{http://owncloud.org/ns}owner-principal' => 'user1',
		];

		$testFiles = [
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-1.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-2.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-3.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-4.ics',
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-6.ics', // <-- intentional!
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-5.ics',
		];

		foreach ($testFiles as $testFile) {
			$objectUri = static::getUniqueID('search-limit-timerange-');
			$calendarData = \file_get_contents($testFile);
			$this->backend->createCalendarObject($calendarId, $objectUri, $calendarData);
		}

		$start = new DateTimeImmutable('2024-05-06T00:00:00Z');
		$end = $start->add(new DateInterval('P14D'));

		$results = $this->backend->search(
			$calendarInfo,
			'',
			[],
			[
				'timerange' => [
					'start' => $start,
					'end' => $end,
				]
			],
			2,
			null,
		);

		$this->assertCount(2, $results);

		$this->assertEquals('Cake Tasting', $results[0]['objects'][0]['SUMMARY'][0]);
		$this->assertGreaterThanOrEqual(
			$start->getTimestamp(),
			$results[0]['objects'][0]['DTSTART'][0]->getTimestamp(),
			'Recurrence starting before requested start',
		);

		$this->assertEquals('Pasta Day', $results[1]['objects'][0]['SUMMARY'][0]);
		$this->assertGreaterThanOrEqual(
			$start->getTimestamp(),
			$results[1]['objects'][0]['DTSTART'][0]->getTimestamp(),
			'Recurrence starting before requested start',
		);
	}

	public function testSearchShouldReturnObjectsInTheSameOrderMissingDate(): void {
		$calendarId = $this->createTestCalendar();
		$calendarInfo = [
			'id' => $calendarId,
			'principaluri' => 'user1',
			'{http://owncloud.org/ns}owner-principal' => 'user1',
		];

		$testFiles = [
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-6.ics', // <-- intentional!
			__DIR__ . '/../test_fixtures/caldav-search-limit-timerange-5.ics',
			__DIR__ . '/../test_fixtures/caldav-search-missing-start-1.ics',
			__DIR__ . '/../test_fixtures/caldav-search-missing-start-2.ics',
		];

		foreach ($testFiles as $testFile) {
			$objectUri = static::getUniqueID('search-return-objects-in-same-order-');
			$calendarData = \file_get_contents($testFile);
			$this->backend->createCalendarObject($calendarId, $objectUri, $calendarData);
		}

		$results = $this->backend->search(
			$calendarInfo,
			'',
			[],
			[],
			4,
			null,
		);

		$this->assertCount(4, $results);

		$this->assertEquals('Cake Tasting', $results[0]['objects'][0]['SUMMARY'][0]);
		$this->assertEquals('Pasta Day', $results[1]['objects'][0]['SUMMARY'][0]);
		$this->assertEquals('Missing DTSTART 1', $results[2]['objects'][0]['SUMMARY'][0]);
		$this->assertEquals('Missing DTSTART 2', $results[3]['objects'][0]['SUMMARY'][0]);
	}

	public function testSearchByUri(): void {
		$calendarId = $this->createTestCalendar();
		$uris = [];
		$calData = [];

		$uris[] = static::getUniqueID('calobj');
		$calData[] = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20260323T093039Z
UID:search-by-uri-test1
LAST-MODIFIED;VALUE=DATE-TIME:20260323T093039Z
DTSTAMP;VALUE=DATE-TIME:20260323T093039Z
SUMMARY:First Test Event
DTSTART;VALUE=DATE-TIME:20260323T093039Z
DTEND;VALUE=DATE-TIME:20260323T093039Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		$uris[] = static::getUniqueID('calobj');
		$calData[] = <<<'EOD'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:Nextcloud Calendar
BEGIN:VEVENT
CREATED;VALUE=DATE-TIME:20260323T093039Z
UID:search-by-uri-test2
LAST-MODIFIED;VALUE=DATE-TIME:20260323T093039Z
DTSTAMP;VALUE=DATE-TIME:20260323T093039Z
SUMMARY:Second Test Event
DTSTART;VALUE=DATE-TIME:20260323T093039Z
DTEND;VALUE=DATE-TIME:20260323T093039Z
CLASS:PUBLIC
END:VEVENT
END:VCALENDAR
EOD;

		foreach ($uris as $i => $uri) {
			$this->backend->createCalendarObject($calendarId, $uri, $calData[$i]);
		}

		$calendarInfo = [
			'id' => $calendarId,
			'principaluri' => 'user1',
			'{http://owncloud.org/ns}owner-principal' => 'user1',
		];

		// Searching by first event's URI returns this event
		$results = $this->backend->search($calendarInfo, '', [], ['uri' => $uris[0]], null, null);
		$this->assertCount(1, $results);
		$this->assertEquals($uris[0], $results[0]['uri']);

		// Searching by second event's URI returns this event
		$results = $this->backend->search($calendarInfo, '', [], ['uri' => $uris[1]], null, null);
		$this->assertCount(1, $results);
		$this->assertEquals($uris[1], $results[0]['uri']);

		// Searching by a non-existent URI returns nothing
		$result = $this->backend->search($calendarInfo, '', [], ['uri' => 'nonexistant.ical'], null, null);
		$this->assertCount(0, $result);
	}

	public function testUnshare(): void {
		$principalGroup = 'principal:' . self::UNIT_TEST_GROUP;
		$principalUser = 'principal:' . self::UNIT_TEST_USER;

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')
			->willReturnCallback(fn ($text, $parameters = []) => vsprintf($text, $parameters));
		$config = $this->createMock(IConfig::class);
		$logger = new NullLogger();

		$this->groupManager->expects($this->once())
			->method('groupExists')
			->willReturn(true);
		$auditEvents = $this->captureAuditEvents();

		$calendarId = $this->createTestCalendar();
		$calendarInfo = $this->backend->getCalendarById($calendarId);

		$calendar = new Calendar($this->backend, $calendarInfo, $l10n, $config, $logger);

		$this->backend->updateShares(
			shareable: $calendar,
			add: [
				['href' => $principalGroup, 'readOnly' => false]
			],
			remove: []
		);

		$this->backend->unshare(
			shareable: $calendar,
			principal: $principalUser
		);

		$this->assertSame([
			['dav.calendar.created', [
				'calendarId' => $calendarId,
				'owner' => self::UNIT_TEST_USER,
				'uri' => 'Example',
			]],
			['dav.calendar_share.updated', [
				'calendarId' => $calendarId,
				'owner' => self::UNIT_TEST_USER,
				'added' => $principalGroup,
				'removed' => '',
			]],
		], array_map(
			static fn (CriticalActionPerformedEvent $event): array => [$event->getOperation(), $event->getParameters()],
			$auditEvents->getArrayCopy(),
		));
	}

	public function testDefaultAlarmProperties(): void {
		$calendarId = $this->createTestCalendar();

		// Test setting both default alarm properties
		$patch = new PropPatch([
			'{http://nextcloud.com/ns}default-alarm-part-day' => -900,
			'{http://nextcloud.com/ns}default-alarm-full-day' => -3600,
		]);
		$this->backend->updateCalendar($calendarId, $patch);
		$patch->commit();

		// Verify the properties were set
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $calendars);
		$this->assertEquals(-900, $calendars[0]['{http://nextcloud.com/ns}default-alarm-part-day']);
		$this->assertEquals(-3600, $calendars[0]['{http://nextcloud.com/ns}default-alarm-full-day']);

		// Test updating to different values
		$patch = new PropPatch([
			'{http://nextcloud.com/ns}default-alarm-part-day' => -86400,
			'{http://nextcloud.com/ns}default-alarm-full-day' => -43200,
		]);
		$this->backend->updateCalendar($calendarId, $patch);
		$patch->commit();

		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertEquals(-86400, $calendars[0]['{http://nextcloud.com/ns}default-alarm-part-day']);
		$this->assertEquals(-43200, $calendars[0]['{http://nextcloud.com/ns}default-alarm-full-day']);

		// Test setting to null
		$patch = new PropPatch([
			'{http://nextcloud.com/ns}default-alarm-part-day' => null,
			'{http://nextcloud.com/ns}default-alarm-full-day' => null,
		]);
		$this->backend->updateCalendar($calendarId, $patch);
		$patch->commit();

		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertNull($calendars[0]['{http://nextcloud.com/ns}default-alarm-part-day']);
		$this->assertNull($calendars[0]['{http://nextcloud.com/ns}default-alarm-full-day']);

		// Clean up
		$this->backend->deleteCalendar($calendars[0]['id'], true);
	}

	public function testSearchPrincipalWithTimeRange(): void {
		$myPublic = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20131027T130000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
SUMMARY:My Test (public)
CLASS:PUBLIC
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20131027T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-1
END:VEVENT
END:VCALENDAR
EOD;
		$myPrivate = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20131027T130000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
SUMMARY:My Test (private)
CLASS:PRIVATE
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20131027T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-2
END:VEVENT
END:VCALENDAR
EOD;
		$myConfidential = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20131027T130000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
SUMMARY:My Test (confidential)
CLASS:CONFIDENTIAL
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20131027T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-3
END:VEVENT
END:VCALENDAR
EOD;

		$sharerPublic = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20131027T130000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
SUMMARY:Sharer Test (public)
CLASS:PUBLIC
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20131027T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-4
END:VEVENT
END:VCALENDAR
EOD;
		$sharerPrivate = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20131027T130000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
SUMMARY:Sharer Test (private)
CLASS:PRIVATE
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20131027T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-5
END:VEVENT
END:VCALENDAR
EOD;
		$sharerConfidential = <<<EOD
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//dmfs.org//mimedir.icalendar//EN
BEGIN:VTIMEZONE
TZID:Europe/Berlin
X-LIC-LOCATION:Europe/Berlin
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
BEGIN:VEVENT
DTSTART;TZID=Europe/Berlin:20131027T130000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
SUMMARY:Sharer Test (confidential)
CLASS:CONFIDENTIAL
TRANSP:OPAQUE
STATUS:CONFIRMED
DTEND;TZID=Europe/Berlin:20131027T140000
LAST-MODIFIED:20160419T074202Z
DTSTAMP:20160419T074202Z
CREATED:20160419T074202Z
UID:2e468c48-7860-492e-bc52-92fa0daeeccf.1461051722310-6
END:VEVENT
END:VCALENDAR
EOD;

		$l10n = $this->createMock(IL10N::class);
		$l10n
			->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});
		$config = $this->createMock(IConfig::class);
		$this->userManager->expects($this->any())
			->method('userExists')
			->willReturn(true);
		$this->groupManager->expects($this->any())
			->method('groupExists')
			->willReturn(true);
		$me = self::UNIT_TEST_USER;
		$sharer = self::UNIT_TEST_USER1;
		$this->backend->createCalendar($me, 'calendar-uri-me', []);
		$this->backend->createCalendar($sharer, 'calendar-uri-sharer', []);
		$myCalendars = $this->backend->getCalendarsForUser($me);
		$this->assertCount(1, $myCalendars);
		$sharerCalendars = $this->backend->getCalendarsForUser($sharer);
		$this->assertCount(1, $sharerCalendars);
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$sharerCalendar = new Calendar($this->backend, $sharerCalendars[0], $l10n, $config, $logger);
		$this->backend->updateShares($sharerCalendar, [
			[
				'href' => 'principal:' . $me,
				'readOnly' => false,
			],
		], []);
		$this->assertCount(2, $this->backend->getCalendarsForUser($me));
		$this->backend->createCalendarObject($myCalendars[0]['id'], 'event0.ics', $myPublic);
		$this->backend->createCalendarObject($myCalendars[0]['id'], 'event1.ics', $myPrivate);
		$this->backend->createCalendarObject($myCalendars[0]['id'], 'event2.ics', $myConfidential);
		$this->backend->createCalendarObject($sharerCalendars[0]['id'], 'event3.ics', $sharerPublic);
		$this->backend->createCalendarObject($sharerCalendars[0]['id'], 'event4.ics', $sharerPrivate);
		$this->backend->createCalendarObject($sharerCalendars[0]['id'], 'event5.ics', $sharerConfidential);

		$mySearchResults = $this->backend->searchPrincipalUri(
			$me,
			'Test',
			['VEVENT'],
			['SUMMARY'],
			[],
			[
				'timerange' => [
					'start' => new DateTimeImmutable('2013-10-27 11:00:00', new DateTimeZone('UTC')),
					'end' => new DateTimeImmutable('2013-10-27 14:00:00', new DateTimeZone('UTC')),
				],
			]
		);
		$sharerSearchResults = $this->backend->searchPrincipalUri($sharer, 'Test', ['VEVENT'], ['SUMMARY'], []);

		// Results with a time range are filtered but not expanded: the original
		// DTSTART and RRULE are preserved (callers expand the occurrence themselves).
		// Results without a time range are likewise not expanded.
		$this->assertCount(4, $mySearchResults);
		$this->assertCount(3, $sharerSearchResults);
		$this->assertEqualsCanonicalizing([$myPublic, $myPrivate, $myConfidential, $sharerPublic], array_column($mySearchResults, 'calendardata'));
		$this->assertEqualsCanonicalizing([$sharerPublic, $sharerPrivate, $sharerConfidential], array_column($sharerSearchResults, 'calendardata'));
	}

	private function buildFederatedCalendarEntity(int $state): FederatedCalendarEntity {
		$entity = new FederatedCalendarEntity();
		$entity->setId(10);
		$entity->setPrincipaluri(self::UNIT_TEST_USER);
		$entity->setUri('federated-cal');
		$entity->setDisplayName('Federated calendar');
		$entity->setComponents('VEVENT');
		$entity->setSharedBy('sharer@nextcloud.remote');
		$entity->setState($state);
		return $entity;
	}

	public function testGetFederatedCalendarsForUserOnlyQueriesAcceptedCalendars(): void {
		$entity = $this->buildFederatedCalendarEntity(FederatedCalendarEntity::STATE_ACCEPTED);
		$this->federatedCalendarMapper->expects(self::once())
			->method('findByPrincipalUri')
			->with(self::UNIT_TEST_USER, FederatedCalendarEntity::STATE_ACCEPTED)
			->willReturn([$entity]);

		$calendars = $this->backend->getFederatedCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertCount(1, $calendars);
		$this->assertSame($entity->getId(), $calendars[0]['id']);
	}

	public function testGetFederatedCalendarByUriReturnsAcceptedCalendar(): void {
		$entity = $this->buildFederatedCalendarEntity(FederatedCalendarEntity::STATE_ACCEPTED);
		$this->federatedCalendarMapper->expects(self::once())
			->method('findByUri')
			->with(self::UNIT_TEST_USER, 'federated-cal')
			->willReturn($entity);

		$calendarInfo = $this->backend->getFederatedCalendarByUri(self::UNIT_TEST_USER, 'federated-cal');
		$this->assertNotNull($calendarInfo);
		$this->assertSame($entity->getId(), $calendarInfo['id']);
	}

	public function testGetFederatedCalendarByUriHidesPendingCalendar(): void {
		$entity = $this->buildFederatedCalendarEntity(FederatedCalendarEntity::STATE_PENDING);
		$this->federatedCalendarMapper->expects(self::once())
			->method('findByUri')
			->with(self::UNIT_TEST_USER, 'federated-cal')
			->willReturn($entity);

		$this->assertNull($this->backend->getFederatedCalendarByUri(self::UNIT_TEST_USER, 'federated-cal'));
	}

	public function testDisableAlarmNotificationsProperty(): void {
		$calendarId = $this->backend->createCalendar(self::UNIT_TEST_USER, 'DisableAlarmNotificationsTest', []);

		// Default should be false
		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertFalse((bool)($calendars[0]['{http://nextcloud.com/ns}disable-alarm-notifications'] ?? false));

		// Update to true ('1')
		$patch = new PropPatch([
			'{http://nextcloud.com/ns}disable-alarm-notifications' => '1',
		]);
		$this->backend->updateCalendar($calendarId, $patch);
		$patch->commit();

		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertTrue((bool)($calendars[0]['{http://nextcloud.com/ns}disable-alarm-notifications'] ?? false));

		// Update to false ('0')
		$patch = new PropPatch([
			'{http://nextcloud.com/ns}disable-alarm-notifications' => '0',
		]);
		$this->backend->updateCalendar($calendarId, $patch);
		$patch->commit();

		$calendars = $this->backend->getCalendarsForUser(self::UNIT_TEST_USER);
		$this->assertFalse((bool)($calendars[0]['{http://nextcloud.com/ns}disable-alarm-notifications'] ?? false));

		// Clean up
		$this->backend->deleteCalendar($calendars[0]['id'], true);
	}
}
