<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Sharing\Event;

use NCU\Sharing\Share;
use NCU\Sharing\ShareUserStatus;
use OCP\EventDispatcher\Event;

/**
 * Emitted after a user has updated their status for a share and the transaction was committed
 *
 * @experimental 36.0.0
 */
final class PostShareUserStatusUpdatedEvent extends Event {
	/**
	 * @experimental 36.0.0
	 */
	public function __construct(
		private readonly Share $share,
		private readonly string $userId,
		private readonly ShareUserStatus $userStatus,
	) {
		parent::__construct();
	}

	/**
	 * @experimental 36.0.0
	 */
	public function getShare(): Share {
		return $this->share;
	}

	/**
	 * @experimental 36.0.0
	 */
	public function getUserId(): string {
		return $this->userId;
	}

	/**
	 * @experimental 36.0.0
	 */
	public function getUserStatus(): ShareUserStatus {
		return $this->userStatus;
	}
}
