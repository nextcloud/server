<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Calendar\Room;

/**
 * @since 14.0.0
 */
interface IManager {
	/**
	 * Update all rooms from all backends right now.
	 *
	 * @since 30.0.0
	 */
	public function update(): void;

	/**
	 * @return IBackend[]
	 * @since 14.0.0
	 * @deprecated 24.0.0 Use {@see \OCP\Calendar\Room\IManager::isEnabled()} instead
	 */
	public function getBackends():array;

	/**
	 * @since 35.0.0
	 */
	public function isEnabled(): bool;
}
