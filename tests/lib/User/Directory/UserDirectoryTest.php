<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User\Directory;

use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\NewDirectoryEntry;
use OC\User\Directory\DirectoryEntry;
use OC\User\Directory\DirectoryEntryRepository;
use OC\User\Directory\UserDirectory;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Snowflake\ISnowflakeGenerator;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class UserDirectoryTest extends TestCase {
	private const string BACKEND = 'test_backend';

	private const string OTHER_BACKEND = 'test_other_backend';

	private UserDirectory $directory;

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

	private function newDirectory(): UserDirectory {
		return new UserDirectory(
			Server::get(DirectoryEntryRepository::class),
			Server::get(IUserConfig::class),
			Server::get(ISnowflakeGenerator::class),
		);
	}

	private function cleanUp(): void {
		$directory = $this->newDirectory();
		foreach ([self::BACKEND, self::OTHER_BACKEND] as $backend) {
			$directory->unassignAll($backend);
		}
	}

	public function testAssignAndLookup(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'Alice', 'Alice Doe');

		$this->assertSame('Alice', $entry->getLegacyUid());
		$this->assertSame(self::BACKEND, $entry->getBackendId());
		$this->assertSame('ext-1', $entry->getExternalId());
		$this->assertSame('Alice', $entry->getIdentifier());
		$this->assertSame('Alice Doe', $entry->getDisplayName());

		$directory = $this->newDirectory();
		$this->assertSame($entry->getId(), $directory->getByLegacyUid('alice')?->getId());
		$this->assertSame('Alice', $directory->getByLegacyUid('ALICE')?->getLegacyUid());
		$this->assertSame($entry->getId(), $directory->getByExternalId(self::BACKEND, 'ext-1')?->getId());
		$this->assertNull($directory->getByExternalId(self::OTHER_BACKEND, 'ext-1'));
		$this->assertNull($directory->getByLegacyUid('bob'));
		$this->assertNull($directory->getByLegacyUid(''));
		$this->assertSame($entry->getId(), $directory->getByIdentifier('aLiCe')?->getId());
	}

	public function testCachedMissDoesNotHideAssignedUser(): void {
		$this->assertNull($this->directory->getByLegacyUid('ALICE'));
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertSame($entry->getId(), $this->directory->getByLegacyUid('ALICE')?->getId());

		$this->directory->unassign($entry);
		$this->assertNull($this->directory->getByLegacyUid('ALICE'));
	}

	public function testIdentifierCanDifferFromUid(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$directory = $this->newDirectory();
		$this->assertSame($entry->getId(), $directory->getByIdentifier('Ally')?->getId());
		$this->assertNull($directory->getByIdentifier('alice'));
		$this->assertNull($directory->getByLegacyUid('ally'));
	}

	public function testSetIdentifier(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setIdentifier($entry, 'ally');

		$this->assertNull($this->directory->getByIdentifier('alice'));
		$this->assertSame('alice', $this->directory->getByIdentifier('ally')?->getLegacyUid());
		$directory = $this->newDirectory();
		$this->assertNull($directory->getByIdentifier('alice'));
		$this->assertSame('ally', $directory->getByLegacyUid('alice')?->getIdentifier());

		$this->directory->setIdentifier($entry, 'ALICE');
		$this->assertSame('ALICE', $this->newDirectory()->getByLegacyUid('alice')?->getIdentifier());
	}

	public function testIdentifierCannotTakeAnotherUsersUid(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$bob = $this->directory->assign(self::BACKEND, 'ext-2', 'bob');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->setIdentifier($bob, 'Alice');
	}

	public function testIdentifierCannotTakeAnotherUsersIdentifier(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob', null, 'ALLY');
	}

	public function testUidCannotTakeAnotherUsersIdentifier(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'ally');
	}

	public function testAssignTakenUidAcrossBackends(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'ALICE');
	}

	public function testAssignTakenExternalId(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->assign(self::BACKEND, 'ext-1', 'bob');
	}

	public function testSameExternalIdInOtherBackend(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$entry = $this->directory->assign(self::OTHER_BACKEND, 'ext-1', 'bob');

		$this->assertSame('bob', $entry->getLegacyUid());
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
		$this->directory->setExternalRef($entry, $moved);
		$this->assertNull($this->newDirectory()->getByExternalRef(self::BACKEND, $dn));
		$this->assertSame('alice', $this->newDirectory()->getByExternalRef(self::BACKEND, $moved)?->getLegacyUid());

		$this->directory->setExternalRef($entry, null);
		$this->assertNull($this->newDirectory()->getByExternalRef(self::BACKEND, $moved));
		$this->assertNull($this->newDirectory()->getByLegacyUid('alice')?->getExternalRef());
	}

	public function testExternalRefIsUniquePerBackend(): void {
		$dn = 'uid=alice,dc=example,dc=com';
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, null, $dn);
		$bob = $this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'bob', null, null, $dn);
		$this->assertSame($dn, $bob->getExternalRef());

		$carol = $this->directory->assign(self::BACKEND, 'ext-3', 'carol');
		$this->expectException(AlreadyAssignedException::class);
		$this->directory->setExternalRef($carol, $dn);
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

		$uids = array_map(static fn (IDirectoryEntry $entry): string => $entry->getLegacyUid(), $entries);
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

	public function testSetExternalId(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', 'Alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->assertSame($entry->getId(), $this->directory->getByExternalId(self::BACKEND, 'ext-1')?->getId());

		$this->directory->setExternalId($entry, 'ext-new');
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-1'));
		$moved = $this->newDirectory()->getByExternalId(self::BACKEND, 'ext-new');
		$this->assertInstanceOf(IDirectoryEntry::class, $moved);
		$this->assertSame($entry->getId(), $moved->getId());
		$this->assertSame('alice', $moved->getLegacyUid());
		$this->assertSame('Alice', $moved->getDisplayName());

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->setExternalId($entry, 'ext-2');
	}

	public function testAssignWithHome(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', home: '/srv/homes/alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob', home: '');

		$directory = $this->newDirectory();
		$this->assertSame('/srv/homes/alice', $directory->getByLegacyUid('alice')?->getHome());
		$this->assertNull($directory->getByLegacyUid('bob')?->getHome());
	}

	public function testSearchWithoutEmail(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$userConfig = Server::get(IUserConfig::class);
		$userConfig->setValueString('alice', 'settings', 'email', 'wonderland@example.com');
		try {
			$this->assertSame(['alice'], array_map(fn (IDirectoryEntry $entry): string => $entry->getLegacyUid(), $this->directory->search(self::BACKEND, 'wonderland')));
			$this->assertSame([], $this->directory->search(self::BACKEND, 'wonderland', matchEmail: false));
			$this->assertCount(1, $this->directory->search(self::BACKEND, 'ali', matchEmail: false));
		} finally {
			$userConfig->deleteUserConfig('alice', 'settings', 'email');
		}
	}

	public function testReassign(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', 'Alice', 'ally', 'ref-1', '/srv/alice');
		$this->directory->assign(self::OTHER_BACKEND, 'taken-id', 'bob', externalRef: 'taken-ref');

		$moved = $this->directory->reassign($entry, self::OTHER_BACKEND, 'ext-2', 'ref-2');
		$this->assertSame(self::OTHER_BACKEND, $moved->getBackendId());
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-1'));

		$directory = $this->newDirectory();
		$found = $directory->getByExternalId(self::OTHER_BACKEND, 'ext-2');
		$this->assertInstanceOf(IDirectoryEntry::class, $found);
		$this->assertSame($entry->getId(), $found->getId());
		$this->assertSame('alice', $found->getLegacyUid());
		$this->assertSame('ally', $found->getIdentifier());
		$this->assertSame('ref-2', $found->getExternalRef());
		$this->assertSame($entry->getId(), $directory->getByExternalRef(self::OTHER_BACKEND, 'ref-2')?->getId());
		$this->assertNull($directory->getByExternalRef(self::BACKEND, 'ref-1'));
		$this->assertSame(0, $directory->count(self::BACKEND));
	}

	public function testReassignToTakenExternalId(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-1', 'bob');
		$this->expectException(AlreadyAssignedException::class);
		$this->directory->reassign($entry, self::OTHER_BACKEND, 'ext-1');
	}

	public function testReassignToTakenExternalRef(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'bob', externalRef: 'ref');
		$this->expectException(AlreadyAssignedException::class);
		$this->directory->reassign($entry, self::OTHER_BACKEND, 'ext-3', 'ref');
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

	public function testImport(): void {
		$userConfig = Server::get(IUserConfig::class);
		$userConfig->setValueString('alice', 'settings', 'email', 'Alice@Example.com');
		$userConfig->setValueBool('bob', 'core', 'enabled', false);
		try {
			$result = $this->directory->import(self::BACKEND, [
				new NewDirectoryEntry('ext-1', 'alice', 'Alice', 'ally', 'ref-1', '/srv/alice'),
				new NewDirectoryEntry('ext-2', 'bob'),
			]);

			$this->assertSame([], $result->getConflicts());
			$this->assertSame(['ext-1', 'ext-2'], array_keys($result->getImported()));

			$directory = $this->newDirectory();
			$alice = $directory->getByExternalId(self::BACKEND, 'ext-1');
			$this->assertInstanceOf(IDirectoryEntry::class, $alice);
			$this->assertSame($result->getImported()['ext-1']->getId(), $alice->getId());
			$this->assertSame(['alice', 'ally', 'Alice', 'ref-1', '/srv/alice'], [$alice->getLegacyUid(), $alice->getIdentifier(), $alice->getDisplayName(), $alice->getExternalRef(), $alice->getHome()]);
			$this->assertSame($alice->getId(), $directory->getByEmail(self::BACKEND, 'alice@example.com')[0]->getId());
			$this->assertSame(['enabled' => 1, 'disabled' => 2], ['enabled' => $this->getStatus('alice'), 'disabled' => $this->getStatus('bob')]);
		} finally {
			$userConfig->deleteUserConfig('alice', 'settings', 'email');
			$userConfig->deleteUserConfig('bob', 'core', 'enabled');
		}
	}

	public function testImportConflicts(): void {
		$carol = $this->directory->assign(self::OTHER_BACKEND, 'other-1', 'carol');
		$dave = $this->directory->assign(self::BACKEND, 'ext-1', 'dave');
		$referenced = $this->directory->assign(self::BACKEND, 'ext-2', 'erin', externalRef: 'ref-taken');
		$this->directory->assign(self::BACKEND, 'ext-3', 'frank', identifier: 'frankie');

		$result = $this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-a', 'carol'),
			new NewDirectoryEntry('ext-1', 'someone'),
			new NewDirectoryEntry('ext-b', 'gina', externalRef: 'ref-taken'),
			new NewDirectoryEntry('ext-c', 'hugo'),
			new NewDirectoryEntry('ext-d', 'hugo'),
			new NewDirectoryEntry('ext-e', 'ines', identifier: 'hugo'),
			new NewDirectoryEntry('ext-f', 'Ines', identifier: 'FRANKIE'),
			new NewDirectoryEntry('ext-g', 'kim', externalRef: 'ref-new'),
			new NewDirectoryEntry('ext-h', 'lena', externalRef: 'ref-new'),
		]);

		$conflicts = array_map(fn (?IDirectoryEntry $entry): ?string => $entry?->getId(), $result->getConflicts());
		ksort($conflicts);
		$this->assertSame([
			'ext-1' => $dave->getId(),
			'ext-a' => $carol->getId(),
			'ext-b' => $referenced->getId(),
			'ext-d' => null,
			'ext-e' => null,
			'ext-f' => $this->directory->getByExternalId(self::BACKEND, 'ext-3')?->getId(),
			'ext-h' => null,
		], $conflicts);
		$this->assertSame(['ext-c', 'ext-g'], array_keys($result->getImported()));
		$this->assertSame([], $result->getRenamed());
	}

	public function testImportPasswordHashes(): void {
		$this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-1', 'alice', passwordHash: 'hash-alice'),
			new NewDirectoryEntry('ext-2', 'bob'),
		]);

		$directory = $this->newDirectory();
		$this->assertSame('hash-alice', $directory->getPasswordHash(self::BACKEND, $directory->getByLegacyUid('alice') ?? $this->fail()));
		$this->assertNull($directory->getPasswordHash(self::BACKEND, $directory->getByLegacyUid('bob') ?? $this->fail()));
	}

	public function testImportRenamesCaseOnlyDuplicates(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'carol');
		$this->directory->assign(self::OTHER_BACKEND, 'other-2', 'CAROL_1');
		$this->directory->assign(self::BACKEND, 'ext-1', 'frank', identifier: 'frankie');

		$result = $this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-a', 'Carol'),
			new NewDirectoryEntry('ext-b', 'Frankie'),
			new NewDirectoryEntry('ext-c', 'hugo'),
			new NewDirectoryEntry('ext-d', 'HUGO'),
		]);

		$this->assertSame([], $result->getConflicts());
		$this->assertSame(['ext-a', 'ext-b', 'ext-c', 'ext-d'], array_keys($result->getImported()));
		$this->assertSame(['ext-a' => 'Carol_2', 'ext-b' => 'Frankie_1', 'ext-d' => 'HUGO_1'], array_map(fn (IDirectoryEntry $entry): string => $entry->getIdentifier(), $result->getRenamed()));

		$directory = $this->newDirectory();
		$this->assertSame('ext-a', $directory->getByLegacyUid('Carol')?->getExternalId());
		$this->assertSame('other-1', $directory->getByLegacyUid('carol')?->getExternalId());
		$this->assertSame('ext-a', $directory->getByIdentifier('carol_2')?->getExternalId());
		$this->assertSame('ext-d', $directory->getByLegacyUid('HUGO')?->getExternalId());
		$this->assertSame('ext-c', $directory->getByIdentifier('Hugo')?->getExternalId());

		$rerun = $directory->import(self::BACKEND, [new NewDirectoryEntry('ext-a', 'Carol'), new NewDirectoryEntry('ext-e', 'Carol')]);
		$this->assertSame([], $rerun->getImported());
		$stored = $directory->getByExternalId(self::BACKEND, 'ext-a')?->getId();
		$this->assertSame(['ext-a' => $stored, 'ext-e' => $stored], array_map(fn (?IDirectoryEntry $entry): ?string => $entry?->getId(), $rerun->getConflicts()));
	}

	public function testImportReportsStoredUserBeforeDuplicateInImport(): void {
		$first = $this->directory->import(self::BACKEND, [new NewDirectoryEntry('ext-1', 'Alice')]);
		$this->assertSame(['ext-1'], array_keys($first->getImported()));

		$rerun = $this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-1', 'Alice'),
			new NewDirectoryEntry('ext-2', 'Alice'),
		]);

		$stored = $first->getImported()['ext-1']->getId();
		$this->assertSame([], $rerun->getImported());
		$this->assertSame(['ext-1' => $stored, 'ext-2' => $stored], array_map(fn (?IDirectoryEntry $entry): ?string => $entry?->getId(), $rerun->getConflicts()));
	}

	public function testImportRejectsDuplicateExternalIds(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-1', 'alice'),
			new NewDirectoryEntry('ext-1', 'bob'),
		]);
	}

	public function testImportInBatches(): void {
		$entries = [];
		for ($i = 0; $i < 1500; $i++) {
			$entries[] = new NewDirectoryEntry('ext-' . $i, 'batch_user_' . $i);
		}
		$result = $this->directory->import(self::BACKEND, $entries);
		$this->assertCount(1500, $result->getImported());
		$this->assertSame(1500, $this->directory->count(self::BACKEND));
	}

	public function testImportFallsBackToOneByOneOnConcurrentInsert(): void {
		$existing = new DirectoryEntry();
		$existing->id = '42';
		$existing->uid = 'bob';

		$repository = $this->createMock(DirectoryEntryRepository::class);
		$repository->method('findByUidsOrIdentifiers')->willReturn([]);
		$repository->method('findByExternalIds')->willReturn([]);
		$repository->method('findByExternalRefHashes')->willReturn([]);
		$repository->method('findByUids')->willReturnCallback(fn (array $uids): array => $uids === ['bob'] ? [$existing] : []);
		$uniqueViolation = $this->createMock(Exception::class);
		$uniqueViolation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$repository->expects($this->exactly(3))->method('insertAll')->willReturnCallback(
			/** @param non-empty-list<array{entry: DirectoryEntry}> $rows */
			function (array $rows) use ($uniqueViolation): void {
				if (count($rows) > 1 || $rows[0]['entry']->uid === 'bob') {
					throw $uniqueViolation;
				}
			});
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValuesByUsers')->willReturn([]);
		$userConfig->method('getValueString')->willReturn('');
		$userConfig->method('getValueBool')->willReturn(true);
		$snowflakeGenerator = $this->createMock(ISnowflakeGenerator::class);
		$snowflakeGenerator->method('nextId')->willReturn('1');

		$result = (new UserDirectory($repository, $userConfig, $snowflakeGenerator))->import(self::BACKEND, [
			new NewDirectoryEntry('ext-1', 'alice'),
			new NewDirectoryEntry('ext-2', 'bob'),
		]);

		$this->assertSame(['ext-1'], array_keys($result->getImported()));
		$this->assertSame(['ext-2' => $existing], $result->getConflicts());
	}

	private function getStatus(string $uid): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('status')
			->from('user_directory')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$result = $qb->executeQuery();
		$status = (int)$result->fetchOne();
		$result->closeCursor();
		return $status;
	}

	public function testUnassignAll(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-3', 'carol');
		$this->assertNotNull($this->directory->getByLegacyUid('alice'));

		$this->assertSame(2, $this->directory->unassignAll(self::BACKEND));
		$this->assertNull($this->directory->getByLegacyUid('alice'));
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-2'));
		$this->assertSame(1, $this->directory->count(self::OTHER_BACKEND));
		$this->directory->assign(self::OTHER_BACKEND, 'ext-4', 'alice');
	}

	public function testSetHome(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertNull($entry->getHome());

		$this->directory->setHome($entry, '/srv/homes/alice');
		$this->assertSame('/srv/homes/alice', $this->newDirectory()->getByLegacyUid('alice')?->getHome());

		$this->directory->setHome($entry, '');
		$this->assertNull($this->newDirectory()->getByLegacyUid('alice')?->getHome());
	}

	public function testSetDisplayName(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setDisplayName($entry, 'Alice Doe');

		$this->assertSame('Alice Doe', $this->newDirectory()->getByLegacyUid('alice')?->getDisplayName());
	}

	public function testUnassignFreesUidAndIdentifier(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$this->directory->unassign($entry);

		$this->assertNull($this->directory->getByLegacyUid('alice'));
		$this->assertNull($this->directory->getByIdentifier('ally'));
		$this->assertNull($this->newDirectory()->getByLegacyUid('alice'));
		$this->directory->assign(self::OTHER_BACKEND, 'ext-2', 'ally', null, 'alice');
	}

	public function testSearchIsScopedToBackendAndOrderedByDisplayName(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'user_c', 'Zoe');
		$this->directory->assign(self::BACKEND, 'ext-2', 'user_a', 'bob', 'login_bob');
		$this->directory->assign(self::BACKEND, 'ext-3', 'user_b', 'Anna');
		$this->directory->assign(self::OTHER_BACKEND, 'ext-4', 'user_d', 'Aaron');

		$uids = static fn (array $entries): array => array_map(static fn (IDirectoryEntry $entry): string => $entry->getLegacyUid(), $entries);

		$this->assertSame(['user_b', 'user_a', 'user_c'], $uids($this->directory->search(self::BACKEND, 'user_')));
		$this->assertSame(['user_a'], $uids($this->directory->search(self::BACKEND, 'user_', 1, 1)));
		$this->assertSame(['user_c'], $uids($this->directory->search(self::BACKEND, 'ZO')));
		$this->assertSame(['user_a'], $uids($this->directory->search(self::BACKEND, 'login_')));
		$this->assertSame(['user_d'], $uids($this->directory->search(self::OTHER_BACKEND, '')));
		$this->assertSame(3, $this->directory->count(self::BACKEND));
		$this->assertSame(1, $this->directory->count(self::OTHER_BACKEND));
	}

	public function testLegacyUidLookupIgnoresRenamedIdentifier(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'dup');
		$this->directory->import(self::BACKEND, [new NewDirectoryEntry('ext-1', 'Dup')]);

		$directory = $this->newDirectory();
		$this->assertSame('Dup', $directory->getByLegacyUid('Dup')?->getLegacyUid());
		$this->assertSame('Dup', $directory->getByIdentifier('dup_1')?->getLegacyUid());
		$this->assertNull($directory->getByLegacyUid('dup_1'));
		$this->assertNull($directory->getByLegacyUid('DUP_1'));
	}

	public function testPasswordHash(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertNull($this->directory->getPasswordHash(self::BACKEND, $entry));

		$this->directory->setPasswordHash(self::BACKEND, $entry, 'hash1');
		$this->assertSame('hash1', $this->newDirectory()->getPasswordHash(self::BACKEND, $entry));

		$this->directory->setPasswordHash(self::BACKEND, $entry, null);
		$this->assertNull($this->directory->getPasswordHash(self::BACKEND, $entry));
	}

	public function testSavingStaleEntryKeepsNewPasswordHash(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setPasswordHash(self::BACKEND, $entry, 'old');
		$stale = $this->newDirectory()->getByLegacyUid('alice') ?? $this->fail();

		$this->directory->setPasswordHash(self::BACKEND, $entry, 'new');
		$this->newDirectory()->setDisplayName($stale, 'Alice');

		$this->assertSame('new', $this->directory->getPasswordHash(self::BACKEND, $entry));
	}

	public function testPasswordHashOfOtherBackendIsRefused(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setPasswordHash(self::BACKEND, $entry, 'hash1');

		try {
			$this->directory->getPasswordHash(self::OTHER_BACKEND, $entry);
			$this->fail("Reading the hash of another backend's user must fail");
		} catch (\InvalidArgumentException) {
		}
		$this->expectException(\InvalidArgumentException::class);
		$this->directory->setPasswordHash(self::OTHER_BACKEND, $entry, 'hash2');
	}

	public function testReassignRemovesPasswordHashUnlessKept(): void {
		$alice = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setPasswordHash(self::BACKEND, $alice, 'hash-alice');
		$bob = $this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->directory->setPasswordHash(self::BACKEND, $bob, 'hash-bob');

		$this->directory->setExternalId($alice, 'ext-renamed');
		$this->assertSame('hash-alice', $this->directory->getPasswordHash(self::BACKEND, $alice));

		$this->directory->reassign($alice, self::OTHER_BACKEND, 'other-1');
		$this->assertNull($this->directory->getPasswordHash(self::OTHER_BACKEND, $alice));

		$this->directory->reassign($bob, self::OTHER_BACKEND, 'other-2', keepPasswordHash: true);
		$this->assertSame('hash-bob', $this->directory->getPasswordHash(self::OTHER_BACKEND, $bob));
	}
}
