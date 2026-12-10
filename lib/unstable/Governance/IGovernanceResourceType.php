<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace NCU\Governance;

use NCU\Resource\IResourceType;
use OCP\AppFramework\Attribute\Implementable;

/**
 * This interface allows to extend the generic IResourceType with governance-specific functionality.
 * It allows overriding the default behavior of the governance app for a specific resource type.
 *
 * For example, the governance app may not allow assigning sensitivity labels to a specific resource type,
 * or there might be some resource-implementation-specific logic within the resource type itself.
 * As an example the `files` app implements this interface to provide the sub-kinds `folder` and `file`, which have different supported label types as folders do not support sensitivity labels, while files do.
 *
 * @experimental 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface IGovernanceResourceType extends IResourceType {
	/**
	 * Get sub-kinds of the resource type specific for governance logic.
	 * For example, `files:node` has the sub-kinds `folder` and `file`.
	 *
	 * @return list<string>
	 * @experimental 36.0.0
	 */
	public function getResourceKinds(): array;

	/**
	 * Get the label types supported by this resource type, e.g. `sensitivity` and `retention`.
	 * If a sub-kind is specified, only the label types supported by that sub-kind are returned.
	 *
	 * For example, `file` supports `sensitivity` and `retention`, but `folder` only supports `retention`.
	 *
	 * @param non-empty-string|null $kind The sub-kind of the resource type, or null for the resource type itself
	 * @return list<LabelType>
	 * @experimental 36.0.0
	 */
	public function getSupportedLabelTypes(?string $kind): array;
}
