<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace NCU\Governance;

use NCU\Governance\Exception\GovernanceUnavailableException;
use NCU\Governance\Exception\LabelNotFoundException;
use NCU\Governance\Exception\LabelPermissionException;
use NCU\Governance\Exception\ResourceNotFoundException;
use NCU\Resource\ResourceReference;
use OCP\Actor\Actor;
use OCP\AppFramework\Attribute\Consumable;
use OCP\AppFramework\Attribute\ExceptionalImplementable;

/**
 * Reads and changes the labels assigned to resources.
 *
 * The labels are managed by the governance app. Without it labels can neither be read nor changed, see {@see self::isAvailable}.
 * This is not an extension point, only the governance app implements it.
 *
 * The governance app decides which labels an actor sees and may change. This usually requires access
 * to the resource, but not always, e.g. a legal hold is placed by someone the resource is not shared with.
 *
 * Only labels assigned to the resource itself are returned,
 * e.g. not the ones a file inherits from its parent folders.
 *
 * @experimental 36.0.0
 */
#[Consumable(since: '36.0.0')]
#[ExceptionalImplementable(app: 'governance')]
interface ILabelManager {
	/**
	 * Whether labels can be read and changed.
	 *
	 * @experimental 36.0.0
	 */
	public function isAvailable(): bool;

	/**
	 * Get the labels assigned to the resources, the resources can be of different types.
	 *
	 * The labels can be of any type. A resource has no labels if the actor may not see any of them.
	 *
	 * @param list<ResourceReference> $resources
	 * @return array<non-empty-string, list<ResourceLabel>> keyed by {@see ResourceReference::key}, with an entry for every resource
	 * @throws \InvalidArgumentException if a resource type is not registered
	 * @throws GovernanceUnavailableException if the governance is not available on this instance
	 * @experimental 36.0.0
	 */
	public function getAssignedLabelsForResources(Actor $actor, array $resources): array;

	/**
	 * Same as {@see self::getAssignedLabelsForResources} for a single resource.
	 *
	 * @return list<ResourceLabel>
	 * @throws \InvalidArgumentException if the resource type is not registered
	 * @throws GovernanceUnavailableException if the governance is not available on this instance
	 * @experimental 36.0.0
	 */
	public function getAssignedLabels(Actor $actor, ResourceReference $resource): array;

	/**
	 * Get the labels that apply to the resource, including the ones already assigned.
	 *
	 * Whether the actor may assign or remove a label is part of the label.
	 * No labels are returned if the actor may not label the resource.
	 *
	 * @param ?LabelType $type Only return labels of this type
	 * @return list<ResourceLabel>
	 * @throws \InvalidArgumentException if the resource type is not registered
	 * @throws GovernanceUnavailableException if the governance is not available on this instance
	 * @experimental 36.0.0
	 */
	public function getAssignableLabels(Actor $actor, ResourceReference $resource, ?LabelType $type = null): array;

	/**
	 * Get the labels the actor may assign to a new resource of the type, e.g. to offer them before creating it.
	 *
	 * The labels are those of {@see self::getAssignableLabels} for a resource the actor may read and change,
	 * none of them is assigned. Whether a label can be assigned to the created resource is decided by
	 * {@see self::assignLabel}, e.g. a folder does not accept the sensitivity labels offered for `files:node`.
	 *
	 * @param non-empty-string $resourceType ID of the resource type, see {@see \NCU\Resource\IResourceType::getId}
	 * @param ?non-empty-string $resourceKind Only return labels for this sub-kind of the resource type, or null for the resource type itself (see {@see \NCU\Governance\IGovernanceResourceType::getResourceKinds})
	 * @param ?LabelType $type Only return labels of this type
	 * @return list<ResourceLabel>
	 * @throws \InvalidArgumentException if the resource type is not registered or does not have the kind
	 * @throws GovernanceUnavailableException if the governance is not available on this instance
	 * @experimental 36.0.0
	 */
	public function getAssignableLabelsForResourceType(Actor $actor, string $resourceType, ?string $resourceKind = null, ?LabelType $type = null): array;

	/**
	 * Assign the label to the resource.
	 *
	 * A sensitivity label replaces the one currently assigned.
	 *
	 * @param non-empty-string $labelId
	 * @param ?string $reason Required if the label can only be assigned with a reason, see {@see ResourceLabel::$canAssign}
	 * @throws \InvalidArgumentException if the resource type is not registered
	 * @throws GovernanceUnavailableException if the governance is not available on this instance
	 * @throws ResourceNotFoundException
	 * @throws LabelNotFoundException
	 * @throws LabelPermissionException
	 * @experimental 36.0.0
	 */
	public function assignLabel(Actor $actor, ResourceReference $resource, string $labelId, ?string $reason = null): void;

	/**
	 * Remove the label from the resource.
	 *
	 * @param non-empty-string $labelId
	 * @param ?string $reason Required if the label can only be removed with a reason, see {@see ResourceLabel::$canRemove}
	 * @throws \InvalidArgumentException if the resource type is not registered
	 * @throws GovernanceUnavailableException if the governance is not available on this instance
	 * @throws ResourceNotFoundException
	 * @throws LabelNotFoundException
	 * @throws LabelPermissionException
	 * @experimental 36.0.0
	 */
	public function removeLabel(Actor $actor, ResourceReference $resource, string $labelId, ?string $reason = null): void;
}
