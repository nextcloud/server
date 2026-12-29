<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Schedule;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Schedule\IMipPlugin;
use OCA\DAV\CalDAV\Schedule\InvitationSender;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Sabre\VObject\ITip\Message;
use Sabre\VObject\Reader;
use Test\TestCase;

class InvitationSenderTest extends TestCase {
	private const DELETED_AT = '{http://nextcloud.com/ns}deleted-at';

	private IMipPlugin&MockObject $imipPlugin;
	private CalDavBackend&MockObject $backend;
	private IUserManager&MockObject $userManager;
	private InvitationSender $sender;

	/** @var list<string> */
	private array $sentTo = [];
	/** @var array<string, string> status by recipient */
	private array $results = [];

	protected function setUp(): void {
		parent::setUp();

		$this->imipPlugin = $this->createMock(IMipPlugin::class);
		$this->imipPlugin->method('schedule')->willReturnCallback(function (Message $message): void {
			$this->sentTo[] = $message->recipient;
			$message->scheduleStatus = $this->results[$message->recipient] ?? '1.1;Sent';
		});
		$this->backend = $this->createMock(CalDavBackend::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->sender = new InvitationSender(
			$this->imipPlugin,
			$this->backend,
			$this->userManager,
			$this->createMock(LoggerInterface::class),
		);
	}

	private static function calendarData(int $sequence = 1, array $attendees = ['a', 'b', 'c', 'd']): string {
		$lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Test//EN', 'BEGIN:VEVENT', 'UID:uid-1', 'DTSTAMP:20260101T000000Z',
			'DTSTART:20300101T100000Z', 'SEQUENCE:' . $sequence, 'ORGANIZER:mailto:alice@example.com'];
		foreach ($attendees as $attendee) {
			$lines[] = 'ATTENDEE;SCHEDULE-STATUS=1.1:mailto:' . $attendee . '@example.com';
		}
		return implode("\r\n", [...$lines, 'END:VEVENT', 'END:VCALENDAR', '']);
	}

	private static function object(string $calendarData, string $etag = '"1"', ?int $deletedAt = null): array {
		return ['calendardata' => $calendarData, 'etag' => $etag, self::DELETED_AT => $deletedAt];
	}

	private function data(array $recipients = ['a', 'b', 'c', 'd'], array $overrides = []): array {
		return $overrides + [
			'userId' => 'alice',
			'calendarId' => 42,
			'objectUri' => 'event.ics',
			'oldObject' => null,
			'messages' => array_map(static fn (string $recipient): array => [
				'uid' => 'uid-1',
				'component' => 'VEVENT',
				'method' => 'REQUEST',
				'sequence' => 1,
				'sender' => 'mailto:alice@example.com',
				'senderName' => 'Alice',
				'recipient' => 'mailto:' . $recipient . '@example.com',
				'recipientName' => null,
				'message' => self::calendarData(),
			], $recipients),
		];
	}

	/** @return array<string, string> */
	private static function statuses(string $calendarData): array {
		$statuses = [];
		foreach (Reader::read($calendarData)->VEVENT->ATTENDEE as $attendee) {
			$statuses[$attendee->getNormalizedValue()] = (string)$attendee['SCHEDULE-STATUS'];
		}
		return $statuses;
	}

	public function testDoesNotTouchTheEventWhenAllAreSent(): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('alice')->willReturn($user);
		$users = [];
		$this->imipPlugin->method('setUser')->willReturnCallback(static function (?IUser $user) use (&$users): void {
			$users[] = $user;
		});
		$this->backend->expects($this->never())->method('updateSchedulingStatus');

