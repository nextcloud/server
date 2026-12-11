<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Reminder;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Reminder\Backend as ReminderBackend;
use OCA\DAV\Db\PropertyMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[Group('DB')]
class BackendTest extends TestCase {
	private IDBConnection $db;
	private ReminderBackend $reminderBackend;
	private ITimeFactory&MockObject $timeFactory;

	protected function setUp(): void {
		parent::setUp();

		$this->db = Server::get(IDBConnection::class);

		$query = $this->db->getQueryBuilder();
		$query->delete('calendar_reminders')->executeStatement();
		$query->delete('calendarobjects')->executeStatement();
		$query->delete('calendars')->executeStatement();
		$query->delete('properties')->executeStatement();

		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->reminderBackend = new ReminderBackend($this->db, $this->timeFactory, new PropertyMapper($this->db));

		$this->createRemindersTestSet();
	}

	protected function tearDown(): void {
		$query = $this->db->getQueryBuilder();
		$query->delete('calendar_reminders')->executeStatement();
		$query->delete('calendarobjects')->executeStatement();
		$query->delete('calendars')->executeStatement();
		$query->delete('properties')->executeStatement();

		parent::tearDown();
	}

	public function testCleanRemindersForEvent(): void {
		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(4, $rows);

		$this->reminderBackend->cleanRemindersForEvent(1);

		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(2, $rows);
	}

	public function testCleanRemindersForCalendar(): void {
		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(4, $rows);

		$this->reminderBackend->cleanRemindersForCalendar(1);

		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(1, $rows);
	}

	public function testRemoveReminder(): void {
		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(4, $rows);

		$this->reminderBackend->removeReminder((int)$rows[3]['id']);

		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(3, $rows);
	}

	public function testGetRemindersToProcess(): void {
		$this->timeFactory->expects($this->exactly(1))
			->method('getTime')
			->with()
			->willReturn(123457);

		$rows = $this->reminderBackend->getRemindersToProcess();

		$this->assertCount(2, $rows);
		unset($rows[0]['id']);
		unset($rows[1]['id']);
		$rows = array_column($rows, null, 'type');
		ksort($rows);
		foreach ($rows as $type => $row) {
			if (is_resource($row['calendardata'])) {
				$rows[$type]['calendardata'] = stream_get_contents($row['calendardata']);
			}
		}

		$expected1 = [
			'calendar_id' => 1,
			'object_id' => 1,
			'is_recurring' => false,
			'uid' => 'asd',
			'recurrence_id' => 123458,
			'is_recurrence_exception' => false,
			'event_hash' => 'asd123',
			'alarm_hash' => 'asd567',
			'type' => 'EMAIL',
			'is_relative' => true,
			'notification_date' => 123456,
			'is_repeat_based' => false,
			'calendardata' => 'Calendar data 123',
			'classification' => CalDavBackend::CLASSIFICATION_PRIVATE,
			'displayname' => 'Displayname 123',
			'principaluri' => 'principals/users/user001',
			'uri' => 'personal',
			'disable_alarm_notifications' => false,
		];
		$expected2 = [
			'calendar_id' => 1,
			'object_id' => 1,
			'is_recurring' => false,
			'uid' => 'asd',
			'recurrence_id' => 123458,
			'is_recurrence_exception' => false,
			'event_hash' => 'asd123',
			'alarm_hash' => 'asd567',
			'type' => 'AUDIO',
			'is_relative' => true,
			'notification_date' => 123456,
			'is_repeat_based' => false,
			'calendardata' => 'Calendar data 123',
			'classification' => CalDavBackend::CLASSIFICATION_PRIVATE,
			'displayname' => 'Displayname 123',
			'principaluri' => 'principals/users/user001',
			'uri' => 'personal',
			'disable_alarm_notifications' => false,
		];

		$this->assertSame(['AUDIO' => $expected2, 'EMAIL' => $expected1], $rows);
	}

	public function testGetRemindersToProcessReturnsSimultaneousRemindersOfDifferentEvents(): void {
		$this->timeFactory->method('getTime')
			->willReturn(123457);
		$this->reminderBackend->insertReminder(1, 2, 'fgh', false, 123458, false, 'asd123', 'asd567', 'EMAIL', true, 123456, false);

		$rows = $this->reminderBackend->getRemindersToProcess();

		$emailReminders = array_filter($rows, static fn (array $row): bool => $row['type'] === 'EMAIL');
		$this->assertEqualsCanonicalizing([1, 2], array_column($emailReminders, 'object_id'));
	}

