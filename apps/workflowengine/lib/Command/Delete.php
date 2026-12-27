<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\WorkflowEngine\Command;

use OCA\WorkflowEngine\Helper\ScopeContext;
use OCA\WorkflowEngine\Manager;
use OCP\WorkflowEngine\IManager;
use Override;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Delete extends Command {

	public function __construct(
		private Manager $manager,
	) {
		parent::__construct();
	}

	#[Override]
	protected function configure(): void {
		$this
			->setName('workflows:delete')
			->setDescription('Deletes a workflow')
			->addArgument(
				'id',
				InputArgument::REQUIRED,
				'ID of the workflow, as listed by workflows:list',
			)
			->addArgument(
				'scope',
				InputArgument::REQUIRED,
				'Scope of the workflow, "admin" or "user"',
			)
			->addArgument(
				'scopeId',
				InputArgument::OPTIONAL,
				'User ID when the scope is "user"',
			);
	}

	protected function mappedScope(string $scope): int {
		return match($scope) {
			'admin' => IManager::SCOPE_ADMIN,
			'user' => IManager::SCOPE_USER,
			default => -1,
		};
	}

	#[Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = (int)$input->getArgument('id');

		try {
			$scopeContext = new ScopeContext(
				$this->mappedScope($input->getArgument('scope')),
				$input->getArgument('scopeId'),
			);
			$this->manager->deleteOperation($id, $scopeContext);
		} catch (\InvalidArgumentException|\DomainException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}

		$output->writeln('Workflow #' . $id . ' deleted');
		return 0;
	}
}
