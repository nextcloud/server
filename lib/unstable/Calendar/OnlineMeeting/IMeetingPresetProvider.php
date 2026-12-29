<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\OnlineMeeting;

use OCP\IUser;

/**
 * An online meeting provider that offers several kinds of meetings
 *
 * @experimental 36.0.0
 */
interface IMeetingPresetProvider extends IOnlineMeetingProvider {
	/**
	 * Presets the user can pick from when creating a meeting, the default first.
	 * Called on every calendar page load: use local data only, no remote calls.
	 *
	 * @return list<MeetingPreset>
	 * @experimental 36.0.0
	 */
	public function getPresets(IUser $user): array;
}
