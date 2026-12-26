<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\Conference;

use NCU\Calendar\Conference\Exceptions\ConferenceException;
use OCP\IUser;

/**
 * A conference provider that lets users link existing meetings to an event
 *
 * @experimental 36.0.0
 */
interface IConferenceRoomProvider extends IConferenceProvider {
	/**
	 * Meetings the user may link to an event, most recently used first
	 *
	 * @return list<ConferenceRoom>
	 * @throws ConferenceException
	 * @experimental 36.0.0
	 */
	public function getRooms(IUser $user): array;

	/**
	 * Links of one of the user's meetings, from {@see getRooms}
	 *
	 * @throws ConferenceException if the meeting does not exist (anymore) or the user may not use it
	 * @experimental 36.0.0
	 */
	public function getConference(IUser $user, string $roomId): Conference;
}
