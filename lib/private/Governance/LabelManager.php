<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OC\Governance;

use InvalidArgumentException;
use NCU\Governance\Exception\GovernanceUnavailableException;
use NCU\Governance\IGovernanceResourceType;
use NCU\Governance\ILabelManager;
use NCU\Governance\LabelType;
use NCU\Resource\Permission\IPermissionManager;
use NCU\Resource\ResourceReference;
use OCP\Actor\Actor;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Passes everything on to the governance app, which decides who may see and change a label.
 */
final class LabelManager implements ILabelManager {
	public const string APP_ID = 'governance';
	public const string BACKEND = 'OCA\\Governance\\Service\\LabelManager';

	private ?ILabelManager $backend = null;
	private bool $backendChecked = false;

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly IPermissionManager $permissionManager,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function isAvailable(): bool {
		return $this->getBackend()?->isAvailable() ?? false;
	}

	#[\Override]
	public function getAssignedLabelsForResources(Actor $actor, array $resources): array {
		$this->assertRegistered(array_map(static fn (ResourceReference $resource): string => $resource->type, $resources));
		$backend = $this->getBackendOrThrow();

		$labels = [];
		foreach ($resources as $resource) {
			$labels[$resource->key()] = [];
		}

		if ($resources === []) {
			return $labels;
		}

		foreach ($backend->getAssignedLabelsForResources($actor, $resources) as $resourceKey => $resourceLabels) {
			if (isset($labels[$resourceKey])) {
				$labels[$resourceKey] = array_values($resourceLabels);
			}
		}

		return $labels;
	}

	#[\Override]
	public function getAssignedLabels(Actor $actor, ResourceReference $resource): array {
		return $this->getAssignedLabelsForResources($actor, [$resource])[$resource->key()];
	}

	#[\Override]
	public function getAssignableLabels(Actor $actor, ResourceReference $resource, ?LabelType $type = null): array {
		$this->assertRegistered([$resource->type]);

		return $this->getBackendOrThrow()->getAssignableLabels($actor, $resource, $type);
	}

	#[\Override]
	public function getAssignableLabelsForResourceType(Actor $actor, string $resourceType, ?string $resourceKind = null, ?LabelType $type = null): array {
		$this->assertRegistered([$resourceType]);
		if ($resourceKind !== null) {
			$this->assertResourceKind($resourceType, $resourceKind);
		}

		return $this->getBackendOrThrow()->getAssignableLabelsForResourceType($actor, $resourceType, $resourceKind, $type);
	}

	#[\Override]
	public function assignLabel(Actor $actor, ResourceReference $resource, string $labelId, ?string $reason = null): void {
		$this->assertRegistered([$resource->type]);
		$this->getBackendOrThrow()->assignLabel($actor, $resource, $labelId, $reason);
	}

	#[\Override]
	public function removeLabel(Actor $actor, ResourceReference $resource, string $labelId, ?string $reason = null): void {
		$this->assertRegistered([$resource->type]);
		$this->getBackendOrThrow()->removeLabel($actor, $resource, $labelId, $reason);
	}

	/**
	 * @param list<string> $resourceTypes IDs of the resource types
	 * @throws InvalidArgumentException if a resource type is not registered
	 */
	private function assertRegistered(array $resourceTypes): void {
		foreach ($resourceTypes as $resourceType) {
			if ($this->permissionManager->getResourceType($resourceType) === null) {
				throw new InvalidArgumentException('The resource type ' . $resourceType . ' is not registered');
			}
		}
	}

	/**
	 * @throws InvalidArgumentException if the resource type does not have the kind
	 */
	private function assertResourceKind(string $resourceType, string $resourceKind): void {
		$type = $this->permissionManager->getResourceType($resourceType);
		if (!$type instanceof IGovernanceResourceType || !in_array($resourceKind, $type->getResourceKinds(), true)) {
			throw new InvalidArgumentException('The resource type ' . $resourceType . ' does not have the kind ' . $resourceKind);
		}
	}

	/**
	 * @throws GovernanceUnavailableException
	 */
	private function getBackendOrThrow(): ILabelManager {
		$backend = $this->getBackend();
		if ($backend === null || !$backend->isAvailable()) {
			throw new GovernanceUnavailableException('The governance app is not available');
		}

		return $backend;
	}

	private function getBackend(): ?ILabelManager {
		if ($this->backendChecked) {
			return $this->backend;
		}

		$this->backendChecked = true; // do not check again to prevent logging the error multiple times if the governance app is not enabled
		if (!$this->appManager->isEnabledForAnyone(self::APP_ID)) {
			return null;
		}

		try {
			$backend = $this->container->get(self::BACKEND);
		} catch (Throwable $e) {
			$this->logger->error('Could not load the label manager of the governance app', ['exception' => $e]);
			return null;
		}
		if (!$backend instanceof ILabelManager) {
			$this->logger->error('{class} does not implement {interface}', ['class' => self::BACKEND, 'interface' => ILabelManager::class]);
			return null;
		}

		$this->backend = $backend;
		return $backend;
	}
}
