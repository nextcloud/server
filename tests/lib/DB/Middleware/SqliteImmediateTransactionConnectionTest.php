<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB\Middleware;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Exception as DoctrineException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OC\DB\Connection;
use OC\DB\ConnectionFactory;
use OC\DB\Middleware\SqliteImmediateTransactionConnection;
use OC\DB\Middleware\SqliteImmediateTransactionMiddleware;
use OC\SystemConfig;
use OCP\ICacheFactory;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Test\TestCase;

/**
 * Two connections to the same SQLite file stand for two concurrent requests.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class SqliteImmediateTransactionConnectionTest extends TestCase {
	/** In milliseconds */
	private const int BUSY_TIMEOUT = 1000;

	private string $path;
	/** @var list<Connection> */
	private array $connections = [];
	private Connection $connection;
	private Connection $otherConnection;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->path = Server::get(ITempManager::class)->getTemporaryFolder() . 'test.db';
		$this->connection = $this->connect();
		$this->connection->executeStatement('CREATE TABLE test (value TEXT)');
		$this->connection->executeStatement("INSERT INTO test VALUES ('initial')");
		$this->otherConnection = $this->connect();
		$this->read($this->otherConnection);
	}

	#[\Override]
	protected function tearDown(): void {
		foreach ($this->connections as $connection) {
			$connection->close();
		}

		parent::tearDown();
	}

	private function connect(string $journalMode = 'WAL', int $busyTimeout = 0): Connection {
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')
			->willReturnArgument(1);
		$factory = new ConnectionFactory($config, $this->createMock(ICacheFactory::class));

		$connection = $this->connections[] = $factory->getConnection('sqlite', [
			'path' => $this->path,
			'sqlite.journal_mode' => $journalMode,
		]);
		// Without it, PDO waits up to 60 seconds for a lock
		$connection->executeStatement('PRAGMA busy_timeout = ' . $busyTimeout);

		return $connection;
	}

	private function reconnect(string $journalMode): void {
		$this->connection->close();
		$this->otherConnection->close();
		$this->connection = $this->connect($journalMode);
		$this->otherConnection = $this->connect($journalMode);
	}

	private function connectDriver(): DriverConnection {
		return (new SqliteImmediateTransactionMiddleware())->wrap(new Driver())->connect([
			'path' => $this->path,
			'driverOptions' => [\PDO::ATTR_TIMEOUT => 0],
		]);
	}

	private function read(Connection $connection): string {
		return $connection->executeQuery('SELECT value FROM test')->fetchOne();
	}

	private function write(Connection $connection, string $value): void {
		$connection->executeStatement('UPDATE test SET value = ?', [$value]);
	}

	private function assertWaitsForTheWriteLock(callable $callback): void {
		$start = hrtime(true);
		$callback();
		$milliseconds = (hrtime(true) - $start) / 1_000_000;

		$this->assertGreaterThanOrEqual(self::BUSY_TIMEOUT, $milliseconds);
		$this->assertLessThan(1.9 * self::BUSY_TIMEOUT, $milliseconds);
	}

	private function isInNativeTransaction(Connection $connection): bool {
		/** @var \PDO $pdo */
		$pdo = $connection->getNativeConnection();

		return $pdo->inTransaction();
	}

	public static function dataJournalModes(): array {
		return [
			'WAL' => ['journalMode' => 'WAL'],
			'DELETE' => ['journalMode' => 'DELETE'],
		];
	}

	public function testTransactionTakesTheWriteLockWhenItStarts(): void {
		$this->connection->beginTransaction();

		$this->expectException(LockWaitTimeoutException::class);
		$this->otherConnection->executeStatement('BEGIN IMMEDIATE');
	}

	public static function dataRollbackJournalModes(): array {
		return [
			'DELETE' => ['journalMode' => 'DELETE'],
			'TRUNCATE' => ['journalMode' => 'TRUNCATE'],
			'PERSIST' => ['journalMode' => 'PERSIST'],
		];
	}

	#[DataProvider('dataRollbackJournalModes')]
	public function testReadOnlyTransactionWithARollbackJournal(string $journalMode): void {
		$this->connection->executeStatement("INSERT INTO test VALUES ('second')");
		$this->reconnect($journalMode);
		$result = $this->otherConnection->executeQuery('SELECT value FROM test');
		$this->assertSame('initial', $result->fetchOne());

		$this->connection->beginTransaction();
		$this->assertSame('initial', $this->read($this->connection));
		$this->connection->commit();

		$this->assertFalse($this->isInNativeTransaction($this->connection));
		$this->assertSame('initial', $this->read($this->connect($journalMode)));
		$this->assertSame('second', $result->fetchOne());
	}

	public function testBeginWhileTheJournalModeCanNotBeRead(): void {
		$this->reconnect('DELETE');
		$connection = $this->connectDriver();
		$this->otherConnection->executeStatement('BEGIN EXCLUSIVE');

		$this->assertTrue($connection->beginTransaction());
		$connection->rollBack();
	}

	public function testWriteAheadLogIsRemembered(): void {
		$result = $this->createMock(Result::class);
		$result->method('fetchOne')
			->willReturn('wal');
		$wrappedConnection = $this->createMock(DriverConnection::class);
		$wrappedConnection->method('beginTransaction')
			->willReturn(true);
		$wrappedConnection->expects($this->once())
			->method('query')
			->with('PRAGMA journal_mode')
			->willReturn($result);
		$connection = new SqliteImmediateTransactionConnection($wrappedConnection);

		$connection->beginTransaction();
		$connection->beginTransaction();
	}

	public function testTransactionIsKeptIfTheJournalModeCanNotBeRead(): void {
		$wrappedConnection = $this->createMock(DriverConnection::class);
		$wrappedConnection->method('query')
			->willThrowException($this->createMock(DriverException::class));
		$wrappedConnection->expects($this->once())
			->method('beginTransaction')
			->willReturn(true);
		$wrappedConnection->expects($this->never())
			->method('exec');

		$this->assertTrue((new SqliteImmediateTransactionConnection($wrappedConnection))->beginTransaction());
	}

	public function testBeginAfterTheJournalModeWasChanged(): void {
		$this->reconnect('DELETE');
		$this->connection->beginTransaction();
		$this->connection->commit();

		$this->otherConnection = $this->connect();
		$this->assertSame('initial', $this->read($this->otherConnection));
		$this->assertSame('initial', $this->read($this->connection));
		$this->connection->beginTransaction();

		$this->expectException(LockWaitTimeoutException::class);
		$this->write($this->otherConnection, 'other');
	}

	#[DataProvider('dataJournalModes')]
	public function testReadThenWriteIsNotInterrupted(string $journalMode): void {
		$this->reconnect($journalMode);

		$this->connection->beginTransaction();
		$this->assertSame('initial', $this->read($this->connection));
		try {
			$this->write($this->otherConnection, 'other');
			$this->fail('The other connection should not be able to write');
		} catch (LockWaitTimeoutException) {
		}
		$this->write($this->connection, 'changed');
		$this->connection->commit();

		$this->assertSame('changed', $this->read($this->otherConnection));
		$this->write($this->otherConnection, 'other');
		$this->assertSame('other', $this->read($this->connection));
	}

	#[DataProvider('dataJournalModes')]
	public function testOtherConnectionsCanReadDuringTheTransaction(string $journalMode): void {
		$this->reconnect($journalMode);

		$this->connection->beginTransaction();
		$this->write($this->connection, 'changed');

		$this->assertSame('initial', $this->read($this->otherConnection));
		$this->connection->commit();
		$this->assertSame('changed', $this->read($this->otherConnection));
	}

	public function testReadOnlyTransactionReleasesTheWriteLock(): void {
		$this->connection->beginTransaction();
		$this->read($this->connection);
		$this->connection->commit();

		$this->write($this->otherConnection, 'other');
		$this->assertSame('other', $this->read($this->connection));
	}

	public function testRollBack(): void {
		$this->connection->beginTransaction();
		$this->write($this->connection, 'changed');
		$this->connection->rollBack();

		$this->assertSame('initial', $this->read($this->connection));
		$this->write($this->otherConnection, 'other');
		$this->assertSame('other', $this->read($this->connection));
	}

	public function testNestedTransactions(): void {
		$this->connection->beginTransaction();
		$this->write($this->connection, 'outer');
		$this->connection->beginTransaction();
		$this->write($this->connection, 'inner');
		$this->connection->rollBack();
		$this->connection->beginTransaction();
		$this->assertSame('outer', $this->read($this->connection));
		$this->connection->commit();

		$this->assertSame('initial', $this->read($this->otherConnection));
		$this->connection->commit();
		$this->assertSame('outer', $this->read($this->otherConnection));
	}

	public function testPdoKnowsAboutTheTransaction(): void {
		$this->connection->beginTransaction();
		$this->assertTrue($this->isInNativeTransaction($this->connection));
		$this->connection->commit();
		$this->assertFalse($this->isInNativeTransaction($this->connection));

		$this->connection->beginTransaction();
		$this->connection->rollBack();
		$this->assertFalse($this->isInNativeTransaction($this->connection));
	}

	public function testTransactionCanReadWithoutTheWriteLock(): void {
		$this->otherConnection = $this->connect(busyTimeout: self::BUSY_TIMEOUT);
		$this->read($this->otherConnection);
		$this->connection->beginTransaction();
		$this->write($this->connection, 'changed');

		$this->assertWaitsForTheWriteLock(fn () => $this->otherConnection->beginTransaction());
		$this->assertTrue($this->isInNativeTransaction($this->otherConnection));
		$this->assertSame('initial', $this->read($this->otherConnection));
		$this->otherConnection->commit();
		$this->assertFalse($this->isInNativeTransaction($this->otherConnection));

		$this->connection->commit();
		$this->assertSame('changed', $this->read($this->otherConnection));
	}

	public function testTransactionCanNotWriteWithoutTheWriteLock(): void {
		$this->otherConnection = $this->connect(busyTimeout: self::BUSY_TIMEOUT);
		$this->read($this->otherConnection);
		$this->connection->beginTransaction();

		$this->otherConnection->beginTransaction();
		$this->assertWaitsForTheWriteLock(function (): void {
			try {
				$this->write($this->otherConnection, 'other');
				$this->fail('The other connection should not be able to write');
			} catch (LockWaitTimeoutException) {
			}
		});
		$this->otherConnection->rollBack();
		$this->assertFalse($this->isInNativeTransaction($this->otherConnection));
		$this->connection->commit();

		$this->otherConnection->beginTransaction();
		$this->write($this->otherConnection, 'other');
		$this->otherConnection->commit();
		$this->assertSame('other', $this->read($this->connection));
	}

	public function testFirstWriteAfterTheWriteLockIsReleased(): void {
		$this->connection->beginTransaction();
		$this->otherConnection->beginTransaction();
		$this->connection->commit();

		$this->write($this->otherConnection, 'other');
		$this->otherConnection->commit();
		$this->assertSame('other', $this->read($this->connection));
	}

	public function testDriverReportsTheStartedTransaction(): void {
		$connection = $this->connectDriver();
		$this->assertTrue($connection->beginTransaction(), 'with the write lock');
		$connection->commit();

		$this->connection->beginTransaction();
		$this->assertTrue($connection->beginTransaction(), 'without the write lock');
		$connection->rollBack();
		$this->connection->commit();

		$this->connection->executeStatement("INSERT INTO test VALUES ('second')");
		$result = $connection->query("UPDATE test SET value = 'changed' RETURNING value");
		$result->fetchOne();
		$this->assertTrue($connection->beginTransaction(), 'while another statement is writing');
		$result->free();
		$connection->commit();
	}

	public function testBeginDuringAnUnfinishedRead(): void {
		$this->connection->executeStatement("INSERT INTO test VALUES ('second')");
		$result = $this->connection->executeQuery('SELECT value FROM test');
		$this->assertSame('initial', $result->fetchOne());
		$this->write($this->otherConnection, 'other');

		$this->connection->beginTransaction();
		$this->assertSame('initial', $this->read($this->connection));
		$this->connection->commit();

		$this->assertSame('second', $result->fetchOne());
	}

	public function testBeginDuringAnUnfinishedWrite(): void {
		$this->connection->executeStatement("INSERT INTO test VALUES ('second')");
		$result = $this->connection->executeQuery("UPDATE test SET value = 'changed' RETURNING value");
		$this->assertSame('changed', $result->fetchOne());

		$this->connection->beginTransaction();
		$this->assertTrue($this->isInNativeTransaction($this->connection));
		$result->free();
		$this->connection->commit();

		$this->assertFalse($this->isInNativeTransaction($this->connection));
		$this->assertSame('changed', $this->read($this->otherConnection));
	}

	public function testBeginKeepsATransactionThatWasNotStartedByDoctrine(): void {
		$this->connection->executeStatement('BEGIN');
		$this->write($this->connection, 'changed');

		try {
			$this->connection->beginTransaction();
			$this->fail('It should not be possible to start a second transaction');
		} catch (\PDOException|DoctrineException $e) {
			$this->assertStringContainsString('transaction', $e->getMessage());
		}
		$this->assertSame('initial', $this->read($this->otherConnection));
		$this->connection->executeStatement('COMMIT');
		$this->assertSame('changed', $this->read($this->otherConnection));
	}

	public function testFunctionsAreRegistered(): void {
		$this->assertSame(md5('test'), $this->connection->executeQuery("SELECT md5('test')")->fetchOne());
	}
}
