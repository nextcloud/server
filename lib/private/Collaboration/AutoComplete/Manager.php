<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Collaboration\AutoComplete;

use OCP\Collaboration\AutoComplete\IManager;
use OCP\Collaboration\AutoComplete\ISorter;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class Manager implements IManager {
	/** @var string[] */
	protected array $sorters = [];

	/** @var ISorter[] */
	protected array $sorterInstances = [];

	public function __construct(
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function runSorters(array $sorters, array &$sortArray, array $context): void {
		$sorterInstances = $this->getSorters();
		// The IDs usually come straight from the request: run each sorter only once
		// (its last run decides the order) and log the unknown ones in a single entry
		$sorters = array_reverse(array_unique(array_reverse($sorters)));
		$unknownSorters = [];
		foreach ($sorters as $sorter) {
			if ($sorter === '') {
				continue;
			}
			if (isset($sorterInstances[$sorter])) {
				$sorterInstances[$sorter]->sort($sortArray, $context);
			} else {
				$unknownSorters[] = $sorter;
			}
		}
		if ($unknownSorters !== []) {
			$this->logger->warning('No sorter for IDs "{ids}", skipping', [
				'app' => 'core', 'ids' => implode('", "', $unknownSorters)
			]);
		}
	}

	#[\Override]
	public function registerSorter($className): void {
		$this->sorters[] = $className;
	}

	protected function getSorters(): array {
		if (count($this->sorterInstances) === 0) {
			foreach ($this->sorters as $sorter) {
				try {
					$instance = $this->container->get($sorter);
				} catch (ContainerExceptionInterface) {
					$this->logger->notice(
						'Skipping not registered sorter. Class name: {class}',
						['app' => 'core', 'class' => $sorter],
					);
					continue;
				}
				if (!$instance instanceof ISorter) {
					$this->logger->notice('Skipping sorter which is not an instance of ISorter. Class name: {class}',
						['app' => 'core', 'class' => $sorter]);
					continue;
				}
				$sorterId = trim($instance->getId());
				if (trim($sorterId) === '') {
					$this->logger->notice('Skipping sorter with empty ID. Class name: {class}',
						['app' => 'core', 'class' => $sorter]);
					continue;
				}
				$this->sorterInstances[$sorterId] = $instance;
			}
		}
		return $this->sorterInstances;
	}
}
