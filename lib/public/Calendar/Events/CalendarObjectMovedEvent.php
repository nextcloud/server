<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Calendar\Events;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IWebhookCompatibleEvent;

/**
 * @since 32.0.0
 */
class CalendarObjectMovedEvent extends Event implements IWebhookCompatibleEvent {
	/**
	 * @since 32.0.0
	 */
	public function __construct(
		private int $sourceCalendarId,
		private array $sourceCalendarData,
		private int $targetCalendarId,
		private array $targetCalendarData,
		private array $sourceShares,
		private array $targetShares,
		private array $objectData,
	) {
		parent::__construct();
	}

	/**
	 * @since 32.0.0
	 */
	public function getSourceCalendarId(): int {
		return $this->sourceCalendarId;
	}

	/**
	 * @since 32.0.0
	 */
	public function getSourceCalendarData(): array {
		return $this->sourceCalendarData;
	}

	/**
	 * @since 32.0.0
	 */
	public function getTargetCalendarId(): int {
		return $this->targetCalendarId;
	}

	/**
	 * @since 32.0.0
	 */
	public function getTargetCalendarData(): array {
		return $this->targetCalendarData;
	}

	/**
	 * @since 32.0.0
	 */
	public function getSourceShares(): array {
		return $this->sourceShares;
	}

	/**
	 * @since 32.0.0
	 */
	public function getTargetShares(): array {
		return $this->targetShares;
	}

	/**
	 * @since 32.0.0
	 */
	public function getObjectData(): array {
		return $this->objectData;
	}

	/**
	 * @since 32.0.0
	 */
	#[\Override]
	public function getWebhookSerializable(): array {
		return [
			'sourceCalendarId' => $this->getSourceCalendarId(),
			'sourceCalendarData' => $this->getSourceCalendarData(),
			'targetCalendarId' => $this->getTargetCalendarId(),
			'targetCalendarData' => $this->getTargetCalendarData(),
			'sourceShares' => $this->getSourceShares(),
			'targetShares' => $this->getTargetShares(),
			'objectData' => $this->getObjectData(),
		];
	}
}
