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
 * Creates online meetings that calendar events link to.
 *
 * Registered via {@see \OCP\AppFramework\Bootstrap\IRegistrationContext::registerConferenceProvider}.
 *
 * @experimental 36.0.0
 */
interface IConferenceProvider {
	/**
	 * A stable identifier, stored with the event's conference link.
	 *
	 * @return non-empty-lowercase-string
	 * @experimental 36.0.0
	 */
	public function getId(): string;

	/**
	 * @return non-empty-string
	 * @experimental 36.0.0
	 */
	public function getName(): string;

	/**
	 * Absolute URL of an SVG icon shown next to the name. Monochrome icons should
	 * be dark: they are inverted in dark mode.
	 *
	 * @experimental 36.0.0
	 */
	public function getIconUrl(): string;

	/**
	 * Whether the user can create conferences with this provider now, i.e. it is
	 * configured and enabled. Called on every calendar page load: use local data
	 * only, no remote calls.
	 *
	 * @experimental 36.0.0
	 */
	public function isAvailableForUser(IUser $user): bool;

	/**
	 * @throws ConferenceException
	 * @experimental 36.0.0
	 */
	public function createConference(IUser $organizer, ConferenceDetails $details): Conference;
}
