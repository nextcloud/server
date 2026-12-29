<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\TaskProcessing;

use OC\Server;
use OC\TaskProcessing\DeferredTaskRunner;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ISession;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class DeferredTaskRunnerTest extends \Test\TestCase {
	private Server&MockObject $server;
	private IManager&MockObject $manager;
	private IOutput&MockObject $output;
	private ISession&MockObject $session;
	private IDBConnection&MockObject $connection;
	private ITimeFactory&MockObject $timeFactory;
	private LoggerInterface&MockObject $logger;
	private DeferredTaskRunner $runner;

	private bool $flushEarly = true;
	private ?int $timeLimit = null;
	private int $now = 1000;
	/** @var list<int> */
	private array $processed = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->server = $this->createMock(Server::class);
		$this->manager = $this->createMock(IManager::class);
		$this->output = $this->createMock(IOutput::class);
		$this->session = $this->createMock(ISession::class);
		$this->connection = $this->createMock(IDBConnection::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')
			->willReturnCallback(fn (string $key): bool => $key === 'flush_response_early' && $this->flushEarly);
		$config->method('getSystemValueInt')
			->willReturnCallback(fn (string $key, int $default): int => $this->timeLimit ?? $default);
		$this->timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->manager->method('getTask')->willReturnCallback(function (int $id): Task {
			$task = new Task('test', [], 'test', null);
			$task->setId($id);
			return $task;
		});

		$this->runner = new DeferredTaskRunner(
			$this->server,
			$this->manager,
			$this->output,
			$this->session,
			$this->connection,
			$config,
			$this->timeFactory,
			$this->logger,
		);
	}

	private function useSynchronousProvider(): void {
		$this->manager->method('getPreferredProvider')->willReturn($this->createMock(ISynchronousProvider::class));
	}

	/** Each task takes the given number of seconds */
	private function recordProcessedTasks(int $duration = 0): void {
		$this->manager->method('processTask')->willReturnCallback(function (Task $task) use ($duration): bool {
			$this->processed[] = (int)$task->getId();
			$this->now += $duration;
			return true;
		});
	}

	public function testRegistersOnce(): void {
		$this->server->expects($this->once())->method('registerDeferredFunction');

		$this->runner->add(1);
		$this->runner->add(2);
	}

	public function testRunsTasksInOrderAfterFinishingTheResponse(): void {
		$this->useSynchronousProvider();
		$this->manager->method('lockTask')->willReturn(true);
		$this->recordProcessedTasks();
		$this->session->expects($this->once())->method('close');
		$this->output->expects($this->once())->method('finishRequest')->willReturnCallback(function (): bool {
			$this->assertSame([], $this->processed);
			return true;
		});

		$this->runner->add(1);
		$this->runner->add(2);
		$this->runner->run();

		$this->assertSame([1, 2], $this->processed);
	}

	public function testFailingTaskDoesNotStopTheNextOne(): void {
		$this->useSynchronousProvider();
		$this->output->method('finishRequest')->willReturn(true);
		$this->manager->method('lockTask')->willReturnCallback(static function (Task $task): bool {
			if ($task->getId() === 1) {
				throw new \RuntimeException('failed');
			}
			return true;
		});
		$this->recordProcessedTasks();
		$this->logger->expects($this->once())->method('error');

		$this->runner->add(1);
		$this->runner->add(2);
		$this->runner->run();

		$this->assertSame([2], $this->processed);
	}

	public function testSkipsTaskClaimedElsewhere(): void {
		$this->useSynchronousProvider();
		$this->output->method('finishRequest')->willReturn(true);
		$this->manager->method('lockTask')->willReturn(false);
		$this->manager->expects($this->never())->method('processTask');

		$this->runner->add(1);
		$this->runner->run();
	}

	public function testDoesNotClaimTasksOfOtherProviders(): void {
		$this->manager->method('getPreferredProvider')->willReturn($this->createMock(IProvider::class));
		$this->output->method('finishRequest')->willReturn(true);
		$this->manager->expects($this->never())->method('lockTask');

		$this->runner->add(1);
		$this->runner->run();
	}

	public static function dataResponseNotFinished(): array {
		return [
			'early flush disabled' => [false, false, true],
			'open transaction' => [true, true, true],
			'not supported by the SAPI' => [true, false, false],
		];
	}

	#[DataProvider('dataResponseNotFinished')]
	public function testLeavesTasksWhenTheClientWouldWait(bool $flushEarly, bool $inTransaction, bool $finished): void {
		$this->flushEarly = $flushEarly;
		$this->connection->method('inTransaction')->willReturn($inTransaction);
		$this->output->method('finishRequest')->willReturn($finished);
		$this->manager->expects($this->never())->method('lockTask');

		$this->runner->add(1);
		$this->runner->run();
	}

	public static function dataTimeLimit(): array {
		return [
			'default' => [null, [1, 2]],
			'configured' => [30, [1]],
			'disabled' => [0, []],
		];
	}

	#[DataProvider('dataTimeLimit')]
	public function testStartsNoTaskAfterTheTimeLimit(?int $timeLimit, array $expected): void {
		$this->timeLimit = $timeLimit;
		$this->useSynchronousProvider();
		$this->output->method('finishRequest')->willReturn(true);
		$this->manager->method('lockTask')->willReturn(true);
		$this->recordProcessedTasks(30);

		$this->runner->add(1);
		$this->runner->add(2);
		$this->runner->add(3);
		$this->runner->run();

		$this->assertSame($expected, $this->processed);
	}
}
