<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use NCU\User\Directory\ImportResult;
use NCU\User\Directory\IUserDirectory;
use OC\Core\Migrations\Version36000Date20261208120000;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OC\Repair\Events\RepairWarningEvent;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * Copies a legacy oc_users table into the user directory
 */
#[Group('DB')]
final class Version36000Date20261208120000Test extends TestCase {
	private IDBConnection $connection;

	private string $prefix;

	/** @var list<string> */
	private array $uids = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
		$this->prefix = $this->getUniqueID('mig_');

		$schema = new SchemaWrapper(Server::get(Connection::class));
		$table = $schema->createTable('users');
		$table->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
		$table->addColumn('displayname', Types::STRING, ['notnull' => false, 'length' => 64]);
		// Oracle stores the empty password as null
		$table->addColumn('password', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => '']);
		$table->setPrimaryKey(['uid']);
		Server::get(Connection::class)->migrateToSchema($schema->getWrappedSchema());
	}

	#[\Override]
	protected function tearDown(): void {
		$this->connection->dropTable('users');
		$directory = Server::get(IUserDirectory::class);
		foreach ($this->uids as $uid) {
			$this->deletePreferences($uid);
			$entry = $directory->getByLegacyUid($uid);
			if ($entry !== null) {
				$directory->unassign($entry->getBackendId(), $entry);
			}
		}
		parent::tearDown();
	}

	private function insertUser(string $uid, ?string $displayName, string $password): bool {
		$this->uids[] = $uid;
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('users')
			->values([
				'uid' => $qb->createNamedParameter($uid),
				'displayname' => $qb->createNamedParameter($displayName),
				'password' => $qb->createNamedParameter($password),
			]);
		try {
			$qb->executeStatement();
			return true;
		} catch (Exception $exception) {
			if ($exception->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $exception;
			}
			// The database compares the primary key case-insensitively
			return false;
		}
	}

	private function deleteUser(string $uid): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('users')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->executeStatement();
	}

	/**
	 * The users in the order the migration copies them, which depends on the collation
	 *
	 * @return array{0: string, 1: string, 2?: string}
	 */
	private function inCopyOrder(string $first, string $second, string ...$more): array {
		$uids = [$first, $second, ...$more];
		$qb = $this->connection->getQueryBuilder();
		$qb->select('uid')
			->from('users')
			->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('uid', 'ASC');
		$result = $qb->executeQuery();
		$ordered = array_map(strval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		$this->assertCount(count($uids), $ordered);
		$first = $ordered[0] ?? $this->fail('Users missing');
		$second = $ordered[1] ?? $this->fail('Users missing');
		return isset($ordered[2]) ? [$first, $second, $ordered[2]] : [$first, $second];
	}

	private function insertPreference(string $uid, string $app, string $key, string $value): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('preferences')
			->values([
				'userid' => $qb->createNamedParameter($uid),
				'appid' => $qb->createNamedParameter($app),
				'configkey' => $qb->createNamedParameter($key),
				'configvalue' => $qb->createNamedParameter($value),
			])
			->executeStatement();
	}

	private function deletePreferences(string $uid): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('preferences')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($uid)))
			->executeStatement();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function getRow(string $uid): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('*')
			->from('user_directory')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		$this->assertIsArray($row);
		return $row;
	}

	private function runMigration(IOutput $output, IEventDispatcher $eventDispatcher): void {
		$migration = new Version36000Date20261208120000(
			Server::get(IUserDirectory::class),
			$this->connection,
			$eventDispatcher,
		);
		$migration->postSchemaChange($output, fn (): SchemaWrapper => new SchemaWrapper(Server::get(Connection::class)), []);
	}

	public function testCopiesUsers(): void {
		$alice = $this->prefix . '_Alice';
		$bob = $this->prefix . '_bob';
		$this->insertUser($alice, 'Alice Doe', 'hash-alice');
		$this->insertUser($bob, null, '');
		$this->insertPreference($alice, 'settings', 'email', ' Alice@Example.com ');

		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->never())->method('dispatchTyped');
		$this->runMigration($this->createMock(IOutput::class), $eventDispatcher);

		$row = $this->getRow($alice);
		$this->assertSame(mb_strtolower($alice), $row['uid_lower']);
		$this->assertSame($alice, $row['identifier']);
		$this->assertSame(mb_strtolower($alice), $row['identifier_lower']);
		$this->assertSame('database', $row['backend']);
		$this->assertSame($alice, $row['external_id']);
		$this->assertSame('Alice Doe', $row['display_name']);
		$this->assertSame('alice@example.com', $row['email']);
		$this->assertSame('hash-alice', $row['password']);

		$row = $this->getRow($bob);
		$this->assertNull($row['display_name']);
		$this->assertNull($row['email']);
		$this->assertNull($row['password']);
	}

	public function testSuffixesIdentifierOfUidsOnlyDifferingByCase(): void {
		$taken = $this->prefix . '_DUP_1';
		$this->insertUser($this->prefix . '_Dup', null, 'hash');
		if (!$this->insertUser($this->prefix . '_dup', null, 'hash')) {
			$this->markTestSkipped('The database does not allow user ids that only differ by case');
		}
		$this->insertUser($taken, null, 'hash');
		[$first, $second] = $this->inCopyOrder($this->prefix . '_Dup', $this->prefix . '_dup');

		$output = $this->createMock(IOutput::class);
		$warning = 'User "' . $second . '" only differs by case from another user and now logs in as "' . $second . '_2"';
		$output->expects($this->once())->method('warning')->with($warning);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->once())->method('dispatchTyped')
			->with($this->callback(fn (RepairWarningEvent $event): bool => $event->getMessage() === $warning));
		$this->runMigration($output, $eventDispatcher);

		$this->assertSame($first, $this->getRow($first)['identifier']);
		$this->assertSame($taken, $this->getRow($taken)['identifier']);
		$this->assertSame($second . '_2', $this->getRow($second)['identifier']);
		$this->assertSame(mb_strtolower($second), $this->getRow($second)['uid_lower']);

		$directory = Server::get(IUserDirectory::class);
		$this->assertSame($first, $directory->getByLegacyUid($first)?->getLegacyUid());
		$this->assertSame($second, $directory->getByLegacyUid($second)?->getLegacyUid());
		$this->assertSame($second, $directory->getByIdentifier($second . '_2')?->getLegacyUid());
		$this->assertSame($first, $directory->getByIdentifier($second)?->getLegacyUid());
	}

	public function testRerunContinuesInterruptedCopy(): void {
		$this->insertUser($this->prefix . '_Dup', null, 'hash');
		if (!$this->insertUser($this->prefix . '_dUp', null, 'hash')) {
			$this->markTestSkipped('The database does not allow user ids that only differ by case');
		}
		$this->insertUser($this->prefix . '_dup', null, 'hash');
		$ordered = $this->inCopyOrder($this->prefix . '_Dup', $this->prefix . '_dUp', $this->prefix . '_dup');
		[$first, $second] = $ordered;
		$third = $ordered[2] ?? $this->fail('Three users expected');
		$this->deleteUser($third);
		$this->runMigration($this->createMock(IOutput::class), $this->createMock(IEventDispatcher::class));

		// Users sorted after the ones copied so far, as if the first run had stopped there
		$other = $this->prefix . '_other';
		$this->insertUser($third, null, 'hash');
		$this->insertUser($other, 'Other', 'hash');
		$this->runMigration($this->createMock(IOutput::class), $this->createMock(IEventDispatcher::class));

		$this->assertSame($first, $this->getRow($first)['identifier']);
		$this->assertSame($second . '_1', $this->getRow($second)['identifier']);
		$this->assertSame($third . '_2', $this->getRow($third)['identifier']);
		$this->assertSame('Other', $this->getRow($other)['display_name']);
	}

	public function testRenamedUserDoesNotTakeUidOfLaterUser(): void {
		$this->insertUser($this->prefix . '_Dup', null, 'hash');
		if (!$this->insertUser($this->prefix . '_dup', null, 'hash')) {
			$this->markTestSkipped('The database does not allow user ids that only differ by case');
		}
		[, $second] = $this->inCopyOrder($this->prefix . '_Dup', $this->prefix . '_dup');
		$later = $second . '_1';
		$this->insertUser($later, null, 'hash');

		$this->runMigration($this->createMock(IOutput::class), $this->createMock(IEventDispatcher::class));

		$this->assertSame($later, $this->getRow($later)['identifier']);
		$this->assertSame($second . '_2', $this->getRow($second)['identifier']);
	}

	public function testDefersUidsOnlyDifferingByNonAsciiCase(): void {
		$this->insertUser($this->prefix . '_Ä', null, 'hash');
		if (!$this->insertUser($this->prefix . '_ä', null, 'hash')) {
			$this->markTestSkipped('The database does not allow user ids that only differ by case');
		}
		[, $second] = $this->inCopyOrder($this->prefix . '_Ä', $this->prefix . '_ä');
		$later = $second . '_1';
		$this->insertUser($later, null, 'hash');

		$this->runMigration($this->createMock(IOutput::class), $this->createMock(IEventDispatcher::class));

		$this->assertSame($later, $this->getRow($later)['identifier']);
		$this->assertSame($second . '_2', $this->getRow($second)['identifier']);
	}

	public function testFailsWhenUsersAreNotCopied(): void {
		$uid = $this->prefix . '_user';
		$this->insertUser($uid, null, 'hash');
		$directory = $this->createMock(IUserDirectory::class);
		$directory->method('import')->willReturn(new ImportResult([], [], []));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('1 users could not be copied to the user directory');
		(new Version36000Date20261208120000($directory, $this->connection, $this->createMock(IEventDispatcher::class)))
			->postSchemaChange($this->createMock(IOutput::class), fn (): SchemaWrapper => new SchemaWrapper(Server::get(Connection::class)), []);
	}
}
