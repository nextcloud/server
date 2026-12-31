<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Sharing\Event;

use NCU\Sharing\Share;
use OCP\EventDispatcher\Event;

/**
 * Emitted after a share has been deleted and the transaction was committed
 *
 * The share is the one that was deleted, as it was before the deletion.
 *
 * @experimental 36.0.0
 */
final class PostShareDeletedEvent extends Event {
	/**
	 * @experimental 36.0.0
	 */
	public function __construct(
		private readonly Share $share,
	) {
		parent::__construct();
	}

	/**
	 * @experimental 36.0.0
	 */
	public function getShare(): Share {
		return $this->share;
	}
}
