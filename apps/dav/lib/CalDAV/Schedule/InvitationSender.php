<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Schedule;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\DAV\Sharing\Plugin as SharingPlugin;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ITip\Message;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;

/**
 * Sends invitations and stores failed deliveries in the event
 *
 * @psalm-import-type InvitationMessage from InvitationTaskInput
 * @psalm-import-type InvitationData from InvitationTaskInput
 */
class InvitationSender {
	/** Consecutive connection failures after which the remaining mails are given up */
	private const int MAX_CONNECTION_FAILURES = 2;
	private const int MAX_UPDATE_ATTEMPTS = 3;

	public function __construct(
		private readonly IMipPlugin $imipPlugin,
		private readonly CalDavBackend $calDavBackend,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param InvitationData $data
	 * @return int number of invitations that could not be delivered
	 */
	public function send(array $data): int {
		$failures = [];
		$connectionFailures = 0;

		$this->imipPlugin->setUser($data['userId'] === null ? null : $this->userManager->get($data['userId']));
		$this->imipPlugin->setVCalendar($data['oldObject'] === null ? null : $this->readCalendar($data['oldObject']));
		try {
			foreach ($data['messages'] as $messageData) {
				if ($connectionFailures >= self::MAX_CONNECTION_FAILURES) {
					$status = IMipPlugin::STATUS_CONNECTION_FAILED;
				} else {
					$status = $this->sendMessage($messageData);
					$connectionFailures = $status === IMipPlugin::STATUS_CONNECTION_FAILED ? $connectionFailures + 1 : 0;
				}

				if (str_starts_with($status, '5')) {
					$failures[] = [
						'recipient' => $messageData['recipient'],
						'sequence' => $messageData['sequence'],
						'status' => $status,
					];
				}
			}
		} finally {
			$this->imipPlugin->setUser(null);
			$this->imipPlugin->setVCalendar(null);
		}

		if ($failures !== [] && $data['calendarId'] !== null && $data['objectUri'] !== null) {
			$this->storeFailures($data['calendarId'], $data['objectUri'], $failures);
		}

		return count($failures);
	}

	/**
	 * @param InvitationMessage $messageData
	 * @return string status code
	 */
	private function sendMessage(array $messageData): string {
		try {
			$message = new Message();
			$message->uid = $messageData['uid'];
			$message->component = $messageData['component'];
			$message->method = $messageData['method'];
			$message->sequence = $messageData['sequence'];
			$message->sender = $messageData['sender'];
			$message->senderName = $messageData['senderName'];
			$message->recipient = $messageData['recipient'];
			$message->recipientName = $messageData['recipientName'];
			$message->message = $this->readCalendar($messageData['message']);

			$this->imipPlugin->schedule($message);

			return (string)$message->getScheduleStatus();
		} catch (\Throwable $e) {
			$this->logger->error('Could not send invitation', ['exception' => $e]);
			return IMipPlugin::STATUS_DELIVERY_FAILED;
		}
	}

	/**
	 * @param non-empty-list<array{recipient: string, sequence: int, status: string}> $failures
	 */
	private function storeFailures(int $calendarId, string $objectUri, array $failures): void {
		for ($attempt = 0; $attempt < self::MAX_UPDATE_ATTEMPTS; $attempt++) {
			$object = $this->calDavBackend->getCalendarObject($calendarId, $objectUri);
			if ($object === null || $object['{' . SharingPlugin::NS_NEXTCLOUD . '}deleted-at'] !== null) {
				return;
			}

			$calendar = $this->readCalendar($object['calendardata']);
			if (!$this->applyFailures($calendar, $failures)
				|| $this->calDavBackend->updateSchedulingStatus($calendarId, $objectUri, $calendar->serialize(), $object['etag'])) {
				return;
			}
		}

		$this->logger->warning('Could not store failed invitations in the event because it keeps changing', [
			'calendarId' => $calendarId,
			'objectUri' => $objectUri,
		]);
	}

	/**
	 * @param non-empty-list<array{recipient: string, sequence: int, status: string}> $failures
	 * @return bool whether the calendar was changed
	 */
	private function applyFailures(VCalendar $calendar, array $failures): bool {
		$event = $calendar->VEVENT;
		if ($event === null) {
			return false;
		}

		$changed = false;
		$sequence = isset($event->SEQUENCE) ? (int)$event->SEQUENCE->getValue() : 0;
		foreach ($failures as $failure) {
			if ($failure['sequence'] !== $sequence) {
				// The event was updated since, which sends invitations of its own
				continue;
			}
			/** @var Property\ICalendar\CalAddress $property */
			foreach ([...$event->select('ORGANIZER'), ...$event->select('ATTENDEE')] as $property) {
				if ($property->getNormalizedValue() === $failure['recipient']) {
					$property['SCHEDULE-STATUS'] = $failure['status'];
					$changed = true;
					break;
				}
			}
		}

		return $changed;
	}

	private function readCalendar(string $data): VCalendar {
		/** @var VCalendar $calendar */
		$calendar = Reader::read($data);
		return $calendar;
	}
}
