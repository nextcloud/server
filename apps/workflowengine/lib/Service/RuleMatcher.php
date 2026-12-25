<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\WorkflowEngine\Service;

use NCU\WorkflowEngine\RuntimeOperation;
use OCA\WorkflowEngine\Check\FileSize;
use OCA\WorkflowEngine\Check\RequestTime;
use OCA\WorkflowEngine\Helper\LogContext;
use OCA\WorkflowEngine\Helper\ScopeContext;
use OCA\WorkflowEngine\Manager;
use OCA\WorkflowEngine\ResponseDefinitions;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\WorkflowEngine\ICheck;
use OCP\WorkflowEngine\IEntity;
use OCP\WorkflowEngine\IEntityCheck;
use OCP\WorkflowEngine\IFileCheck;
use OCP\WorkflowEngine\IManager;
use OCP\WorkflowEngine\IOperation;
use OCP\WorkflowEngine\IRuleMatcher;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * @psalm-import-type WorkflowEngineCheck from ResponseDefinitions
 */
class RuleMatcher implements IRuleMatcher {

	protected array $contexts;
	protected array $fileInfo = [];
	protected ?IOperation $operation = null;
	protected ?IEntity $entity = null;
	protected ?string $eventName = null;

	public function __construct(
		protected readonly IUserSession $session,
		protected readonly ContainerInterface $container,
		protected readonly IL10N $l,
		protected readonly Manager $manager,
		protected readonly Logger $logger,
	) {
	}

	#[\Override]
	public function setFileInfo(IStorage $storage, string $path, bool $isDir = false): void {
		$this->fileInfo['storage'] = $storage;
		$this->fileInfo['path'] = $path;
		$this->fileInfo['isDir'] = $isDir;
	}

	#[\Override]
	public function setEntitySubject(IEntity $entity, $subject): void {
		$this->contexts[get_class($entity)] = [$entity, $subject];
	}

	#[\Override]
	public function setOperation(IOperation $operation): void {
		if ($this->operation !== null) {
			throw new RuntimeException('This method must not be called more than once');
		}
		$this->operation = $operation;
	}

	#[\Override]
	public function setEntity(IEntity $entity): void {
		if ($this->entity !== null) {
			throw new RuntimeException('This method must not be called more than once');
		}
		$this->entity = $entity;
	}

	#[\Override]
	public function setEventName(string $eventName): void {
		if ($this->eventName !== null) {
			throw new RuntimeException('This method must not be called more than once');
		}
		$this->eventName = $eventName;
	}

	#[\Override]
	public function getEntity(): IEntity {
		if ($this->entity === null) {
			throw new \LogicException('Entity was not set yet');
		}
		return $this->entity;
	}