	public function testGetAllScheduledRemindersForEvent(): void {
		$rows = $this->reminderBackend->getAllScheduledRemindersForEvent(1);

		$this->assertCount(2, $rows);
		unset($rows[0]['id']);
		unset($rows[1]['id']);
		$rows = array_column($rows, null, 'type');

		$this->assertSame([
			'calendar_id' => 1,
			'object_id' => 1,
			'is_recurring' => false,
			'uid' => 'asd',
			'recurrence_id' => 123458,
			'is_recurrence_exception' => false,
			'event_hash' => 'asd123',
			'alarm_hash' => 'asd567',
			'type' => 'EMAIL',
			'is_relative' => true,
			'notification_date' => 123456,
			'is_repeat_based' => false,
		], $rows['EMAIL']);
		$this->assertSame([
			'calendar_id' => 1,
			'object_id' => 1,
			'is_recurring' => false,
			'uid' => 'asd',
			'recurrence_id' => 123458,
			'is_recurrence_exception' => false,
			'event_hash' => 'asd123',
			'alarm_hash' => 'asd567',
			'type' => 'AUDIO',
			'is_relative' => true,
			'notification_date' => 123456,
			'is_repeat_based' => false,
		], $rows['AUDIO']);
	}

	public function testInsertReminder(): void {
		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(4, $rows);

		$this->reminderBackend->insertReminder(42, 1337, 'uid99', true, 12345678,
			true, 'hash99', 'hash42', 'AUDIO', false, 12345670, false);

		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->orderBy('id')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(5, $rows);

		unset($rows[4]['id']);

		$this->assertEquals($rows[4], [
			'calendar_id' => '42',
			'object_id' => '1337',
			'is_recurring' => '1',
			'uid' => 'uid99',
			'recurrence_id' => '12345678',
			'is_recurrence_exception' => '1',
			'event_hash' => 'hash99',
			'alarm_hash' => 'hash42',
			'type' => 'AUDIO',
			'is_relative' => '0',
			'notification_date' => '12345670',
			'is_repeat_based' => '0',
		]);
	}

	public function testUpdateReminder(): void {
		$query = $this->db->getQueryBuilder();
		$rows = $query->select('*')
			->from('calendar_reminders')
			->orderBy('id')
			->executeQuery()
			->fetchAllAssociative();

		$this->assertCount(4, $rows);

		$this->assertEquals($rows[3]['notification_date'], 123600);

		$reminderId = (int)$rows[3]['id'];
		$newNotificationDate = 123700;

		$this->reminderBackend->updateReminder($reminderId, $newNotificationDate);

		$query = $this->db->getQueryBuilder();
		$row = $query->select('notification_date')
			->from('calendar_reminders')
			->where($query->expr()->eq('id', $query->createNamedParameter($reminderId)))
			->executeQuery()
			->fetchAssociative();

		$this->assertEquals((int)$row['notification_date'], 123700);
	}

	public function testIsReminderMutedForPrincipalUsesCalendarColumnForOwner(): void {
		$reminder = [
			'principaluri' => 'principals/users/user001',
			'uri' => 'personal',
			'disable_alarm_notifications' => true,
		];

		$this->assertTrue($this->reminderBackend->isReminderMutedForPrincipal($reminder, 'principals/users/user001'));
	}

	public function testIsReminderMutedForPrincipalIsFalseForShareeWithoutProperty(): void {
		$reminder = [
			'principaluri' => 'principals/users/user001',
			'uri' => 'personal',
			'disable_alarm_notifications' => false,
		];

		$this->assertFalse($this->reminderBackend->isReminderMutedForPrincipal($reminder, 'principals/users/user002'));
	}

