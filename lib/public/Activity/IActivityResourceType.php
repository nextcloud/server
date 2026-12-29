<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Activity;

use OCP\AppFramework\Attribute\Implementable;

/**
 * Describes how activities can be filtered by a kind of resource, e.g. all file
 * activities on a storage.
 *
 * Activities of {@see self::getObjectType()} match a resource when
 * `<join table>.<filter column>` equals the resource ID, with the join table joined
 * on `<join table>.<join column> = activity.object_id`. Without a join table, the
 * filter column of the activity table itself is compared to the resource ID.
 *
 * Table and column names may only contain lowercase letters, digits and underscores.
 *
 * Register implementations with {@see \OCP\AppFramework\Bootstrap\IRegistrationContext::registerActivityResourceType}.
 *
 * @since 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface IActivityResourceType {
	/**
	 * Unique ID of the resource type, e.g. `files_storage`
	 *
	 * @return non-empty-string
	 * @since 36.0.0
	 */
	public function getId(): string;

	/**
	 * Object type of the activities this resource type filters, e.g. `files`
	 *
	 * @return non-empty-string
	 * @since 36.0.0
	 */
	public function getObjectType(): string;

	/**
	 * Table without prefix to join on the activity object ID, e.g. `filecache`,
	 * or null to filter on a column of the activity table
	 *
	 * @return ?non-empty-string
	 * @since 36.0.0
	 */
	public function getJoinTable(): ?string;

	/**
	 * Column of the join table holding the activity object ID, e.g. `fileid`,
	 * null when there is no join table
	 *
	 * @return ?non-empty-string
	 * @since 36.0.0
	 */
	public function getJoinColumn(): ?string;

	/**
	 * Column compared to the resource IDs, e.g. `storage`
	 *
	 * @return non-empty-string
	 * @since 36.0.0
	 */
	public function getFilterColumn(): string;
}