	#[\Override]
	public function getFlows(bool $returnFirstMatchingOperationOnly = true): array {
		if (!$this->operation) {
			throw new RuntimeException('Operation is not set');
		}
		$class = get_class($this->operation);
		$scopes = [new ScopeContext(IManager::SCOPE_ADMIN)];
		$user = $this->session->getUser();
		if ($user !== null && $this->manager->isUserScopeEnabled()) {
			$scopes[] = new ScopeContext(IManager::SCOPE_USER, $user->getUID());
		}

		$ctx = new LogContext();
		$ctx
			->setScopes($scopes)
			->setEntity($this->entity)
			->setOperation($this->operation);
		$this->logger->logFlowRequests($ctx);

		$operations = [];
		foreach ($scopes as $scope) {
			$operations = array_merge($operations, $this->manager->getOperations($class, $scope));
			$operations = array_merge($operations, $this->manager->getRuntimeOperations($class, $scope));
		}

		// Operations added below belong to users other than the acting one
		$otherUsersOffset = count($operations);
		if ($this->entity instanceof IEntity && $this->manager->isUserScopeEnabled()) {
			$additionalScopes = $this->manager->getAllConfiguredScopesForOperation($class)
				+ $this->manager->getAllConfiguredScopesForRuntimeOperation($class);
			foreach ($additionalScopes as $hash => $scopeCandidate) {
				// $scopes and $scopeCandidate are freshly built ScopeContext instances, strict comparison would compare identity instead of value
				/** @psalm-suppress UnrecognizedExpression */
				if ($scopeCandidate->getScope() !== IManager::SCOPE_USER || in_array($scopeCandidate, $scopes)) {
					continue;
				}
				if ($this->entity->isLegitimatedForUserId($scopeCandidate->getScopeId())) {
					$ctx = new LogContext();
					$ctx
						->setScopes([$scopeCandidate])
						->setEntity($this->entity)
						->setOperation($this->operation);
					$this->logger->logScopeExpansion($ctx);
					$operations = array_merge($operations, $this->manager->getOperations($class, $scopeCandidate));
					$operations = array_merge($operations, $this->manager->getRuntimeOperations($class, $scopeCandidate));
				}
			}
		}

		$matches = [];
		foreach ($operations as $index => $operation) {
			if ($operation instanceof RuntimeOperation) {
				$configuredEvents = $operation->events;
				$checkIds = $operation->checks;
				$checks = $this->manager->getRuntimeChecks($checkIds, $operation->appId);
				// from now on, backwards compatibility is required
				$operation = $operation->toArray();
			} else {
				$configuredEvents = json_decode($operation['events'], true);
				$checkIds = json_decode($operation['checks'], true);
				$checks = $this->manager->getChecks($checkIds);
			}

			// $configuredEvents may come from json_decode() of stored data with unverified element types
			/** @psalm-suppress UnrecognizedExpression */
			if ($this->eventName !== null && !in_array($this->eventName, $configuredEvents)) {
				continue;
			}

			foreach ($checks as $check) {
				if ($index >= $otherUsersOffset && !$this->isAvailableForOtherUsersFlow($check['class'])) {
					continue 2;
				}
				if (!$this->check($check)) {
					// Check did not match, continue with the next operation
					continue 2;
				}
			}

			$ctx = new LogContext();
			$ctx
				->setEntity($this->entity)
				->setOperation($this->operation)
				->setConfiguration($operation);
			$this->logger->logPassedCheck($ctx);

			if ($returnFirstMatchingOperationOnly) {
				$ctx = new LogContext();
				$ctx
					->setEntity($this->entity)
					->setOperation($this->operation)
					->setConfiguration($operation);
				$this->logger->logRunSingle($ctx);
				return $operation;
			}
			$matches[] = $operation;
		}

		$ctx = new LogContext();
		$ctx
			->setEntity($this->entity)
			->setOperation($this->operation);
		if (!empty($matches)) {
			$ctx->setConfiguration($matches);
			$this->logger->logRunAll($ctx);
		} else {
			$this->logger->logRunNone($ctx);
		}

		return $matches;
	}

	/**
	 * Flows of other users run within the request of the acting user, so they
	 * may test the entity, but not who acts on it or from where.
	 */
	private function isAvailableForOtherUsersFlow(string $checkClass): bool {
		try {
			$checkInstance = $this->container->get($checkClass);
		} catch (ContainerExceptionInterface $e) {
			return false;
		}

		return $checkInstance instanceof ICheck
			&& $checkInstance->isAvailableForScope(IManager::SCOPE_USER)
			&& ($checkInstance instanceof IEntityCheck || $checkInstance instanceof FileSize || $checkInstance instanceof RequestTime);
	}

	/**
	 * @param WorkflowEngineCheck $check
	 * @return bool
	 */
	public function check(array $check): bool {
		try {
			$checkInstance = $this->container->get($check['class']);
		} catch (ContainerExceptionInterface $e) {
			// Check does not exist, assume it matches.
			return true;
		}

		if ($checkInstance instanceof IFileCheck) {
			if (empty($this->fileInfo)) {
				throw new RuntimeException('Must set file info before running the check');
			}
			$checkInstance->setFileInfo($this->fileInfo['storage'], $this->fileInfo['path'], $this->fileInfo['isDir']);
		} elseif ($checkInstance instanceof IEntityCheck) {
			foreach ($this->contexts as $entityInfo) {
				[$entity, $subject] = $entityInfo;
				$checkInstance->setEntitySubject($entity, $subject);
			}
		} elseif (!$checkInstance instanceof ICheck) {
			// Check is invalid
			throw new \UnexpectedValueException($this->l->t('Check %s is invalid or does not exist', $check['class']));
		}
		return $checkInstance->executeCheck($check['operator'], $check['value']);
	}
}
