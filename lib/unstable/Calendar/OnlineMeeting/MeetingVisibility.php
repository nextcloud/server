<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\OnlineMeeting;

/**
 * @experimental 36.0.0
 */
enum MeetingVisibility: string {
	/**
	 * Anyone with the link can join
	 *
	 * @experimental 36.0.0
	 */
	case PUBLIC = 'public';
	/**
	 * Only invited people, or people a host admits, can join
	 *
	 * @experimental 36.0.0
	 */
	case PRIVATE = 'private';
}