		$this->assertSame(0, $this->sender->send($this->data()));
		$this->assertCount(4, $this->sentTo);
		$this->assertSame([$user, null], $users);
	}

	public function testStoresTheFailureOfOneAttendee(): void {
		$this->results = ['mailto:b@example.com' => '5.0;Failed'];
		$this->backend->method('getCalendarObject')->willReturn(self::object(self::calendarData()));
		$this->backend->expects($this->once())
			->method('updateSchedulingStatus')
			->with(42, 'event.ics', $this->callback(function (string $data): bool {
				$this->assertSame([
					'mailto:a@example.com' => '1.1',
					'mailto:b@example.com' => '5.0',
					'mailto:c@example.com' => '1.1',
					'mailto:d@example.com' => '1.1',
				], self::statuses($data));
				return true;
			}), '"1"')
			->willReturn(true);

		$this->assertSame(1, $this->sender->send($this->data()));
		$this->assertCount(4, $this->sentTo);
	}

	public function testGivesUpAfterTwoConnectionFailuresInARow(): void {
		$this->results = array_fill_keys(['mailto:b@example.com', 'mailto:c@example.com'], '5.1;Not reachable');
		$this->backend->method('getCalendarObject')->willReturn(self::object(self::calendarData()));
		$this->backend->expects($this->once())
			->method('updateSchedulingStatus')
			->with(42, 'event.ics', $this->callback(static fn (string $data): bool
				=> array_values(self::statuses($data)) === ['1.1', '5.1', '5.1', '5.1']))
			->willReturn(true);

		$this->assertSame(3, $this->sender->send($this->data()));
		$this->assertSame(['mailto:a@example.com', 'mailto:b@example.com', 'mailto:c@example.com'], $this->sentTo);
	}

	public function testContinuesWhenConnectionFailuresAreNotConsecutive(): void {
		$this->results = array_fill_keys(['mailto:a@example.com', 'mailto:c@example.com'], '5.1;Not reachable');

		$this->assertSame(2, $this->sender->send($this->data()));
		$this->assertCount(4, $this->sentTo);
	}

	public function testRejectedRecipientsDoNotStopTheOthers(): void {
		$this->results = array_fill_keys(['mailto:a@example.com', 'mailto:b@example.com', 'mailto:c@example.com'], '5.0;Failed');

		$this->assertSame(3, $this->sender->send($this->data()));
		$this->assertCount(4, $this->sentTo);
	}

	public function testRetriesWithTheNewVersionWhenTheEventChanges(): void {
		$this->results = ['mailto:a@example.com' => '5.0;Failed'];
		$this->backend->method('getCalendarObject')->willReturnOnConsecutiveCalls(
			self::object(self::calendarData()),
			self::object(str_replace('UID:uid-1', "UID:uid-1\r\nSUMMARY:New", self::calendarData()), '"2"'),
		);
		$calls = [];
		$this->backend->expects($this->exactly(2))
			->method('updateSchedulingStatus')
			->willReturnCallback(static function (int $calendarId, string $uri, string $data, string $etag) use (&$calls): bool {
				$calls[] = [$etag, str_contains($data, 'SUMMARY:New')];
				return $etag === '"2"';
			});

		$this->sender->send($this->data());

		$this->assertSame([['"1"', false], ['"2"', true]], $calls);
	}

	public static function dataNothingToUpdate(): array {
		return [
			'event deleted' => [null],
			'event in the trash bin' => [self::object(self::calendarData(), '"1"', 1000)],
			'event updated with a new sequence' => [self::object(self::calendarData(2))],
			'attendee removed' => [self::object(self::calendarData(1, ['b']))],
		];
	}

	#[DataProvider('dataNothingToUpdate')]
	public function testLeavesTheEventAlone(?array $object): void {
		$this->results = ['mailto:a@example.com' => '5.0;Failed'];
		$this->backend->method('getCalendarObject')->willReturn($object);
		$this->backend->expects($this->never())->method('updateSchedulingStatus');

		$this->assertSame(1, $this->sender->send($this->data(['a'])));
	}

	public function testDoesNotLookForADeletedEvent(): void {
		$this->results = ['mailto:a@example.com' => '5.0;Failed'];
		$this->backend->expects($this->never())->method('getCalendarObject');

		$this->sender->send($this->data(['a'], ['calendarId' => null, 'objectUri' => null]));
	}

	public function testStoresTheFailureOfAReplyOnTheOrganizer(): void {
		$this->results = ['mailto:alice@example.com' => '5.0;Failed'];
		$this->backend->method('getCalendarObject')->willReturn(self::object(self::calendarData()));
		$this->backend->expects($this->once())
			->method('updateSchedulingStatus')
			->with(42, 'event.ics', $this->callback(static fn (string $data): bool
				=> (string)Reader::read($data)->VEVENT->ORGANIZER['SCHEDULE-STATUS'] === '5.0'))
			->willReturn(true);

		$this->sender->send($this->data(['alice']));
	}
}
