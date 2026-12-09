<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use NCU\User\Directory\IDirectoryEntry;
use OC\Core\Migrations\Version36000Date20261208120000;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OC\User\Directory\UserDirectory;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use OCP\Snowflake\ISnowflakeDecoder;
use OCP\Snowflake\ISnowflakeGenerator;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * Copies a legacy oc_users table into the user directory
 */
#[Group('DB')]
final class Version36000Date20261208120000Test extends TestCase {
	private IDBConnection $connection;

	private UserDirectory $directory;

	private IUserConfig $userConfig;

	private string $prefix;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
		$this->directory = Server::get(UserDirectory::class);
		$this->userConfig = Server::get(IUserConfig::class);
		$this->prefix = $this->getUniqueID('mig_');

		$schema = new SchemaWrapper(Server::get(Connection::class));
		$table = $schema->createTable('users');
		$table->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
		$table->addColumn('uid_lower', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
		$table->addColumn('displayname', Types::STRING, ['notnull' => false, 'length' => 64]);
		// Oracle stores the empty password as null
		$table->addColumn('password', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => '']);
		$table->setPrimaryKey(['uid']);
		Server::get(Connection::class)->migrateToSchema($schema->getWrappedSchema());
	}

	#[\Override]
	protected function tearDown(): void {
		$this->connection->dropTable('users');
		foreach ($this->directory->search('database', $this->prefix) as $entry) {
			$this->directory->unassign('database', $entry);
		}
		parent::tearDown();
	}

	private function insertUser(string $uid, ?string $displayName = null, string $password = 'hash'): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('users')
			->values([
				'uid' => $qb->createNamedParameter($uid),
				'uid_lower' => $qb->createNamedParameter(mb_strtolower($uid)),
				'displayname' => $qb->createNamedParameter($displayName),
				'password' => $qb->createNamedParameter($password),
			])
			->executeStatement();
	}

	private function runMigration(): void {
		Server::get(Version36000Date20261208120000::class)
			->postSchemaChange($this->createMock(IOutput::class), fn (): SchemaWrapper => new SchemaWrapper(Server::get(Connection::class)), []);
	}

	public function testCopiesUsers(): void {
		$alice = $this->prefix . '_Alice';
		$bob = $this->prefix . '_bob';
		$this->insertUser($alice, 'Alice Doe', 'hash-alice');
		$this->insertUser($bob, password: '');
		$this->userConfig->setValueString($alice, 'settings', 'email', ' Alice@Example.com ');

		try {
			$this->runMigration();
		} finally {
			$this->userConfig->deleteUserConfig($alice, 'settings', 'email');
		}

		$entry = $this->directory->getByExternalId('database', $alice);
		$this->assertNotNull($entry);
		$this->assertSame(
			[$alice, $alice, 'Alice Doe', 'alice@example.com', 'hash-alice'],
			[$entry->getUid(), $entry->getLoginName(), $entry->getDisplayName(), $entry->email, $entry->getPasswordHash()],
		);
		$this->assertSame($alice, $this->directory->getByUid(mb_strtoupper($alice))?->getUid());
		$this->assertSame($alice, $this->directory->getByLoginName(mb_strtoupper($alice))?->getUid());

		$entry = $this->directory->getByUid($bob);
		$this->assertNotNull($entry);
		$this->assertSame([null, null, null], [$entry->getDisplayName(), $entry->email, $entry->getPasswordHash()]);
	}

	public function testGivesUsersDistinctIdsOfThePast(): void {
		for ($i = 0; $i < 5; $i++) {
			$this->insertUser($this->prefix . '_' . $i);
		}
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->min('id'))->from('user_directory');
		$smallestId = (int)$qb->executeQuery()->fetchOne() ?: (int)Server::get(ISnowflakeGenerator::class)->nextId();

		$this->runMigration();

		$ids = array_map(static fn (IDirectoryEntry $entry): int => (int)$entry->getId(), $this->directory->search('database', $this->prefix));
		$this->assertCount(5, array_unique($ids));
		$this->assertLessThan((int)Server::get(ISnowflakeGenerator::class)->nextId(), max(0, ...$ids));
		$decoder = Server::get(ISnowflakeDecoder::class);
		$this->assertEqualsWithDelta(
			$decoder->decode((string)$smallestId)->getCreatedAt()->getTimestamp(),
			$decoder->decode((string)min(PHP_INT_MAX, ...$ids))->getCreatedAt()->getTimestamp(),
			60,
		);
	}

	public function testSkipsEmptyUid(): void {
		if ($this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_ORACLE) {
			$this->markTestSkipped('Oracle can not store an empty user id');
		}
		$this->insertUser('');
		$this->insertUser($this->prefix . '_user');

		$this->runMigration();

		$this->assertNull($this->directory->getByExternalId('database', ''));
		$this->assertNotNull($this->directory->getByUid($this->prefix . '_user'));
	}

	public function testCopiesNobodyWhenUidsOnlyDifferByCase(): void {
		$this->insertUser($this->prefix . '_Dup');
		$this->insertUser($this->prefix . '_dup');
		$this->insertUser($this->prefix . '_other');

		try {
			$this->runMigration();
			$this->fail('Users only differing by case were copied');
		} catch (Exception $exception) {
			$this->assertSame(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, $exception->getReason());
		}
		$this->assertNull($this->directory->getByUid($this->prefix . '_other'));
	}

	public function testRerunContinuesInterruptedCopy(): void {
		$this->insertUser($this->prefix . '_first');
		$this->runMigration();
		$this->insertUser($this->prefix . '_other', 'Other');
		$this->runMigration();

		$this->assertNotNull($this->directory->getByUid($this->prefix . '_first'));
		$this->assertSame('Other', $this->directory->getByUid($this->prefix . '_other')?->getDisplayName());
	}
}
