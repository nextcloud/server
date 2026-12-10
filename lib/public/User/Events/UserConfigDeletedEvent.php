<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\User\Events;

use OCP\AppFramework\Attribute\Listenable;
use OCP\EventDispatcher\Event;

/**
 * Emitted after user config values were deleted.
 *
 * A null user, app or key means the deletion was not limited to one: e.g. a null
 * user with an app and a key means that key was deleted for all users.
 *
 * @since 36.0.0
 */
#[Listenable(since: '36.0.0')]
class UserConfigDeletedEvent extends Event {
	/**
	 * @since 36.0.0
	 */
	public function __construct(
		private readonly ?string $userId,
		private readonly ?string $appId,
		private readonly ?string $key,
	) {
		parent::__construct();
	}

	/**
	 * @since 36.0.0
	 */
	public function getUserId(): ?string {
		return $this->userId;
	}

	/**
	 * @since 36.0.0
	 */
	public function getAppId(): ?string {
		return $this->appId;
	}

	/**
	 * @since 36.0.0
	 */
	public function getKey(): ?string {
		return $this->key;
	}

}
