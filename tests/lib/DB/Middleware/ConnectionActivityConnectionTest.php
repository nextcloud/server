<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB\Middleware;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\PDO\Connection as PDOConnection;
use Doctrine\DBAL\Driver\SQLite3\Connection as SQLite3Connection;
use OC\DB\Middleware\ConnectionActivityConnection;
use OC\DB\Middleware\ConnectionActivityNotifier;
use OC\DB\Middleware\SqliteImmediateTransactionConnection;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Test\TestCase;

final class ConnectionActivityConnectionTest extends TestCase {
	#[RequiresPhpExtension('pdo_sqlite')]
	public function testGetWrappedConnection(): void {
		$pdo = new \PDO('sqlite::memory:');
		$connection = new SqliteImmediateTransactionConnection(new PDOConnection($pdo));

		$activityConnection = new ConnectionActivityConnection($connection, new ConnectionActivityNotifier());

		$this->assertSame($pdo, $activityConnection->getWrappedConnection());
	}

	#[RequiresPhpExtension('sqlite3')]
	public function testGetWrappedConnectionWithoutPdo(): void {
		$connection = new SQLite3Connection(new \SQLite3(':memory:'));
		$activityConnection = new ConnectionActivityConnection($connection, new ConnectionActivityNotifier());

		$this->expectException(\LogicException::class);
		$activityConnection->getWrappedConnection();
	}

	public function testGetWrappedConnectionWithoutNativeConnection(): void {
		$activityConnection = new ConnectionActivityConnection($this->createMock(Connection::class), new ConnectionActivityNotifier());

		$this->expectException(\LogicException::class);
		$activityConnection->getWrappedConnection();
	}
}
