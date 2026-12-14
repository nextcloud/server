<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use OC\DB\Adapter;
use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class ConnectionTest extends TestCase {

	public function testSingleNodeConnectsToPrimaryOnly(): void {
		$connectionParams = [
			'user' => 'test',
			'password' => 'topsecret',
			'host' => 'test',
		];
		$adapter = $this->createMock(Adapter::class);
		$driver = $this->createMock(Driver::class);
		$configuration = $this->createMock(Configuration::class);
		$connection = $this->getMockBuilder(Connection::class)
			->onlyMethods(['connectTo'])
			->setConstructorArgs([
				[
					'adapter' => $adapter,
					'platform' => new MySQLPlatform(),
					'tablePrefix' => 'nctest',
					'primary' => $connectionParams,
					'replica' => [
						$connectionParams,
					],
				],
				$driver,
				$configuration,
			])
			->getMock();
		$driverConnection = $this->createMock(DriverConnection::class);
		$connection->expects(self::once())
			->method('connectTo')
			->with('primary')
			->willReturn($driverConnection);

		$connection->ensureConnectedToReplica();
		$connection->ensureConnectedToPrimary();
		$connection->ensureConnectedToReplica();
	}

	public function testClusterConnectsToPrimaryAndReplica(): void {
		$connectionParamsPrimary = [
			'user' => 'test',
			'password' => 'topsecret',
			'host' => 'testprimary',
		];
		$connectionParamsReplica = [
			'user' => 'test',
			'password' => 'topsecret',
			'host' => 'testreplica',
		];
		$adapter = $this->createMock(Adapter::class);
		$driver = $this->createMock(Driver::class);
		$configuration = $this->createMock(Configuration::class);
		$connection = $this->getMockBuilder(Connection::class)
			->onlyMethods(['connectTo'])
			->setConstructorArgs([
				[
					'adapter' => $adapter,
					'platform' => new MySQLPlatform(),
					'tablePrefix' => 'nctest',
					'primary' => $connectionParamsPrimary,
					'replica' => [
						$connectionParamsReplica,
					],
				],
				$driver,
				$configuration,
			])
			->getMock();
		$driverConnection = $this->createMock(DriverConnection::class);
		$connection->expects(self::exactly(2))
			->method('connectTo')
			->willReturn($driverConnection);

		$connection->ensureConnectedToReplica();
		$connection->ensureConnectedToPrimary();
		$connection->ensureConnectedToReplica();
	}

	public function testSuccessfulQueryResetsConnectivityCheckTimer(): void {
		$inner = $this->getInnerConnection();

		// Ensure the connection is established before touching the timer
		$qb = $inner->getQueryBuilder();
		$qb->select('configvalue')->from('appconfig')->setMaxResults(1);
		$qb->executeQuery()->closeCursor();

		$property = $this->backdateLastConnectionCheck($inner);
		$before = time();

		$qb->executeQuery()->closeCursor();

		// A connectivity probe firing between adjacent operations would reset
		// the driver level last insert id on MySQL
		self::assertGreaterThanOrEqual($before, max($property->getValue($inner)));
	}

	public function testPreparedStatementExecutionResetsConnectivityCheckTimer(): void {
		$inner = $this->getInnerConnection();

		$statement = $inner->prepare('SELECT `configvalue` FROM `*PREFIX*appconfig`', 1);

		$property = $this->backdateLastConnectionCheck($inner);
		$before = time();

		$statement->executeQuery()->free();

		self::assertGreaterThanOrEqual($before, max($property->getValue($inner)));
	}

	private function getInnerConnection(): Connection {
		$connection = Server::get(IDBConnection::class);
		if (!$connection instanceof ConnectionAdapter) {
			self::markTestSkipped('Test requires the real database connection');
		}

		return $connection->getInner();
	}

	public function testRollBackAfterFailedCommit(): void {
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->method('commit')
			->willThrowException(new \LogicException('The commit failed'));
		$driverConnection->expects(self::never())
			->method('rollBack');
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();

		try {
			$connection->commit();
			self::fail('The commit should fail');
		} catch (\LogicException) {
		}

		self::assertFalse($connection->inTransaction());
		$connection->rollBack();
	}

	public function testRollBackAfterRefusedCommit(): void {
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->expects(self::once())
			->method('rollBack');
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();
		$connection->setRollbackOnly();

		try {
			$connection->commit();
			self::fail('The commit should be refused');
		} catch (ConnectionException) {
		}

		self::assertFalse($connection->inTransaction());
		$connection->rollBack();
	}

	public function testRefusedNestedCommit(): void {
		$statements = [];
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->expects(self::once())
			->method('rollBack');
		$driverConnection->method('exec')
			->willReturnCallback(static function (string $sql) use (&$statements): int {
				$statements[] = $sql;
				return 0;
			});
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();
		$connection->beginTransaction();
		$connection->setRollbackOnly();

		try {
			$connection->commit();
			self::fail('The commit should be refused');
		} catch (ConnectionException) {
		}

		self::assertSame(['SAVEPOINT DOCTRINE_2', 'ROLLBACK TO SAVEPOINT DOCTRINE_2'], $statements);
		self::assertSame(1, $connection->getTransactionNestingLevel());
		self::assertTrue($connection->isRollbackOnly());
		$connection->rollBack();
		self::assertFalse($connection->inTransaction());
	}

	public function testCommitAfterFailedNestedCommit(): void {
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->method('exec')
			->willReturnCallback(static fn (string $sql): int => $sql === 'RELEASE SAVEPOINT DOCTRINE_2' ? throw new \LogicException('The nested commit failed') : 0);
		$driverConnection->expects(self::never())
			->method('commit');
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();
		$connection->beginTransaction();
		try {
			$connection->commit();
			self::fail('The nested commit should fail');
		} catch (\LogicException) {
		}

		$this->expectExceptionObject(ConnectionException::commitFailedRollbackOnly());
		$connection->commit();
	}

	public function testRefusedCommitIfTheRollbackFails(): void {
		$rollBackException = new \LogicException('The rollback failed');
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->expects(self::once())
			->method('rollBack')
			->willThrowException($rollBackException);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())
			->method('warning')
			->with('Could not roll back the transaction.', ['exception' => $rollBackException]);
		$this->overwriteService(LoggerInterface::class, $logger);
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();
		$connection->setRollbackOnly();

		$this->expectExceptionObject(ConnectionException::commitFailedRollbackOnly());
		$connection->commit();
	}

	public function testRollBackAfterLostConnection(): void {
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->expects(self::never())
			->method('rollBack');
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();
		$connection->beginTransaction();

		$connection->close();

		self::assertFalse($connection->inTransaction());
		$connection->rollBack();
		$connection->rollBack();
	}

	public function testRollBackOfNewTransactionAfterFailedCommit(): void {
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->method('commit')
			->willThrowException(new \LogicException('The commit failed'));
		$driverConnection->expects(self::once())
			->method('rollBack');
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();
		try {
			$connection->commit();
			self::fail('The commit should fail');
		} catch (\LogicException) {
		}

		$connection->beginTransaction();
		$connection->rollBack();
	}

	public function testRollBackAfterFailedBegin(): void {
		$driverConnection = $this->createMock(DriverConnection::class);
		$driverConnection->method('beginTransaction')
			->willReturnOnConsecutiveCalls(true, self::throwException(new \LogicException('The begin failed')));
		$driverConnection->method('commit')
			->willThrowException(new \LogicException('The commit failed'));
		$driverConnection->expects(self::never())
			->method('rollBack');
		$connection = $this->createConnection($driverConnection);
		$connection->beginTransaction();
		foreach ([$connection->commit(...), $connection->beginTransaction(...)] as $failingCall) {
			try {
				$failingCall();
				self::fail('The call should fail');
			} catch (\LogicException) {
			}
		}

		self::assertFalse($connection->inTransaction());
		$connection->rollBack();
	}

	public static function dataRollBackWithoutTransaction(): array {
		return [
			'after a commit' => ['before' => static function (Connection $connection): void {
				$connection->beginTransaction();
				$connection->commit();
			}],
			'after a commit without transaction' => ['before' => static function (Connection $connection): void {
				try {
					$connection->commit();
				} catch (ConnectionException) {
				}
			}],
			'after closing the connection' => ['before' => static function (Connection $connection): void {
				$connection->close();
			}],
		];
	}

	/** @param \Closure(Connection): void $before */
	#[DataProvider('dataRollBackWithoutTransaction')]
	public function testRollBackWithoutTransaction(\Closure $before): void {
		$connection = $this->createConnection($this->createMock(DriverConnection::class));
		$before($connection);

		$this->expectException(ConnectionException::class);
		$connection->rollBack();
	}

	private function createConnection(DriverConnection $driverConnection): Connection {
		$connection = $this->getMockBuilder(Connection::class)
			->onlyMethods(['connectTo'])
			->setConstructorArgs([
				[
					'adapter' => Adapter::class,
					'platform' => new MySQLPlatform(),
					'tablePrefix' => 'nctest',
					'primary' => [],
					'replica' => [[]],
				],
				$this->createMock(Driver::class),
				new Configuration(),
			])
			->getMock();
		$connection->method('connectTo')
			->willReturn($driverConnection);

		return $connection;
	}

	/**
	 * Make the connectivity check timer stale, but by less than the check
	 * interval: the probe must not fire, so only actual query activity can
	 * refresh the timer.
	 */
	private function backdateLastConnectionCheck(Connection $connection): \ReflectionProperty {
		$property = new \ReflectionProperty(Connection::class, 'lastConnectionCheck');
		$property->setValue($connection, ['primary' => time() - 20, 'replica' => time() - 20]);

		return $property;
	}

}
