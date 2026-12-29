<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\TaskProcessing;

use OC\Server;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ISession;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\ISynchronousProvider;
use Psr\Log\LoggerInterface;

/**
 * Runs tasks in the process that scheduled them, once the client has its response.
 *
 * Tasks that are not started here stay scheduled for the worker or background job.
 */
class DeferredTaskRunner {
	/** Default for the seconds after which no further task is started */
	private const int DEFAULT_TIME_LIMIT = 60;

	/** @var list<int> */
	private array $taskIds = [];
	private bool $registered = false;

	public function __construct(
		private readonly Server $server,
		private readonly IManager $manager,
		private readonly IOutput $output,
		private readonly ISession $session,
		private readonly IDBConnection $connection,
		private readonly IConfig $config,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Remember a scheduled task to run after the response of the current request
	 */
	public function add(int $taskId): void {
		$this->taskIds[] = $taskId;
		if (!$this->registered) {
			$this->server->registerDeferredFunction($this->run(...));
			$this->registered = true;
		}
	}

	public function run(): void {
		if (!$this->finishResponse()) {
			$this->taskIds = [];
			return;
		}

		$deadline = $this->timeFactory->getTime()
			+ $this->config->getSystemValueInt('deferred_task_time_limit', self::DEFAULT_TIME_LIMIT);
		while ($this->taskIds !== [] && $this->timeFactory->getTime() < $deadline) {
			$taskId = array_shift($this->taskIds);
			try {
				$this->runTask($taskId);
			} catch (\Throwable $e) {
				$this->logger->error('Could not run task {taskId} after the response', [
					'app' => 'core',
					'taskId' => $taskId,
					'exception' => $e,
				]);
			}
		}
		$this->taskIds = [];
	}

	/**
	 * @return bool false when the client would have to wait for the tasks
	 */
	private function finishResponse(): bool {
		if (!$this->config->getSystemValueBool('flush_response_early', true)) {
			return false;
		}
		if ($this->connection->inTransaction()) {
			$this->logger->warning('Not running tasks after the response because a database transaction is still open', ['app' => 'core']);
			return false;
		}

		ignore_user_abort(true);
		// Otherwise the next request of the same client blocks on the session lock
		$this->session->close();

		return $this->output->finishRequest();
	}

	private function runTask(int $taskId): void {
		$task = $this->manager->getTask($taskId);
		$provider = $this->manager->getPreferredProvider($task->getTaskTypeId());
		if (!$provider instanceof ISynchronousProvider || !$this->manager->lockTask($task)) {
			return;
		}

		// Locking stores the start time, which the task loaded before does not have
		$this->manager->processTask($this->manager->getTask($taskId), $provider);
	}
}
