<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\OnlineMeeting;

use NCU\Calendar\OnlineMeeting\Exceptions\OnlineMeetingException;
use OCP\IUser;

/**
 * An online meeting provider that lets users link existing meetings to an event
 *
 * @experimental 36.0.0
 */
interface IExistingMeetingProvider extends IOnlineMeetingProvider {
	/**
	 * Meetings the user may link to an event, most recently used first
	 *
	 * @return list<ExistingMeeting>
	 * @throws OnlineMeetingException
	 * @experimental 36.0.0
	 */
	public function getMeetings(IUser $user): array;

	/**
	 * Links of one of the user's meetings, from {@see getMeetings}
	 *
	 * @return ?OnlineMeeting null if the meeting does not exist (anymore) or the user may not use it
	 * @throws OnlineMeetingException
	 * @experimental 36.0.0
	 */
	public function getMeeting(IUser $user, string $meetingId): ?OnlineMeeting;
}
