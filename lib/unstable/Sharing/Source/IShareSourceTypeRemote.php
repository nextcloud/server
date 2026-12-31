<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace NCU\Sharing\Source;

use NCU\Sharing\Permission\ISharePermissionType;
use OCP\AppFramework\Attribute\Implementable;

/**
 * Remote counterpart of a local source type, for sharing via OCM:
 * - on the recipient's instance, received sources are stored as sources of this type
 * - on the owner's instance, it is found by its local source type and provides the data required by OCM
 *
 * @experimental 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface IShareSourceTypeRemote extends IShareSourceType {
	/**
	 * The local source type that corresponds to this remote source type.
	 * Must be unique among all remote source types.
	 *
	 * @return class-string<IShareSourceType>
	 * @experimental 36.0.0
	 */
	public function getLocalSourceTypeClass(): string;

	/**
	 * The OCM resource type that corresponds to this remote source type, e.g. 'file'.
	 * Must be unique among all remote source types.
	 *
	 * @return non-empty-string
	 * @experimental 36.0.0
	 */
	public function getResourceType(): string;

	/**
	 * The OCM permissions that the permission types applicable to the local source type are sent as.
	 * Permission types that are not mapped are not sent.
	 *
	 * @return array<class-string<ISharePermissionType>, int>
	 * @experimental 36.0.0
	 */
	public function getPermissions(): array;

	/**
	 * Validate the name of a resource received from a remote instance.
	 *
	 * @experimental 36.0.0
	 */
	public function isResourceNameValid(string $name): bool;
}
