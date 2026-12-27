<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB;

use OC\DB\Connection;
use OC\DB\ConnectionFactory;
use OC\SystemConfig;
use OCP\IDBConnection;
use OCP\Server;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class MySQLSessionTest extends TestCase {
	private ?Connection $connection = null;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		if (Server::get(IDBConnection::class)->getDatabaseProvider() !== IDBConnection::PLATFORM_MYSQL) {
			$this->markTestSkipped('This test only works with MySQL/MariaDB');
		}
	}

	#[\Override]
	protected function tearDown(): void {
		$this->connection?->close();
		parent::tearDown();
	}

	/**
	 * The init command stands in for a server with different global defaults.
	 */
	private function connect(string $initCommand, bool $withReplica = false): Connection {
		$initCommandOption = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_INIT_COMMAND : \PDO::MYSQL_ATTR_INIT_COMMAND;
		$params = Server::get(ConnectionFactory::class)->createConnectionParams();
		unset($params['primary'], $params['replica']);
		$params['driverOptions'][$initCommandOption] = $initCommand;

		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')
			->willReturnCallback(static fn (string $key, mixed $default = ''): mixed => $key === 'dbreplica' && $withReplica
				// The replica is only used if its parameters differ from the primary
				? [array_merge($params, ['is_replica' => true])]
				: $default);

		return $this->connection = (new ConnectionFactory($config))->getConnection('mysql', $params);
	}

	private function getSession(Connection $connection): array {
		$isolation = $connection->executeQuery("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")->fetchAllKeyValue();
		$session = $connection->executeQuery('SELECT @@SESSION.time_zone, @@SESSION.autocommit')->fetchNumeric();
		return [$session[0], (int)$session[1], array_values(array_unique($isolation))];
	}

	public function testSessionDoesNotDependOnServerDefaults(): void {
		$connection = $this->connect("SET time_zone = '-05:00', autocommit = 0");

		$this->assertSame(['+00:00', 1, ['READ-COMMITTED']], $this->getSession($connection));
	}

	public function testReplicaSessionDoesNotDependOnServerDefaults(): void {
		$connection = $this->connect("SET time_zone = '-05:00', autocommit = 0", withReplica: true);

		[$timeZone, $autocommit] = $this->getSession($connection);
		$this->assertFalse($connection->isConnectedToPrimary());
		$this->assertSame('+00:00', $timeZone);
		$this->assertSame(1, $autocommit);

		$this->assertTrue($connection->ensureConnectedToPrimary());
		$connection->beginTransaction();
		$this->assertSame(['+00:00', 1, ['READ-COMMITTED']], $this->getSession($connection));
		$connection->rollBack();
	}
}
