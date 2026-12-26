<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Repair;

use OC\DB\ConnectionAdapter;
use OC\Repair\Collation;
use OC\User\Directory\DirectoryEntryRepository;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TestCollationRepair extends Collation {
	/**
	 * @return string[]
	 */
	#[\Override]
	public function getAllNonUTF8BinTables(IDBConnection $connection): array {
		return parent::getAllNonUTF8BinTables($connection);
	}
}

/**
 * Tests for the converting of MySQL tables to InnoDB engine
 *
 * @see \OC\Repair\RepairMimeTypes
 */
#[Group('DB')]
class RepairCollationTest extends TestCase {

	private TestCollationRepair $repair;
	private ConnectionAdapter $connection;
	private string $tableName;
	private IConfig $config;

	private LoggerInterface&MockObject $logger;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(ConnectionAdapter::class);
		if ($this->connection->getDatabaseProvider() !== IDBConnection::PLATFORM_MYSQL) {
			$this->markTestSkipped('Test only relevant on MySql');
		}

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->config = Server::get(IConfig::class);
		$dbPrefix = $this->config->getSystemValueString('dbtableprefix');
		$this->tableName = $this->getUniqueID($dbPrefix . '_collation_test');
		$this->connection->prepare("CREATE TABLE $this->tableName(text VARCHAR(16)) COLLATE utf8_unicode_ci")->execute();

		$this->repair = new TestCollationRepair($this->config, $this->logger, $this->connection, false);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->connection = Server::get(ConnectionAdapter::class);
		if ($this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL) {
			// tear down only needed on MySQL
			$this->connection->getInner()->createSchemaManager()->dropTable($this->tableName);
		}
		parent::tearDown();
	}

	public function testCollationConvert(): void {
		$tables = $this->repair->getAllNonUTF8BinTables($this->connection);
		$this->assertGreaterThanOrEqual(1, count($tables));

		$outputMock = $this->getMockBuilder(IOutput::class)
			->disableOriginalConstructor()
			->getMock();

		$this->repair->run($outputMock);

		$tables = $this->repair->getAllNonUTF8BinTables($this->connection);
		$this->assertCount(0, $tables);
	}

	public function testKeepsUserDirectoryLoginCollation(): void {
		$table = $this->config->getSystemValueString('dbtableprefix', 'oc_') . 'user_directory';
		// A single column off the binary collation makes the repair convert the whole table
		$this->connection->executeStatement("ALTER TABLE `$table` MODIFY `display_name` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");

		$this->repair->run($this->createMock(IOutput::class));

		$collation = DirectoryEntryRepository::getLoginCollation($this->connection);
		$result = $this->connection->executeQuery(
			'SELECT COLUMN_NAME, COLLATION_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?) ORDER BY COLUMN_NAME',
			[$this->config->getSystemValueString('dbname'), $table, 'display_name', 'name', 'uid_ci'],
		);
		$collations = array_column($result->fetchAllNumeric(), 1, 0);
		$result->closeCursor();
		$this->assertSame($collation, $collations['name']);
		$this->assertSame($collation, $collations['uid_ci']);
		$this->assertStringEndsWith('_bin', $collations['display_name']);
		$this->assertNotContains($table, $this->repair->getAllNonUTF8BinTables($this->connection));
	}
}
