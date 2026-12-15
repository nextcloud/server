<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use OC\DB\Adapter;
use OC\DB\AdapterMySQL;
use OC\DB\AdapterOCI8;
use OC\DB\AdapterPgSql;
use OC\DB\AdapterSqlite;
use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\Exceptions\DbalException;
use OC\DB\QueryBuilder\Sharded\AutoIncrementHandler;
use OC\DB\QueryBuilder\Sharded\InvalidShardedQueryException;
use OC\DB\QueryBuilder\Sharded\ShardConnectionManager;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class ConnectionTest extends TestCase {

	public static function insertIgnoreConflictPlatforms(): array {
		return [
			'mysql' => [AdapterMySQL::class, new MySQLPlatform(), 'INSERT IGNORE', ''],
			'postgres' => [AdapterPgSql::class, new PostgreSQLPlatform(), 'INSERT INTO', ' ON CONFLICT DO NOTHING'],
			'sqlite' => [AdapterSqlite::class, new SqlitePlatform(), 'INSERT INTO', ' ON CONFLICT DO NOTHING'],
			'oracle' => [AdapterOCI8::class, new OraclePlatform(), 'INSERT INTO', ''],
		];
	}

	#[DataProvider('insertIgnoreConflictPlatforms')]
	public function testInsertIgnoreConflictRoutesHintedCompanionInsert(
		string $adapter,
		AbstractPlatform $platform,
		string $sqlStart,
		string $sqlEnd,
	): void {
		$shard = $this->createMock(IDBConnection::class);
		$shard->expects(self::exactly(2))
			->method('executeStatement')
			->willReturnCallback(function (string $sql, array $params) use ($sqlStart, $sqlEnd): int {
				self::assertStringStartsWith($sqlStart, $sql);
				if ($sqlEnd !== '') {
					self::assertStringEndsWith($sqlEnd, $sql);
				}
				self::assertStringContainsString('filecache_extended', $sql);
				self::assertStringNotContainsString('storage', $sql);
				self::assertSame([42, 'value'], array_values($params));
				static $calls = 0;
				return $calls++ === 0 ? 1 : 0;
			});

		$manager = $this->createMock(ShardConnectionManager::class);
		$manager->expects(self::exactly(2))
			->method('getConnection')
			->with(self::anything(), 1)
			->willReturn($shard);
		$connection = $this->newShardedConnection($adapter, $platform, $manager);

		$values = ['fileid' => 42, 'creation_time' => 'value'];
		self::assertSame(1, $connection->insertIgnoreConflict('filecache_extended', $values, ['storage' => 3]));
		self::assertSame(0, $connection->insertIgnoreConflict('filecache_extended', $values, ['storage' => 3]));
	}

	public function testInsertIgnoreConflictRequiresShardKey(): void {
		$manager = $this->createMock(ShardConnectionManager::class);
		$manager->expects(self::never())->method('getConnection');
		$connection = $this->newShardedConnection(AdapterSqlite::class, new SqlitePlatform(), $manager);

		$this->expectException(InvalidShardedQueryException::class);
		$connection->insertIgnoreConflict('filecache_extended', ['fileid' => 42]);
	}

	public function testInsertIgnoreConflictGenericAdapterOnlySuppressesUniqueConstraintErrors(): void {
		$duplicate = DbalException::wrap($this->createMock(UniqueConstraintViolationException::class));
		$otherError = DbalException::wrap($this->createMock(NotNullConstraintViolationException::class));
		$shard = $this->createMock(IDBConnection::class);
		$shard->expects(self::exactly(2))
			->method('executeStatement')
			->willReturnCallback(function () use ($duplicate, $otherError): never {
				static $calls = 0;
				throw $calls++ === 0 ? $duplicate : $otherError;
			});
		$manager = $this->createMock(ShardConnectionManager::class);
		$manager->expects(self::exactly(2))->method('getConnection')->with(self::anything(), 1)->willReturn($shard);
		$connection = $this->newShardedConnection(AdapterOCI8::class, new OraclePlatform(), $manager);
		$values = ['fileid' => 42];

		self::assertSame(0, $connection->insertIgnoreConflict('filecache_extended', $values, ['storage' => 3]));
		$this->expectExceptionObject($otherError);
		$connection->insertIgnoreConflict('filecache_extended', $values, ['storage' => 3]);
	}

	public function testInsertIgnoreConflictRoutesInsertedShardKeyAndGeneratesId(): void {
		$shard = $this->createMock(IDBConnection::class);
		$shard->expects(self::once())
			->method('executeStatement')
			->willReturnCallback(function (string $sql, array $params): int {
				self::assertStringContainsString('filecache', $sql);
				self::assertStringEndsWith(' ON CONFLICT DO NOTHING', $sql);
				self::assertSame([3, 'path', 123], array_values($params));
				return 1;
			});
		$manager = $this->createMock(ShardConnectionManager::class);
		$manager->expects(self::once())->method('getConnection')->with(self::anything(), 1)->willReturn($shard);
		$autoIncrement = $this->createMock(AutoIncrementHandler::class);
		$autoIncrement->expects(self::once())->method('getNextPrimaryKey')->with(self::anything(), 1)->willReturn(123);
		$connection = $this->newShardedConnection(AdapterSqlite::class, new SqlitePlatform(), $manager, $autoIncrement);

		self::assertSame(1, $connection->insertIgnoreConflict('filecache', ['storage' => 3, 'path' => 'path']));
	}

	private function newShardedConnection(
		string $adapter,
		AbstractPlatform $platform,
		ShardConnectionManager $manager,
		?AutoIncrementHandler $autoIncrement = null,
	): IDBConnection {
		$inner = new Connection([
			'adapter' => $adapter,
			'platform' => $platform,
			'tablePrefix' => 'oc_',
			'primary' => [],
			'replica' => [[]],
			'sharding' => ['filecache' => ['shards' => [[], []]]],
			'shard_connection_manager' => $manager,
			'auto_increment_handler' => $autoIncrement ?? $this->createMock(AutoIncrementHandler::class),
		], $this->createMock(Driver::class));
		return new ConnectionAdapter($inner);
	}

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
