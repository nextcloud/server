<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Cache;

use Doctrine\DBAL\Driver\Exception as TheDriverException;
use Doctrine\DBAL\Exception as DoctrineException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\Exceptions\DbalException;
use OC\DB\QueryBuilder\QueryBuilder;
use OC\DB\QueryBuilder\Sharded\ShardDefinition;
use OC\Files\Cache\Propagator;
use OC\Files\Storage\Temporary;
use OC\SystemConfig;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class PropagatorTest extends TestCase {
	private IStorage $storage;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->storage = new Temporary();
		$this->storage->mkdir('foo/bar');
		$this->storage->file_put_contents('foo/bar/file.txt', 'bar');
		$this->storage->getScanner()->scan('');
	}

	/**
	 * @param $paths
	 * @return ICacheEntry[]
	 */
	private function getFileInfos($paths) {
		$values = array_map(function ($path) {
			return $this->storage->getCache()->get($path);
		}, $paths);
		return array_combine($paths, $values);
	}

	public function testEtagPropagation(): void {
		$paths = ['', 'foo', 'foo/bar'];
		$oldInfos = $this->getFileInfos($paths);
		$this->storage->getPropagator()->propagateChange('foo/bar/file.txt', time());
		$newInfos = $this->getFileInfos($paths);

		foreach ($oldInfos as $i => $oldInfo) {
			$this->assertNotEquals($oldInfo->getEtag(), $newInfos[$i]->getEtag());
		}
	}

	public function testTimePropagation(): void {
		$paths = ['', 'foo', 'foo/bar'];
		$oldTime = time() - 200;
		$targetTime = time() - 100;
		$now = time();
		$cache = $this->storage->getCache();
		$cache->put('', ['mtime' => $now]);
		$cache->put('foo', ['mtime' => $now]);
		$cache->put('foo/bar', ['mtime' => $oldTime]);
		$cache->put('foo/bar/file.txt', ['mtime' => $oldTime]);
		$this->storage->getPropagator()->propagateChange('foo/bar/file.txt', $targetTime);
		$newInfos = $this->getFileInfos($paths);

		$this->assertEquals($targetTime, $newInfos['foo/bar']->getMTime());

		// dont lower mtimes
		$this->assertEquals($now, $newInfos['foo']->getMTime());
		$this->assertEquals($now, $newInfos['']->getMTime());
	}

	public function testSizePropagation(): void {
		$paths = ['', 'foo', 'foo/bar'];
		$oldInfos = $this->getFileInfos($paths);
		$this->storage->getPropagator()->propagateChange('foo/bar/file.txt', time(), 10);
		$newInfos = $this->getFileInfos($paths);

		foreach ($oldInfos as $i => $oldInfo) {
			$this->assertEquals($oldInfo->getSize() + 10, $newInfos[$i]->getSize());
		}
	}

	public function testSizePropagationNoNegative(): void {
		$paths = ['', 'foo', 'foo/bar'];
		$oldInfos = $this->getFileInfos($paths);
		$this->storage->getPropagator()->propagateChange('foo/bar/file.txt', time(), -100);
		$newInfos = $this->getFileInfos($paths);

		foreach ($oldInfos as $i => $oldInfo) {
			$this->assertEquals(-1, $newInfos[$i]->getSize());
		}
	}

	public function testBatchedPropagation(): void {
		$this->storage->mkdir('foo/baz');
		$this->storage->mkdir('asd');
		$this->storage->file_put_contents('asd/file.txt', 'bar');
		$this->storage->file_put_contents('foo/baz/file.txt', 'bar');
		$this->storage->getScanner()->scan('');

		$paths = ['', 'foo', 'foo/bar', 'asd', 'foo/baz'];

		$oldInfos = $this->getFileInfos($paths);
		$propagator = $this->storage->getPropagator();

		$propagator->beginBatch();
		$propagator->propagateChange('asd/file.txt', time(), 10);
		$propagator->propagateChange('foo/bar/file.txt', time(), 2);

		$newInfos = $this->getFileInfos($paths);

		// no changes until we finish the batch
		foreach ($oldInfos as $i => $oldInfo) {
			$this->assertEquals($oldInfo->getSize(), $newInfos[$i]->getSize());
			$this->assertEquals($oldInfo->getEtag(), $newInfos[$i]->getEtag());
			$this->assertEquals($oldInfo->getMTime(), $newInfos[$i]->getMTime());
		}

		$propagator->commitBatch();

		$newInfos = $this->getFileInfos($paths);

		foreach ($oldInfos as $i => $oldInfo) {
			if ($oldInfo->getPath() !== 'foo/baz') {
				$this->assertNotEquals($oldInfo->getEtag(), $newInfos[$i]->getEtag(), "etag for {$oldInfo->getPath()} not updated");
			}
		}

		$this->assertEquals($oldInfos['']->getSize() + 12, $newInfos['']->getSize());
		$this->assertEquals($oldInfos['asd']->getSize() + 10, $newInfos['asd']->getSize());
		$this->assertEquals($oldInfos['foo']->getSize() + 2, $newInfos['foo']->getSize());
		$this->assertEquals($oldInfos['foo/bar']->getSize() + 2, $newInfos['foo/bar']->getSize());
		$this->assertEquals($oldInfos['foo/baz']->getSize(), $newInfos['foo/baz']->getSize());
	}

	public function testPropagateChangeBeginTransactionFails(): void {
		$exception = DbalException::wrap(new DoctrineException('The transaction could not be started'));
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')
			->willReturnCallback(Server::get(IDBConnection::class)->getQueryBuilder(...));
		$connection->method('beginTransaction')
			->willThrowException($exception);
		$connection->expects($this->never())
			->method('rollBack');
		$propagator = new Propagator($this->storage, $connection);

		$this->expectExceptionObject($exception);
		$propagator->propagateChange('foo/bar/file.txt', time(), 10);
	}

	public function testCommitBatchBeginTransactionFails(): void {
		$exception = new \RuntimeException('The transaction could not be started');
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('beginTransaction')
			->willThrowException($exception);
		$connection->expects($this->never())
			->method('rollBack');

		$propagator = new Propagator($this->storage, $connection);
		$propagator->beginBatch();
		$propagator->propagateChange('foo/bar/file.txt', time(), 10);

		$this->expectExceptionObject($exception);
		$propagator->commitBatch();
	}

	public function testPropagateChangeRetriesAfterFailedCommit(): void {
		$connection = $this->createConnectionWithFailingCommits(1);
		if ($connection->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$this->markTestSkipped('Changes run without a transaction on SQLite');
		}
		$oldSize = $this->storage->getCache()->get('foo')->getSize();

		(new Propagator($this->storage, $connection))->propagateChange('foo/bar/file.txt', time(), 10);

		$this->assertSame(2, $connection->commits);
		$this->assertEquals($oldSize + 10, $this->storage->getCache()->get('foo')->getSize());
	}

	public static function dataPropagateChangeLogsAnError(): array {
		return [
			'deadlock' => ['exceptionClass' => DeadlockException::class, 'expectedAttempts' => Propagator::MAX_RETRIES],
			'lock wait timeout' => ['exceptionClass' => LockWaitTimeoutException::class, 'expectedAttempts' => 1],
		];
	}

	/** @param class-string<DeadlockException|LockWaitTimeoutException> $exceptionClass */
	#[DataProvider('dataPropagateChangeLogsAnError')]
	public function testPropagateChangeLogsAnError(string $exceptionClass, int $expectedAttempts): void {
		$connection = $this->createConnectionWithFailingCommits(Propagator::MAX_RETRIES, exceptionClass: $exceptionClass);
		if ($connection->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$this->markTestSkipped('Changes run without a transaction on SQLite');
		}
		$oldSize = $this->storage->getCache()->get('foo')->getSize();
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('error')
			->with('Could not propagate the change of {path} on storage {storage}', $this->callback(
				fn (array $context): bool => $context['app'] === 'core'
					&& $context['path'] === 'foo/bar/file.txt'
					&& $context['storage'] === $this->storage->getCache()->getNumericStorageId()
					&& $context['exception'] instanceof DbalException,
			));
		$this->overwriteService(LoggerInterface::class, $logger);

		(new Propagator($this->storage, $connection))->propagateChange('foo/bar/file.txt', time(), 10);

		$this->assertSame($expectedAttempts, $connection->commits);
		$this->assertEquals($oldSize, $this->storage->getCache()->get('foo')->getSize());
	}

	public function testPropagateChangeFailsInsideATransaction(): void {
		$connection = $this->createConnectionWithFailingCommits(1);
		if ($connection->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$this->markTestSkipped('Changes run without a transaction on SQLite');
		}
		$oldSize = $this->storage->getCache()->get('foo')->getSize();
		$connection->beginTransaction();

		try {
			(new Propagator($this->storage, $connection))->propagateChange('foo/bar/file.txt', time(), 10);
			$this->fail('The propagation should fail');
		} catch (DbalException $e) {
			$this->assertTrue($e->isRetryable());
		} finally {
			$connection->rollBack();
		}

		$this->assertSame(1, $connection->commits);
		$this->assertEquals($oldSize, $this->storage->getCache()->get('foo')->getSize());
	}

	public function testPropagateChangeFailsIfTheEnclosingTransactionIsLost(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')
			->willReturnCallback(Server::get(IDBConnection::class)->getQueryBuilder(...));
		$connection->method('inTransaction')
			->willReturnOnConsecutiveCalls(true, true, false);
		$exception = DbalException::wrap(new DeadlockException($this->createMock(TheDriverException::class), null));
		$connection->expects($this->once())
			->method('beginTransaction')
			->willThrowException($exception);

		$this->expectExceptionObject($exception);
		(new Propagator($this->storage, $connection))->propagateChange('foo/bar/file.txt', time(), 10);
	}

	public static function dataCommitBatchAttempts(): array {
		return [
			'MySQL' => ['databaseProvider' => IDBConnection::PLATFORM_MYSQL, 'isSharded' => false, 'expectedAttempts' => Propagator::MAX_RETRIES],
			'SQLite' => ['databaseProvider' => IDBConnection::PLATFORM_SQLITE, 'isSharded' => false, 'expectedAttempts' => 1],
			'sharded' => ['databaseProvider' => IDBConnection::PLATFORM_MYSQL, 'isSharded' => true, 'expectedAttempts' => 1],
		];
	}

	#[DataProvider('dataCommitBatchAttempts')]
	public function testCommitBatchAttempts(string $databaseProvider, bool $isSharded, int $expectedAttempts): void {
		$exception = DbalException::wrap(new DeadlockException($this->createMock(TheDriverException::class), null));
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getDatabaseProvider')
			->willReturn($databaseProvider);
		$connection->method('getShardDefinition')
			->willReturn($isSharded ? $this->createMock(ShardDefinition::class) : null);
		$connection->expects($this->exactly($expectedAttempts))
			->method('beginTransaction')
			->willThrowException($exception);
		$propagator = new Propagator($this->storage, $connection);
		$propagator->beginBatch();
		$propagator->propagateChange('foo/bar/file.txt', time(), 10);

		$this->expectExceptionObject($exception);
		$propagator->commitBatch();
	}

	public function testCommitEmptyBatch(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->expects($this->never())
			->method('beginTransaction');
		$propagator = new Propagator($this->storage, $connection);
		$propagator->beginBatch();

		$propagator->commitBatch();
	}

	public function testPropagateChangeAttempts(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getDatabaseProvider')
			->willReturn(IDBConnection::PLATFORM_MYSQL);
		$connection->method('getQueryBuilder')
			->willReturnCallback(Server::get(IDBConnection::class)->getQueryBuilder(...));
		$connection->expects($this->exactly(Propagator::MAX_RETRIES))
			->method('beginTransaction')
			->willThrowException(DbalException::wrap(new DeadlockException($this->createMock(TheDriverException::class), null)));

		(new Propagator($this->storage, $connection))->propagateChange('foo/bar/file.txt', time(), 10);
	}

	public function testPropagateChangeWithoutTransactionOnSqlite(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getDatabaseProvider')
			->willReturn(IDBConnection::PLATFORM_SQLITE);
		$connection->method('getQueryBuilder')
			->willReturnCallback(Server::get(IDBConnection::class)->getQueryBuilder(...));
		$connection->expects($this->never())
			->method('beginTransaction');
		$oldSize = $this->storage->getCache()->get('foo')->getSize();

		(new Propagator($this->storage, $connection))->propagateChange('foo/bar/file.txt', time(), 10);

		$this->assertEquals($oldSize + 10, $this->storage->getCache()->get('foo')->getSize());
	}

	public function testPropagateChangeLogsAnErrorAfterOneAttemptOnSqlite(): void {
		$exception = DbalException::wrap(new LockWaitTimeoutException($this->createMock(TheDriverException::class), null));
		$builder = new class(Server::get(IDBConnection::class), Server::get(SystemConfig::class), Server::get(LoggerInterface::class), $exception) extends QueryBuilder {
			public int $statements = 0;

			public function __construct(
				ConnectionAdapter $connection,
				SystemConfig $systemConfig,
				LoggerInterface $logger,
				private DbalException $exception,
			) {
				parent::__construct($connection, $systemConfig, $logger);
			}

			#[\Override]
			public function executeStatement(?IDBConnection $connection = null): int {
				$this->statements++;
				throw $this->exception;
			}
		};
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getDatabaseProvider')
			->willReturn(IDBConnection::PLATFORM_SQLITE);
		$connection->method('getQueryBuilder')
			->willReturn($builder);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('error')
			->with('Could not propagate the change of {path} on storage {storage}', $this->callback(
				fn (array $context): bool => $context['exception'] === $exception,
			));
		$this->overwriteService(LoggerInterface::class, $logger);

		(new Propagator($this->storage, $connection))->propagateChange('foo/bar/file.txt', time(), 10);

		$this->assertSame(1, $builder->statements);
	}

	public function testCommitBatchRetriesAfterFailedCommit(): void {
		$connection = $this->createConnectionWithFailingCommits(1);
		if ($connection->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$this->markTestSkipped('Batches are not repeated on SQLite');
		}
		$oldSize = $this->storage->getCache()->get('foo')->getSize();
		$propagator = new Propagator($this->storage, $connection);
		$propagator->beginBatch();
		$propagator->propagateChange('foo/bar/file.txt', time(), 10);

		$propagator->commitBatch();

		$this->assertSame(2, $connection->commits);
		$this->assertEquals($oldSize + 10, $this->storage->getCache()->get('foo')->getSize());
	}

	public function testCommitBatchDiscardsTheBatchAfterTheLastAttempt(): void {
		$connection = $this->createConnectionWithFailingCommits(Propagator::MAX_RETRIES);
		$oldSize = $this->storage->getCache()->get('foo')->getSize();
		$propagator = new Propagator($this->storage, $connection);
		$propagator->beginBatch();
		$propagator->propagateChange('foo/bar/file.txt', time(), 10);
		try {
			$propagator->commitBatch();
			$this->fail('The batch should fail');
		} catch (DbalException) {
		}
		$connection->failingCommits = 0;

		$propagator->beginBatch();
		$propagator->commitBatch();

		$this->assertEquals($oldSize, $this->storage->getCache()->get('foo')->getSize());
	}

	/**
	 * A connection whose first commits fail
	 *
	 * @param class-string<DeadlockException|LockWaitTimeoutException> $exceptionClass
	 */
	private function createConnectionWithFailingCommits(int $failingCommits, string $exceptionClass = DeadlockException::class): ConnectionAdapter {
		/** @var ConnectionAdapter $connection */
		$connection = Server::get(IDBConnection::class);
		if ($connection->getShardDefinition('filecache') !== null) {
			$this->markTestSkipped('Transactions do not cover sharded tables');
		}

		$exception = DbalException::wrap(new $exceptionClass($this->createMock(TheDriverException::class), null));

		return new class($connection->getInner(), $failingCommits, $exception) extends ConnectionAdapter {
			public int $commits = 0;

			public function __construct(
				Connection $inner,
				public int $failingCommits,
				private DbalException $exception,
			) {
				parent::__construct($inner);
			}

			#[\Override]
			public function commit(): void {
				if (++$this->commits <= $this->failingCommits) {
					throw $this->exception;
				}
				parent::commit();
			}
		};
	}
}
