<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Command\TaskProcessing;

use OC\Core\Command\Base;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ListCommand extends Base {
	public function __construct(
		protected IManager $taskProcessingManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		$this
			->setName('taskprocessing:task:list')
			->setDescription('list tasks')
			->addOption(
				'userIdFilter',
				'u',
				InputOption::VALUE_OPTIONAL,
				'only get the tasks for one user ID'
			)
			->addOption(
				'type',
				't',
				InputOption::VALUE_OPTIONAL,
				'only get the tasks for one task type'
			)
			->addOption(
				'appId',
				null,
				InputOption::VALUE_OPTIONAL,
				'only get the tasks for one app ID'
			)
			->addOption(
				'customId',
				null,
				InputOption::VALUE_OPTIONAL,
				'only get the tasks for one custom ID'
			)
			->addOption(
				'status',
				's',
				InputOption::VALUE_OPTIONAL,
				'only get the tasks that have a specific status (STATUS_UNKNOWN=0, STATUS_SCHEDULED=1, STATUS_RUNNING=2, STATUS_SUCCESSFUL=3, STATUS_FAILED=4, STATUS_CANCELLED=5)',
			)
			->addOption(
				'scheduledAfter',
				null,
				InputOption::VALUE_OPTIONAL,
				'only get the tasks that were scheduled after a specific date (Unix timestamp)'
			)
			->addOption(
				'endedBefore',
				null,
				InputOption::VALUE_OPTIONAL,
				'only get the tasks that ended before a specific date (Unix timestamp)'
			)
			->addOption(
				'limit',
				'l',
				InputOption::VALUE_REQUIRED,
				'maximum number of (most recent) tasks to list, 0 for no limit',
				'10'
			)
			->addOption(
				'includeIO',
				null,
				InputOption::VALUE_NONE,
				'include the input and output values of each task',
			);
		parent::configure();
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$userIdFilter = $input->getOption('userIdFilter');
		if ($userIdFilter === null) {
			$userIdFilter = '';
		} elseif ($userIdFilter === '') {
			$userIdFilter = null;
		}
		$type = $input->getOption('type');
		$appId = $input->getOption('appId');
		$customId = $input->getOption('customId');
		$status = $input->getOption('status') !== null ? (int)$input->getOption('status') : null;
		$scheduledAfter = $input->getOption('scheduledAfter') !== null ? (int)$input->getOption('scheduledAfter') : null;
		$endedBefore = $input->getOption('endedBefore') !== null ? (int)$input->getOption('endedBefore') : null;

		$limitOption = (string)$input->getOption('limit');
		if (!ctype_digit($limitOption)) {
			$output->writeln('<error>The limit must be a non-negative integer (0 for no limit).</error>');
			return 1;
		}
		$limit = (int)$limitOption;

		$includeIO = (bool)$input->getOption('includeIO');
		$jsonOutput = in_array($input->getOption('output'), [Base::OUTPUT_FORMAT_JSON, Base::OUTPUT_FORMAT_JSON_PRETTY], true);

		if (!$includeIO && !$jsonOutput) {
			$output->writeln('<info>Not displaying input and output values, use --includeIO to include them in the response.</info>');
		}

		$tasks = $this->taskProcessingManager->getTasks(
			$userIdFilter, $type, $appId, $customId, $status, $scheduledAfter, $endedBefore, $limit ?: null, $includeIO
		);
		$arrayTasks = array_map(static function (Task $task) use ($includeIO, $jsonOutput) {
			$jsonTask = $task->jsonSerialize();
			$jsonTask['error_message'] = $task->getErrorMessage();
			// leaving the keys might send an impression that input and output values were empty
			// for json outputs, we leave the keys in so scripts don't break
			if (!$includeIO && !$jsonOutput) {
				unset($jsonTask['input'], $jsonTask['output']);
			}
			return $jsonTask;
		}, $tasks);

		$this->writeArrayInOutputFormat($input, $output, $arrayTasks);
		return 0;
	}
}
