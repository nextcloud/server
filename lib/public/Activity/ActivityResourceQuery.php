<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Activity;

use OCP\AppFramework\Attribute\Consumable;

/**
 * Selects the activities related to resources of an {@see IActivityResourceType}.
 *
 * The creator is responsible for only passing resources the user may access.
 *
 * @psalm-immutable
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
final readonly class ActivityResourceQuery {
	/** @var list<int|non-empty-string> */
	private array $resourceIds;

	/**
	 * @param non-empty-string $resourceTypeId ID of the resource type, see {@see IActivityResourceType::getId}
	 * @param list<int|non-empty-string> $resourceIds Values of the filter column, e.g. storage IDs or user IDs
	 * @since 36.0.0
	 */
	public function __construct(
		private string $resourceTypeId,
		array $resourceIds,
	) {
		$this->resourceIds = array_values(array_unique($resourceIds));
	}

	/**
	 * @return non-empty-string
	 * @since 36.0.0
	 */
	public function getResourceTypeId(): string {
		return $this->resourceTypeId;
	}

	/**
	 * @return list<int|non-empty-string>
	 * @since 36.0.0
	 */
	public function getResourceIds(): array {
		return $this->resourceIds;
	}
}
