<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Activity\Exceptions;

/**
 * @since 36.0.0
 */
class ActivityResourceTypeNotFoundException extends \InvalidArgumentException {
	/**
	 * @since 36.0.0
	 */
	public function __construct(
		protected string $resourceType,
	) {
		parent::__construct('Activity resource type ' . $resourceType . ' not found');
	}

	/**
	 * @since 36.0.0
	 */
	public function getResourceTypeId(): string {
		return $this->resourceType;
	}
}
