<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Teams\Events;

use OCP\AppFramework\Attribute\Dispatchable;
use OCP\AppFramework\Attribute\Listenable;
use OCP\EventDispatcher\Event;

/**
 * Dispatched after a team has been deleted, so apps can remove resources owned by it.
 *
 * @since 36.0.0
 */
#[Listenable(since: '36.0.0')]
#[Dispatchable(since: '36.0.0')]
class TeamDeletedEvent extends Event {
	/**
	 * @since 36.0.0
	 */
	public function __construct(
		private readonly string $teamId,
	) {
		parent::__construct();
	}

	/**
	 * Unique identifier of the deleted team (singleId of the circle)
	 *
	 * @since 36.0.0
	 */
	public function getTeamId(): string {
		return $this->teamId;
	}
}