	public function testIsReminderMutedForPrincipalReadsShareePropertyOverride(): void {
		$reminder = [
			'principaluri' => 'principals/users/user001',
			'uri' => 'personal',
			// Owner has not muted their own calendar ...
			'disable_alarm_notifications' => false,
		];
		// ... but the sharee muted their own view of it.
		$path = 'calendars/user002/personal_shared_by_user001';

		$query = $this->db->getQueryBuilder();
		$query->insert('properties')
			->values([
				'userid' => $query->createNamedParameter('user002'),
				'propertypath' => $query->createNamedParameter($path),
				'propertyname' => $query->createNamedParameter('{http://nextcloud.com/ns}disable-alarm-notifications'),
				'propertyvalue' => $query->createNamedParameter('1'),
				'valuetype' => $query->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();

		$this->assertTrue($this->reminderBackend->isReminderMutedForPrincipal($reminder, 'principals/users/user002'));
	}

	private function createRemindersTestSet(): void {
		$query = $this->db->getQueryBuilder();
		$query->insert('calendars')
			->values([
				'id' => $query->createNamedParameter(1),
				'principaluri' => $query->createNamedParameter('principals/users/user001'),
				'displayname' => $query->createNamedParameter('Displayname 123'),
				'uri' => $query->createNamedParameter('personal'),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendars')
			->values([
				'id' => $query->createNamedParameter(99),
				'principaluri' => $query->createNamedParameter('principals/users/user002'),
				'displayname' => $query->createNamedParameter('Displayname 99'),
				'uri' => $query->createNamedParameter('personal'),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendarobjects')
			->values([
				'id' => $query->createNamedParameter(1),
				'calendardata' => $query->createNamedParameter('Calendar data 123', IQueryBuilder::PARAM_LOB),
				'classification' => $query->createNamedParameter(CalDavBackend::CLASSIFICATION_PRIVATE),
				'uri' => $query->createNamedParameter('event-1.ics'),
				'uid' => $query->createNamedParameter('event-1'),
				'calendarid' => $query->createNamedParameter(1),
				'size' => $query->createNamedParameter(42),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendarobjects')
			->values([
				'id' => $query->createNamedParameter(2),
				'calendardata' => $query->createNamedParameter('Calendar data 456', IQueryBuilder::PARAM_LOB),
				'uri' => $query->createNamedParameter('event-2.ics'),
				'uid' => $query->createNamedParameter('event-2'),
				'calendarid' => $query->createNamedParameter(1),
				'size' => $query->createNamedParameter(42),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendarobjects')
			->values([
				'id' => $query->createNamedParameter(10),
				'calendardata' => $query->createNamedParameter('Calendar data 789', IQueryBuilder::PARAM_LOB),
				'uri' => $query->createNamedParameter('event-3.ics'),
				'uid' => $query->createNamedParameter('event-3'),
				'calendarid' => $query->createNamedParameter(99),
				'size' => $query->createNamedParameter(42),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendar_reminders')
			->values([
				'calendar_id' => $query->createNamedParameter(1),
				'object_id' => $query->createNamedParameter(1),
				'uid' => $query->createNamedParameter('asd'),
				'is_recurring' => $query->createNamedParameter(0),
				'recurrence_id' => $query->createNamedParameter(123458),
				'is_recurrence_exception' => $query->createNamedParameter(0),
				'event_hash' => $query->createNamedParameter('asd123'),
				'alarm_hash' => $query->createNamedParameter('asd567'),
				'type' => $query->createNamedParameter('EMAIL'),
				'is_relative' => $query->createNamedParameter(1),
				'notification_date' => $query->createNamedParameter(123456),
				'is_repeat_based' => $query->createNamedParameter(0),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendar_reminders')
			->values([
				'calendar_id' => $query->createNamedParameter(1),
				'object_id' => $query->createNamedParameter(1),
				'uid' => $query->createNamedParameter('asd'),
				'is_recurring' => $query->createNamedParameter(0),
				'recurrence_id' => $query->createNamedParameter(123458),
				'is_recurrence_exception' => $query->createNamedParameter(0),
				'event_hash' => $query->createNamedParameter('asd123'),
				'alarm_hash' => $query->createNamedParameter('asd567'),
				'type' => $query->createNamedParameter('AUDIO'),
				'is_relative' => $query->createNamedParameter(1),
				'notification_date' => $query->createNamedParameter(123456),
				'is_repeat_based' => $query->createNamedParameter(0),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendar_reminders')
			->values([
				'calendar_id' => $query->createNamedParameter(1),
				'object_id' => $query->createNamedParameter(2),
				'uid' => $query->createNamedParameter('asd'),
				'is_recurring' => $query->createNamedParameter(0),
				'recurrence_id' => $query->createNamedParameter(123900),
				'is_recurrence_exception' => $query->createNamedParameter(0),
				'event_hash' => $query->createNamedParameter('asd123'),
				'alarm_hash' => $query->createNamedParameter('asd567'),
				'type' => $query->createNamedParameter('EMAIL'),
				'is_relative' => $query->createNamedParameter(1),
				'notification_date' => $query->createNamedParameter(123499),
				'is_repeat_based' => $query->createNamedParameter(0),
			])
			->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('calendar_reminders')
			->values([
				'calendar_id' => $query->createNamedParameter(99),
				'object_id' => $query->createNamedParameter(10),
				'uid' => $query->createNamedParameter('asd'),
				'is_recurring' => $query->createNamedParameter(0),
				'recurrence_id' => $query->createNamedParameter(123900),
				'is_recurrence_exception' => $query->createNamedParameter(0),
				'event_hash' => $query->createNamedParameter('asd123'),
				'alarm_hash' => $query->createNamedParameter('asd567'),
				'type' => $query->createNamedParameter('DISPLAY'),
				'is_relative' => $query->createNamedParameter(1),
				'notification_date' => $query->createNamedParameter(123600),
				'is_repeat_based' => $query->createNamedParameter(0),
			])
			->executeStatement();
	}
}
