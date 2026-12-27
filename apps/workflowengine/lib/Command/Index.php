<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\WorkflowEngine\Command;

use OC\Core\Command\Base;
use OCA\WorkflowEngine\Helper\ScopeContext;
use OCA\WorkflowEngine\Manager;
use OCP\WorkflowEngine\IManager;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Index extends Base {

	public function __construct(
		private Manager $manager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this
			->setName('workflows:list')
			->setDescription('Lists configured workflows')
			->addArgument(
				'scope',
				InputArgument::OPTIONAL,
				'Lists workflows for "admin", "user"',
				'admin'
			)
			->addArgument(
				'scopeId',
				InputArgument::OPTIONAL,
				'User ID when the scope is "user", lists workflows of all users when omitted',
				null
			);
	}

	protected function mappedScope(string $scope): int {
		return match($scope) {
			'admin' => IManager::SCOPE_ADMIN,
			'user' => IManager::SCOPE_USER,
			default => -1,
		};
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getArgument('scope') === 'user' && $input->getArgument('scopeId') === null) {
			$ops = $this->manager->getAllUserOperations();
		} else {
			$ops = $this->manager->getAllOperations(
				new ScopeContext(
					$this->mappedScope($input->getArgument('scope')),
					$input->getArgument('scopeId')
				)
			);
		}
		$this->writeArrayInOutputFormat($input, $output, $ops);
		return 0;
	}
}
