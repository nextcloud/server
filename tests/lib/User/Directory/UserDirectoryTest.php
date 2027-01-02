<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User\Directory;

use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OC\User\Directory\DirectoryEntry;
use OC\User\Directory\DirectoryEntryRepository;
use OC\User\Directory\UserDirectory;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Snowflake\ISnowflakeGenerator;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
final class UserDirectoryTest extends TestCase {
	private const string BACKEND = 'test_backend';

	private const string OTHER_BACKEND = 'test_other_backend';

	private const string SOURCE_TABLE = 'user_dir_test_source';

	private UserDirectory $directory;

	#[\Override]
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$connection = Server::get(Connection::class);
		$schema = new SchemaWrapper($connection);
		$table = $schema->createTable(self::SOURCE_TABLE);
		$table->addColumn('uid', Types::STRING, ['length' => 64]);
		foreach (['external_id', 'external_ref', 'external_ref_hash', 'display_name', 'home', 'password'] as $column) {
			$table->addColumn($column, Types::STRING, ['notnull' => false, 'length' => 255]);
		}
		$table->setPrimaryKey(['uid']);
		$connection->migrateToSchema($schema->getWrappedSchema());
	}

	#[\Override]
	public static function tearDownAfterClass(): void {
		Server::get(IDBConnection::class)->dropTable(self::SOURCE_TABLE);
		parent::tearDownAfterClass();
	}

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->directory = $this->newDirectory();
		$this->cleanUp();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->cleanUp();
		parent::tearDown();
	}

	/**
	 * @param array<string, string> $user
	 */
	private function insertSource(array $user): void {
		if (isset($user['external_ref'])) {
			$user['external_ref_hash'] = hash('sha256', $user['external_ref']);
		}
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert(self::SOURCE_TABLE)
			->values(array_map($qb->createNamedParameter(...), $user))
			->executeStatement();
	}

	private function getSource(): IQueryBuilder {
		return Server::get(IDBConnection::class)->getQueryBuilder()->from(self::SOURCE_TABLE);
	}

	private function import(): int {
		return $this->directory->importFrom(self::BACKEND, $this->getSource(), 'uid', 'external_id', 'display_name', 'home', 'password', 'external_ref', 'external_ref_hash');
	}

	/**
	 * @return array<array-key, ?string> user id of the holder by user id
	 */
	private function getUnassigned(): array {
		return array_map(
			static fn (?IDirectoryEntry $holder): ?string => $holder?->getUid(),
			iterator_to_array($this->directory->getUnassigned(self::BACKEND, $this->getSource(), 'uid')),
		);
	}

	private function newDirectory(): UserDirectory {
		return new UserDirectory(
			Server::get(DirectoryEntryRepository::class),
			Server::get(IUserConfig::class),
			Server::get(ISnowflakeGenerator::class),
		);
	}

	private function cleanUp(): void {
		Server::get(IDBConnection::class)->getQueryBuilder()->delete(self::SOURCE_TABLE)->executeStatement();
		$directory = $this->newDirectory();
		foreach ([self::BACKEND, self::OTHER_BACKEND] as $backend) {
			$directory->unassignAll($backend);
		}
	}

	public function testAssignAndLookup(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'Alice', 'Alice Doe');

		$this->assertSame('Alice', $entry->getUid());
		$this->assertSame(self::BACKEND, $entry->getBackendId());
		$this->assertSame('ext-1', $entry->getExternalId());
		$this->assertSame('Alice', $entry->getLoginName());
		$this->assertSame('Alice Doe', $entry->getDisplayName());

		$directory = $this->newDirectory();
		$this->assertSame($entry->getId(), $directory->getByUid('alice')?->getId());
		$this->assertSame('Alice', $directory->getByUid('ALICE')?->getUid());
		$this->assertSame($entry->getId(), $directory->getByExternalId(self::BACKEND, 'ext-1')?->getId());
		$this->assertNull($directory->getByExternalId(self::OTHER_BACKEND, 'ext-1'));
		$this->assertNull($directory->getByUid('bob'));
		$this->assertNull($directory->getByUid(''));
		$this->assertSame($entry->getId(), $directory->getByLoginName('aLiCe')?->getId());
	}

	public function testCachedMissDoesNotHideAssignedUser(): void {
		$this->assertNull($this->directory->getByUid('ALICE'));
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertSame($entry->getId(), $this->directory->getByUid('ALICE')?->getId());

		$this->directory->unassign(self::BACKEND, $entry);
		$this->assertNull($this->directory->getByUid('ALICE'));
	}

	public function testNameCanDifferFromUid(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$directory = $this->newDirectory();
		$this->assertSame($entry->getId(), $directory->getByLoginName('Ally')?->getId());
		$this->assertNull($directory->getByLoginName('alice'));
		$this->assertNull($directory->getByUid('ally'));
	}

	public function testSetName(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setLoginName(self::BACKEND, $entry, 'ally');

		$this->assertNull($this->directory->getByLoginName('alice'));
		$this->assertSame('alice', $this->directory->getByLoginName('ally')?->getUid());
		$directory = $this->newDirectory();
		$this->assertNull($directory->getByLoginName('alice'));
		$this->assertSame('ally', $directory->getByUid('alice')?->getLoginName());

		$this->directory->setLoginName(self::BACKEND, $entry, 'ALICE');
		$this->assertSame('ALICE', $this->newDirectory()->getByUid('alice')?->getLoginName());
	}

	public function testNameCannotTakeAnotherUsersUid(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$bob = $this->directory->assign(self::BACKEND, 'ext-2', 'bob');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->setLoginName(self::BACKEND, $bob, 'Alice');
	}

	public function testNameCannotTakeAnotherUsersName(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob', null, 'ALLY');
	}

	public function testUidCannotTakeAnotherUsersName(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'ally');
	}

	public function testLookupIgnoresCaseButNotAccents(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'Élise', null, 'Zoë');

		$directory = $this->newDirectory();
		$this->assertSame('ext-1', $directory->getByUid('éLISE')?->getExternalId());
		$this->assertSame('ext-1', $directory->getByLoginName('ZOË')?->getExternalId());
		$this->assertNull($directory->getByUid('elise'));
		$this->assertNull($directory->getByLoginName('zoe'));
	}

	public function testAssignTakenUidAcrossBackends(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'ALICE');
	}

	public function testAssignDoesNotRenameCaseOnlyDuplicates(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'carol');

		try {
			$this->directory->assign(self::BACKEND, 'ext-1', 'Carol');
			$this->fail('A user id differing only by case was assigned');
		} catch (AlreadyAssignedException) {
		}
		$this->assertNull($this->newDirectory()->getByExternalId(self::BACKEND, 'ext-1'));
	}

	public function testAssignWithPasswordHash(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', passwordHash: 'hash');

		$this->assertSame('hash', $entry->getPasswordHash());
		$this->assertSame('hash', $this->newDirectory()->getByUid('alice')?->getPasswordHash());
	}

	public function testAssignTakenExternalId(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::BACKEND, 'ext-1', 'bob');
	}

	public function testSameExternalIdInOtherBackend(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$entry = $this->directory->assign(self::OTHER_BACKEND, 'ext-1', 'bob');

		$this->assertSame('bob', $entry->getUid());
	}

	public function testExternalRef(): void {
		$dn = 'uid=alice,ou=people,dc=example,dc=com';
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, null, $dn);
		$this->assertSame($dn, $entry->getExternalRef());

		$directory = $this->newDirectory();
		$this->assertSame($entry->getId(), $directory->getByExternalRef(self::BACKEND, $dn)?->getId());
		$this->assertNull($directory->getByExternalRef(self::BACKEND, strtoupper($dn)));
		$this->assertNull($directory->getByExternalRef(self::OTHER_BACKEND, $dn));

		$moved = 'uid=alice,ou=staff,dc=example,dc=com';
		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, $entry->getExternalId(), $moved);
		$this->assertNull($this->newDirectory()->getByExternalRef(self::BACKEND, $dn));
		$this->assertSame('alice', $this->newDirectory()->getByExternalRef(self::BACKEND, $moved)?->getUid());

		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, $entry->getExternalId());
		$this->assertNull($this->newDirectory()->getByExternalRef(self::BACKEND, $moved));
		$this->assertNull($this->newDirectory()->getByUid('alice')?->getExternalRef());
	}

	public function testExternalRefIsUniquePerBackend(): void {
		$dn = 'uid=alice,dc=example,dc=com';
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, null, $dn);
		$bob = $this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'bob', null, null, $dn);
		$this->assertSame($dn, $bob->getExternalRef());

		$carol = $this->directory->assign(self::BACKEND, 'ext-3', 'carol');
		$this->expectException(AlreadyAssignedException::class);
		$this->directory->reassign(self::BACKEND, $carol, self::BACKEND, $carol->getExternalId(), $dn);
	}

	public function testAssignTakenExternalRef(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, null, 'uid=alice');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob', null, null, 'uid=alice');
	}

	public function testGetByExternalRefs(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, null, 'uid=alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob', null, null, 'uid=bob');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-3', 'carol', null, null, 'uid=carol');

		$entries = $this->newDirectory()->getByExternalRefs(self::BACKEND, ['uid=alice', 'uid=bob', 'uid=carol', 'uid=nobody', '']);

		$uids = array_map(static fn (IDirectoryEntry $entry): string => $entry->getUid(), $entries);
		ksort($uids);
		$this->assertSame(['uid=alice' => 'alice', 'uid=bob' => 'bob'], $uids);
	}

	public function testGetByExternalIds(): void {
		$alice = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$bob = $this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-3', 'carol');

		$directory = $this->newDirectory();
		$this->assertNull($directory->getByExternalId(self::BACKEND, 'missing'));
		$found = $directory->getByExternalIds(self::BACKEND, ['ext-1', 'ext-3', 'missing', 'ext-1']);
		ksort($found);
		$this->assertSame(['ext-1'], array_keys($found));
		$this->assertSame($alice->getId(), $found['ext-1']->getId());
		$this->assertSame($bob->getId(), $this->newDirectory()->getByExternalIds(self::BACKEND, ['ext-2'])['ext-2']->getId());
		$this->assertSame([], $directory->getByExternalIds(self::BACKEND, []));
	}

	public function testReassignWithinBackend(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', 'Alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->assertSame($entry->getId(), $this->directory->getByExternalId(self::BACKEND, 'ext-1')?->getId());

		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, 'ext-new', $entry->getExternalRef());
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-1'));
		$moved = $this->newDirectory()->getByExternalId(self::BACKEND, 'ext-new');
		$this->assertInstanceOf(IDirectoryEntry::class, $moved);
		$this->assertSame($entry->getId(), $moved->getId());
		$this->assertSame('alice', $moved->getUid());
		$this->assertSame('Alice', $moved->getDisplayName());

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, 'ext-2', $entry->getExternalRef());
	}

	public function testAssignWithHome(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', home: '/srv/homes/alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob', home: '');

		$directory = $this->newDirectory();
		$this->assertSame('/srv/homes/alice', $directory->getByUid('alice')?->getHome());
		$this->assertNull($directory->getByUid('bob')?->getHome());
	}

	public function testSearchWithoutEmail(): void {
		$userConfig = Server::get(IUserConfig::class);
		$userConfig->setValueString('alice', 'settings', 'email', 'wonderland@example.com');
		try {
			$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
			$this->assertSame(['alice'], array_map(fn (IDirectoryEntry $entry): string => $entry->getUid(), $this->directory->search(self::BACKEND, 'wonderland')));
			$this->assertSame([], $this->directory->search(self::BACKEND, 'wonderland', matchEmail: false));
			$this->assertCount(1, $this->directory->search(self::BACKEND, 'ali', matchEmail: false));
		} finally {
			$userConfig->deleteUserConfig('alice', 'settings', 'email');
		}
	}

	public function testReassign(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', 'Alice', 'ally', 'ref-1', '/srv/alice');
		$this->directory->assign(self::OTHER_BACKEND, 'taken-id', 'bob', externalRef: 'taken-ref');

		$moved = $this->directory->reassign(self::BACKEND, $entry, self::OTHER_BACKEND, 'ext-2', 'ref-2');
		$this->assertSame(self::OTHER_BACKEND, $moved->getBackendId());
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-1'));

		$directory = $this->newDirectory();
		$found = $directory->getByExternalId(self::OTHER_BACKEND, 'ext-2');
		$this->assertInstanceOf(IDirectoryEntry::class, $found);
		$this->assertSame($entry->getId(), $found->getId());
		$this->assertSame('alice', $found->getUid());
		$this->assertSame('ally', $found->getLoginName());
		$this->assertSame('ref-2', $found->getExternalRef());
		$this->assertSame($entry->getId(), $directory->getByExternalRef(self::OTHER_BACKEND, 'ref-2')?->getId());
		$this->assertNull($directory->getByExternalRef(self::BACKEND, 'ref-1'));
		$this->assertSame(0, $directory->count(self::BACKEND));
	}

	public function testReassignToTakenExternalId(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-1', 'bob');
		$this->expectException(AlreadyAssignedException::class);
		$this->directory->reassign(self::BACKEND, $entry, self::OTHER_BACKEND, 'ext-1');
	}

	public function testReassignToTakenExternalRef(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'bob', externalRef: 'ref');
		$this->expectException(AlreadyAssignedException::class);
		$this->directory->reassign(self::BACKEND, $entry, self::OTHER_BACKEND, 'ext-3', 'ref');
	}

	public function testGetByBackendAndCountWithPrefix(): void {
		$first = $this->directory->assign(self::BACKEND, 'keep-1', 'alice');
		$second = $this->directory->assign(self::BACKEND, 'gone_1', 'bob');
		$third = $this->directory->assign(self::BACKEND, 'gone_2', 'carol');
		$this->directory->assign(self::OTHER_BACKEND, 'gone_3', 'dave');

		$ids = fn (array $entries): array => array_map(fn (IDirectoryEntry $entry): string => $entry->getId(), $entries);
		$this->assertSame($ids([$first, $second, $third]), $ids($this->directory->getByBackend(self::BACKEND, 10)));
		$this->assertSame($ids([$second]), $ids($this->directory->getByBackend(self::BACKEND, 1, $first->getId())));
		$this->assertSame([], $this->directory->getByBackend(self::BACKEND, 10, $third->getId()));
		$this->assertSame($ids([$second, $third]), $ids($this->directory->getByBackend(self::BACKEND, 10, externalIdPrefix: 'gone_')));
		$this->assertSame($ids([$third]), $ids($this->directory->getByBackend(self::BACKEND, 10, $second->getId(), 'gone_')));
		$this->assertSame([], $this->directory->getByBackend(self::BACKEND, 10, externalIdPrefix: 'gone%'));
		$this->assertSame(2, $this->directory->count(self::BACKEND, 'gone_'));
		$this->assertSame(0, $this->directory->count(self::BACKEND, 'gone%'));
	}

	public function testImportFrom(): void {
		$this->insertSource(['uid' => 'Alice', 'external_id' => 'ext-1', 'display_name' => 'Alice Doe', 'home' => '/srv/alice', 'password' => 'hash', 'external_ref' => 'ref-1']);
		$this->insertSource(['uid' => '123', 'external_id' => '456']);
		$this->insertSource(['uid' => 'Ünal', 'external_id' => 'ext-3', 'display_name' => 'Ünal Ö']);
		$userConfig = Server::get(IUserConfig::class);
		$userConfig->setValueString('Alice', 'settings', 'email', 'Alice@Example.com');
		try {
			$this->assertSame(3, $this->import());
			$this->assertSame(0, $this->import());
		} finally {
			$userConfig->deleteUserConfig('Alice', 'settings', 'email');
		}

		$alice = $this->directory->getByUid('alice');
		$this->assertNotNull($alice);
		$this->assertSame(
			['Alice', 'Alice', 'ext-1', 'Alice Doe', '/srv/alice', 'hash', 'alice@example.com'],
			[$alice->getUid(), $alice->getLoginName(), $alice->getExternalId(), $alice->getDisplayName(), $alice->getHome(), $alice->getPasswordHash(), $alice->email],
		);
		$this->assertSame($alice->getId(), $this->directory->getByExternalRef(self::BACKEND, 'ref-1')?->getId());
		$numeric = $this->directory->getByLoginName('123');
		$this->assertSame('456', $numeric?->getExternalId());
		$this->assertNull($numeric?->getDisplayName());
		$this->assertNull($numeric?->getHome());
		$this->assertNull($numeric?->getPasswordHash());
		$this->assertSame('Ünal Ö', $this->directory->getByUid('ÜNAL')?->getDisplayName());
		$this->assertSame([], $this->getUnassigned());
	}

	public function testImportFromGivesDistinctIdsOfThePast(): void {
		$this->directory->assign(self::BACKEND, 'ext-first', 'first');
		for ($i = 0; $i < 5; $i++) {
			$this->insertSource(['uid' => 'user' . $i, 'external_id' => 'ext-' . $i]);
			$this->import();
		}

		$ids = array_map(static fn (IDirectoryEntry $entry): string => $entry->getId(), $this->directory->getByBackend(self::BACKEND, 10));
		$this->assertCount(6, array_unique($ids));
		$this->assertLessThan((int)Server::get(ISnowflakeGenerator::class)->nextId(), (int)max(0, ...$ids));
	}

	public function testImportFromSkipsTakenUsers(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'carol');
		$this->directory->assign(self::OTHER_BACKEND, 'other-2', 'dave');
		$this->directory->assign(self::OTHER_BACKEND, 'other-3', 'erin', loginName: 'login');
		$this->directory->assign(self::OTHER_BACKEND, 'other-4', 'über');
		$this->directory->assign(self::BACKEND, 'ext-taken', 'frank', externalRef: 'ref-taken');

		$this->insertSource(['uid' => 'carol', 'external_id' => 'ext-1']);
		$this->insertSource(['uid' => 'Dave', 'external_id' => 'ext-2']);
		$this->insertSource(['uid' => 'Login', 'external_id' => 'ext-3']);
		$this->insertSource(['uid' => 'Über', 'external_id' => 'ext-4']);
		$this->insertSource(['uid' => 'gina', 'external_id' => 'ext-taken']);
		$this->insertSource(['uid' => 'hugo', 'external_id' => 'ext-5', 'external_ref' => 'ref-taken']);
		$this->insertSource(['uid' => 'ines', 'external_id' => 'ext-6']);

		$this->assertSame(1, $this->import());
		$this->assertSame('ext-6', $this->directory->getByUid('ines')?->getExternalId());
		$unassigned = $this->getUnassigned();
		ksort($unassigned);
		$this->assertSame(['Dave' => 'dave', 'Login' => 'erin', 'carol' => 'carol', 'gina' => null, 'hugo' => null, 'Über' => 'über'], $unassigned);
	}

	public function testImportFromAddsOneOfConflictingUsers(): void {
		$this->insertSource(['uid' => 'KIM', 'external_id' => 'ext-1']);
		$this->insertSource(['uid' => 'kim', 'external_id' => 'ext-2']);
		$this->insertSource(['uid' => 'lena', 'external_id' => 'ext-3']);
		$this->insertSource(['uid' => 'mia', 'external_id' => 'ext-3']);
		$this->insertSource(['uid' => 'nora', 'external_id' => 'ext-4', 'external_ref' => 'ref']);
		$this->insertSource(['uid' => 'olga', 'external_id' => 'ext-5', 'external_ref' => 'ref']);

		$this->assertSame(3, $this->import());
		$unassigned = $this->getUnassigned();
		$this->assertCount(3, $unassigned);
		$kim = $this->directory->getByUid('kim')?->getUid();
		$this->assertSame($kim, $unassigned[$kim === 'kim' ? 'KIM' : 'kim']);
		$this->assertArrayHasKey('mia', $unassigned);
		$this->assertArrayHasKey('olga', $unassigned);
	}

	public function testImportFromUsesConditionsAndExpressions(): void {
		$this->insertSource(['uid' => 'alice', 'external_id' => '1']);
		$this->insertSource(['uid' => 'bob', 'external_id' => '2']);

		$source = $this->getSource();
		$source->where($source->expr()->eq('external_id', $source->createNamedParameter('2')));
		$this->assertSame(1, $this->directory->importFrom(self::BACKEND, $source, 'uid', $source->func()->concat($source->expr()->literal('id:'), 'external_id')));

		$this->assertSame('id:2', $this->directory->getByUid('bob')?->getExternalId());
		$source = $this->getSource();
		$source->where($source->expr()->eq('external_id', $source->createNamedParameter('1')));
		$this->assertSame(['alice'], array_keys(iterator_to_array($this->directory->getUnassigned(self::BACKEND, $source, 'uid'))));
	}

	public function testGetUnassignedPagesThroughAllUsers(): void {
		$connection = Server::get(IDBConnection::class);
		$connection->beginTransaction();
		for ($i = 0; $i < IQueryBuilder::MAX_IN_PARAMETERS + 5; $i++) {
			$this->insertSource(['uid' => 'user' . $i, 'external_id' => 'ext-' . $i]);
		}
		$connection->commit();

		$this->assertCount(IQueryBuilder::MAX_IN_PARAMETERS + 5, $this->getUnassigned());
		$this->assertSame(IQueryBuilder::MAX_IN_PARAMETERS + 5, $this->import());
		$this->assertSame([], $this->getUnassigned());
	}

	public function testImportFromNeedsHashesOfExternalReferences(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->directory->importFrom(self::BACKEND, $this->getSource(), 'uid', 'external_id', externalRef: 'external_ref');
	}

	public function testLookupCachesUserUnderAllKeys(): void {
		$entry = new DirectoryEntry();
		$entry->id = '42';
		$entry->uid = 'alice';
		$entry->loginName = 'Wonderland';
		$entry->backend = self::BACKEND;
		$entry->externalId = 'ext-1';

		$repository = $this->createMock(DirectoryEntryRepository::class);
		$repository->expects($this->once())->method('findByLoginName')->willReturn($entry);
		$repository->expects($this->never())->method('findByUid');
		$repository->expects($this->never())->method('findByExternalId');
		$directory = new UserDirectory($repository, $this->createMock(IUserConfig::class), $this->createMock(ISnowflakeGenerator::class));

		$this->assertSame($entry, $directory->getByLoginName('wonderland'));
		$this->assertSame($entry, $directory->getByUid('alice'));
		$this->assertSame($entry, $directory->getByExternalId(self::BACKEND, 'ext-1'));
	}

	public function testUnassignAll(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-3', 'carol');
		$this->assertNotNull($this->directory->getByUid('alice'));

		$this->assertSame(2, $this->directory->unassignAll(self::BACKEND));
		$this->assertNull($this->directory->getByUid('alice'));
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-2'));
		$this->assertSame(1, $this->directory->count(self::OTHER_BACKEND));
		$this->directory->assign(self::OTHER_BACKEND, 'ext-4', 'alice');
	}

	public function testSetHome(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertNull($entry->getHome());

		$this->directory->setHome(self::BACKEND, $entry, '/srv/homes/alice');
		$this->assertSame('/srv/homes/alice', $this->newDirectory()->getByUid('alice')?->getHome());

		$this->directory->setHome(self::BACKEND, $entry, '');
		$this->assertNull($this->newDirectory()->getByUid('alice')?->getHome());
	}

	public function testSetDisplayName(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setDisplayName(self::BACKEND, $entry, 'Alice Doe');

		$this->assertSame('Alice Doe', $this->newDirectory()->getByUid('alice')?->getDisplayName());
	}

	public function testEntryHasNormalizedEmail(): void {
		$userConfig = Server::get(IUserConfig::class);
		$userConfig->setValueString('alice', 'settings', 'email', ' Alice@Example.com ');
		try {
			$this->assertSame('alice@example.com', $this->directory->assign(self::BACKEND, 'ext-1', 'alice')->email);
			$this->assertSame('alice@example.com', $this->newDirectory()->getByUid('alice')?->email);
		} finally {
			$userConfig->deleteUserConfig('alice', 'settings', 'email');
		}
	}

	public function testSetEmailUpdatesCachedEntry(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertNull(($this->directory->getByUid('alice') ?? $this->fail())->email);

		$this->directory->setEmail('alice', 'Alice@Example.com');

		$this->assertSame('alice@example.com', $this->directory->getByUid('alice')?->email);
		$this->assertSame('alice', $this->directory->getByEmail(self::BACKEND, 'alice@example.com')[0]->getUid());
	}

	public function testUnassignFreesUidAndLoginName(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$this->directory->unassign(self::BACKEND, $entry);

		$this->assertNull($this->directory->getByUid('alice'));
		$this->assertNull($this->directory->getByLoginName('ally'));
		$this->assertNull($this->newDirectory()->getByUid('alice'));
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'ally', null, 'alice');
	}

	public function testSearchIsScopedToBackendAndOrderedByDisplayName(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'user_c', 'Zoe');
		$this->directory->assign(self::BACKEND, 'ext-2', 'user_a', 'bob', 'login_bob');
		$this->directory->assign(self::BACKEND, 'ext-3', 'user_b', 'Anna');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-4', 'user_d', 'Aaron');

		$uids = static fn (array $entries): array => array_map(static fn (IDirectoryEntry $entry): string => $entry->getUid(), $entries);

		$this->assertSame(['user_b', 'user_a', 'user_c'], $uids($this->directory->search(self::BACKEND, 'user_')));
		$this->assertSame(['user_a'], $uids($this->directory->search(self::BACKEND, 'user_', 1, 1)));
		$this->assertSame(['user_c'], $uids($this->directory->search(self::BACKEND, 'ZO')));
		$this->assertSame(['user_a'], $uids($this->directory->search(self::BACKEND, 'login_')));
		$this->assertSame(['user_d'], $uids($this->directory->search(self::OTHER_BACKEND, '')));
		$this->assertSame(3, $this->directory->count(self::BACKEND));
		$this->assertSame(1, $this->directory->count(self::OTHER_BACKEND));
	}

	public function testSearchIgnoresAccentsOfDisplayNamesAndOrdersThemAlphabetically(): void {
		if (DirectoryEntryRepository::getDisplayNameCollation(Server::get(IDBConnection::class)) === null) {
			$this->markTestSkipped('Only MySQL and MariaDB give display names a collation of their own');
		}
		$this->directory->assign(self::BACKEND, 'ext-1', 'user_z', 'Zoe');
		$this->directory->assign(self::BACKEND, 'ext-2', 'user_e', 'émile');
		$this->directory->assign(self::BACKEND, 'ext-3', 'user_f', 'Felix');
		$this->directory->assign(self::BACKEND, 'ext-4', 'user_d', 'Eduard');

		$uids = static fn (array $entries): array => array_map(static fn (IDirectoryEntry $entry): string => $entry->getUid(), $entries);

		$this->assertSame(['user_d', 'user_e', 'user_f', 'user_z'], $uids($this->directory->search(self::BACKEND, 'user_')));
		$this->assertSame(['user_e'], $uids($this->directory->search(self::BACKEND, 'EMIL')));
	}

	public function testPasswordHash(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertNull($entry->getPasswordHash());

		$this->assertSame('hash1', $this->directory->setPasswordHash(self::BACKEND, $entry, 'hash1')->getPasswordHash());
		$this->assertSame('hash1', $this->newDirectory()->getByUid('alice')?->getPasswordHash());

		$this->directory->setPasswordHash(self::BACKEND, $entry, null);
		$this->assertNull(($this->newDirectory()->getByUid('alice') ?? $this->fail())->getPasswordHash());
	}

	public function testSavingStaleEntryKeepsNewPasswordHash(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setPasswordHash(self::BACKEND, $entry, 'old');
		$stale = $this->newDirectory()->getByUid('alice') ?? $this->fail();

		$this->directory->setPasswordHash(self::BACKEND, $entry, 'new');
		$this->newDirectory()->setDisplayName(self::BACKEND, $stale, 'Alice');

		$this->assertSame('new', $this->newDirectory()->getByUid('alice')?->getPasswordHash());
	}

	public function testSavingStaleEntryKeepsOtherChanges(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', home: '/srv/alice');
		$stale = $this->newDirectory()->getByUid('alice') ?? $this->fail();

		$this->directory->reassign(self::BACKEND, $entry, self::OTHER_BACKEND, 'other-1');
		$this->directory->setLoginName(self::OTHER_BACKEND, $entry, 'ally');
		$this->newDirectory()->setDisplayName(self::BACKEND, $stale, 'Alice');
		$this->newDirectory()->setHome(self::BACKEND, $stale, '/srv/new');

		$stored = $this->newDirectory()->getByUid('alice') ?? $this->fail();
		$this->assertSame([self::OTHER_BACKEND, 'other-1', 'ally', 'Alice', '/srv/new'], [$stored->getBackendId(), $stored->getExternalId(), $stored->getLoginName(), $stored->getDisplayName(), $stored->getHome()]);
	}

	public function testChangesThroughAnotherInstanceAreNotHiddenByTheCache(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'carol');
		$directory = $this->newDirectory();
		$this->assertSame(self::BACKEND, $directory->getByUid('CAROL')?->getBackendId());

		$other = $this->newDirectory()->getByExternalId(self::BACKEND, 'ext-1') ?? $this->fail();
		$this->assertSame(self::BACKEND, $directory->getByLoginName('carol')?->getBackendId());
		$directory->reassign(self::BACKEND, $directory->getByExternalId(self::BACKEND, 'ext-1') ?? $this->fail(), self::OTHER_BACKEND, 'other-1');
		$directory->setLoginName(self::BACKEND, $other, 'caro');

		$this->assertSame(self::OTHER_BACKEND, $directory->getByUid('CAROL')?->getBackendId());
		$this->assertNull($directory->getByLoginName('carol'));
		$this->assertSame('carol', $directory->getByLoginName('caro')?->getUid());
	}

	public function testChangesByAnotherBackendAreRefused(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', 'Alice');
		$changes = [
			'setLoginName' => fn (): DirectoryEntry => $this->directory->setLoginName(self::OTHER_BACKEND, $entry, 'ally'),
			'setDisplayName' => fn (): DirectoryEntry => $this->directory->setDisplayName(self::OTHER_BACKEND, $entry, 'Ally'),
			'setHome' => fn (): DirectoryEntry => $this->directory->setHome(self::OTHER_BACKEND, $entry, '/srv/ally'),
			'reassign' => fn (): DirectoryEntry => $this->directory->reassign(self::OTHER_BACKEND, $entry, self::OTHER_BACKEND, 'other-1'),
			'unassign' => function () use ($entry): void {
				$this->directory->unassign(self::OTHER_BACKEND, $entry);
			},
		];
		foreach ($changes as $method => $change) {
			try {
				$change();
				$this->fail($method . ' accepted a user of another backend');
			} catch (\InvalidArgumentException) {
			}
		}

		$stored = $this->newDirectory()->getByUid('alice') ?? $this->fail();
		$this->assertSame([self::BACKEND, 'ext-1', null, 'alice', 'Alice', null], [$stored->getBackendId(), $stored->getExternalId(), $stored->getExternalRef(), $stored->getLoginName(), $stored->getDisplayName(), $stored->getHome()]);
	}

	public function testPasswordHashOfOtherBackendIsRefused(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');

		$this->expectException(\InvalidArgumentException::class);
		$this->directory->setPasswordHash(self::OTHER_BACKEND, $entry, 'hash2');
	}

	public function testReassignRemovesPasswordHashUnlessKept(): void {
		$alice = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setPasswordHash(self::BACKEND, $alice, 'hash-alice');
		$bob = $this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->directory->setPasswordHash(self::BACKEND, $bob, 'hash-bob');

		$this->directory->reassign(self::BACKEND, $alice, self::BACKEND, 'ext-renamed', $alice->getExternalRef());
		$this->assertSame('hash-alice', $this->newDirectory()->getByUid('alice')?->getPasswordHash());

		$this->assertNull($this->directory->reassign(self::BACKEND, $alice, self::OTHER_BACKEND, 'other-1')->getPasswordHash());
		$this->assertNull(($this->newDirectory()->getByUid('alice') ?? $this->fail())->getPasswordHash());

		$this->directory->reassign(self::BACKEND, $bob, self::OTHER_BACKEND, 'other-2', keepPasswordHash: true);
		$this->assertSame('hash-bob', $this->newDirectory()->getByUid('bob')?->getPasswordHash());
	}
}
