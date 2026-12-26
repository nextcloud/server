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
use OCP\Server;
use OCP\Snowflake\ISnowflakeGenerator;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
final class UserDirectoryTest extends TestCase {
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
		$this->assertSame('Alice', $entry->getName());
		$this->assertSame('Alice Doe', $entry->getDisplayName());

		$directory = $this->newDirectory();
		$this->assertSame($entry->getId(), $directory->getByLegacyUid('alice')?->getId());
		$this->assertSame('Alice', $directory->getByLegacyUid('ALICE')?->getLegacyUid());
		$this->assertSame($entry->getId(), $directory->getByExternalId(self::BACKEND, 'ext-1')?->getId());
		$this->assertNull($directory->getByExternalId(self::OTHER_BACKEND, 'ext-1'));
		$this->assertNull($directory->getByLegacyUid('bob'));
		$this->assertNull($directory->getByLegacyUid(''));
		$this->assertSame($entry->getId(), $directory->getByName('aLiCe')?->getId());
	}

	public function testCachedMissDoesNotHideAssignedUser(): void {
		$this->assertNull($this->directory->getByLegacyUid('ALICE'));
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertSame($entry->getId(), $this->directory->getByLegacyUid('ALICE')?->getId());

		$this->directory->unassign(self::BACKEND, $entry);
		$this->assertNull($this->directory->getByLegacyUid('ALICE'));
	}

	public function testNameCanDifferFromUid(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$directory = $this->newDirectory();
		$this->assertSame($entry->getId(), $directory->getByName('Ally')?->getId());
		$this->assertNull($directory->getByName('alice'));
		$this->assertNull($directory->getByLegacyUid('ally'));
	}

	public function testSetName(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setName(self::BACKEND, $entry, 'ally');

		$this->assertNull($this->directory->getByName('alice'));
		$this->assertSame('alice', $this->directory->getByName('ally')?->getLegacyUid());
		$directory = $this->newDirectory();
		$this->assertNull($directory->getByName('alice'));
		$this->assertSame('ally', $directory->getByLegacyUid('alice')?->getName());

		$this->directory->setName(self::BACKEND, $entry, 'ALICE');
		$this->assertSame('ALICE', $this->newDirectory()->getByLegacyUid('alice')?->getName());
	}

	public function testNameCannotTakeAnotherUsersUid(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$bob = $this->directory->assign(self::BACKEND, 'ext-2', 'bob');

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->setName(self::BACKEND, $bob, 'Alice');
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

	public function testLoginKeysMatchCaseInsensitively(): void {
		$keys = Server::get(DirectoryEntryRepository::class)->getLoginKeys(['Alice', 'ALICE', 'bob', 'élise', 'elise']);

		$this->assertSame($keys['Alice'], $keys['ALICE']);
		$this->assertNotSame($keys['Alice'], $keys['bob']);
		$this->assertNotSame($keys['élise'], $keys['elise']);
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
		$this->assertSame('hash', $this->newDirectory()->getByLegacyUid('alice')?->getPasswordHash());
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
		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, $entry->getExternalId(), $moved);
		$this->assertNull($this->newDirectory()->getByExternalRef(self::BACKEND, $dn));
		$this->assertSame('alice', $this->newDirectory()->getByExternalRef(self::BACKEND, $moved)?->getLegacyUid());

		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, $entry->getExternalId());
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

	public function testReassignWithinBackend(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', 'Alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob');
		$this->assertSame($entry->getId(), $this->directory->getByExternalId(self::BACKEND, 'ext-1')?->getId());

		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, 'ext-new', $entry->getExternalRef());
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-1'));
		$moved = $this->newDirectory()->getByExternalId(self::BACKEND, 'ext-new');
		$this->assertInstanceOf(IDirectoryEntry::class, $moved);
		$this->assertSame($entry->getId(), $moved->getId());
		$this->assertSame('alice', $moved->getLegacyUid());
		$this->assertSame('Alice', $moved->getDisplayName());

		$this->expectException(AlreadyAssignedException::class);
		$this->directory->reassign(self::BACKEND, $entry, self::BACKEND, 'ext-2', $entry->getExternalRef());
	}

	public function testAssignWithHome(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'alice', home: '/srv/homes/alice');
		$this->directory->assign(self::BACKEND, 'ext-2', 'bob', home: '');

		$directory = $this->newDirectory();
		$this->assertSame('/srv/homes/alice', $directory->getByLegacyUid('alice')?->getHome());
		$this->assertNull($directory->getByLegacyUid('bob')?->getHome());
	}

	public function testSearchWithoutEmail(): void {
		$userConfig = Server::get(IUserConfig::class);
		$userConfig->setValueString('alice', 'settings', 'email', 'wonderland@example.com');
		try {
			$this->directory->assign(self::BACKEND, 'ext-1', 'alice');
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

		$moved = $this->directory->reassign(self::BACKEND, $entry, self::OTHER_BACKEND, 'ext-2', 'ref-2');
		$this->assertSame(self::OTHER_BACKEND, $moved->getBackendId());
		$this->assertNull($this->directory->getByExternalId(self::BACKEND, 'ext-1'));

		$directory = $this->newDirectory();
		$found = $directory->getByExternalId(self::OTHER_BACKEND, 'ext-2');
		$this->assertInstanceOf(IDirectoryEntry::class, $found);
		$this->assertSame($entry->getId(), $found->getId());
		$this->assertSame('alice', $found->getLegacyUid());
		$this->assertSame('ally', $found->getName());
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

	public function testImport(): void {
		$userConfig = Server::get(IUserConfig::class);
		$userConfig->setValueString('alice', 'settings', 'email', 'Alice@Example.com');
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
			$this->assertSame(['alice', 'ally', 'Alice', 'ref-1', '/srv/alice'], [$alice->getLegacyUid(), $alice->getName(), $alice->getDisplayName(), $alice->getExternalRef(), $alice->getHome()]);
			$this->assertSame($alice->getId(), $directory->getByEmail(self::BACKEND, 'alice@example.com')[0]->getId());
		} finally {
			$userConfig->deleteUserConfig('alice', 'settings', 'email');
		}
	}

	public function testImportsLoginsTheDatabaseConsidersEqual(): void {
		// U+FB01 LATIN SMALL LIGATURE FI only matches "fi" with the collations of MySQL and MariaDB
		$result = $this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-1', "\u{FB01}ona"),
			new NewDirectoryEntry('ext-2', 'fiona'),
		]);

		$this->assertSame([], $result->getConflicts());
		$this->assertCount(2, $result->getImported());
		$directory = $this->newDirectory();
		foreach ($result->getImported() as $entry) {
			$this->assertSame($entry->getId(), $directory->getByName($entry->getName())?->getId());
			$this->assertSame($entry->getId(), $directory->getByLegacyUid($entry->getLegacyUid())?->getId());
		}
	}

	public function testImportConflicts(): void {
		$carol = $this->directory->assign(self::OTHER_BACKEND, 'other-1', 'carol');
		$dave = $this->directory->assign(self::BACKEND, 'ext-1', 'dave');
		$referenced = $this->directory->assign(self::BACKEND, 'ext-2', 'erin', externalRef: 'ref-taken');
		$this->directory->assign(self::BACKEND, 'ext-3', 'frank', name: 'frankie');

		$result = $this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-a', 'carol'),
			new NewDirectoryEntry('ext-1', 'someone'),
			new NewDirectoryEntry('ext-b', 'gina', externalRef: 'ref-taken'),
			new NewDirectoryEntry('ext-c', 'hugo'),
			new NewDirectoryEntry('ext-d', 'hugo'),
			new NewDirectoryEntry('ext-e', 'ines', name: 'hugo'),
			new NewDirectoryEntry('ext-f', 'Ines', name: 'FRANKIE'),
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
		$this->assertSame('hash-alice', $directory->getByLegacyUid('alice')?->getPasswordHash());
		$this->assertNull(($directory->getByLegacyUid('bob') ?? $this->fail())->getPasswordHash());
	}

	public function testImportRenamesCaseOnlyDuplicates(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'carol');
		$this->directory->assign(self::OTHER_BACKEND, 'other-2', 'CAROL_1');

		$frank = $this->directory->assign(self::BACKEND, 'ext-1', 'frank', name: 'frankie');

		$result = $this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-a', 'Carol'),
			new NewDirectoryEntry('ext-b', 'Frankie'),
			new NewDirectoryEntry('ext-c', 'hugo'),
			new NewDirectoryEntry('ext-d', 'HUGO'),
		]);

		// Another user logs in as "frankie", so "Frankie" is a conflict, not a case-only duplicate
		$this->assertSame(['ext-b' => $frank->getId()], array_map(fn (?IDirectoryEntry $entry): ?string => $entry?->getId(), $result->getConflicts()));
		$this->assertSame(['ext-a', 'ext-c', 'ext-d'], array_keys($result->getImported()));
		$this->assertSame(['ext-a' => 'Carol_2', 'ext-d' => 'HUGO_1'], array_map(fn (IDirectoryEntry $entry): string => $entry->getName(), $result->getRenamed()));

		$directory = $this->newDirectory();
		$this->assertSame('ext-a', $directory->getByLegacyUid('Carol')?->getExternalId());
		$this->assertSame('other-1', $directory->getByLegacyUid('carol')?->getExternalId());
		$this->assertSame('ext-a', $directory->getByName('carol_2')?->getExternalId());
		$this->assertSame('ext-d', $directory->getByLegacyUid('HUGO')?->getExternalId());
		$this->assertSame('ext-c', $directory->getByName('Hugo')?->getExternalId());

		$rerun = $directory->import(self::BACKEND, [new NewDirectoryEntry('ext-a', 'Carol'), new NewDirectoryEntry('ext-e', 'Carol')]);
		$this->assertSame([], $rerun->getImported());
		$stored = $directory->getByExternalId(self::BACKEND, 'ext-a')?->getId();
		$this->assertSame(['ext-a' => $stored, 'ext-e' => $stored], array_map(fn (?IDirectoryEntry $entry): ?string => $entry?->getId(), $rerun->getConflicts()));
	}

	public function testImportDoesNotRenameIntoLaterUserOfBatch(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'Zed');

		$result = $this->directory->import(self::BACKEND, [
			new NewDirectoryEntry('ext-a', 'zed'),
			new NewDirectoryEntry('ext-b', 'zed_1'),
		]);

		$this->assertSame([], $result->getConflicts());
		$this->assertSame(['ext-a' => 'zed_2'], array_map(fn (IDirectoryEntry $entry): string => $entry->getName(), $result->getRenamed()));
		$this->assertSame('ext-b', $this->newDirectory()->getByName('zed_1')?->getExternalId());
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

	public function testImportChecksBatchAgainOnConcurrentInsert(): void {
		$existing = new DirectoryEntry();
		$existing->id = '42';
		$existing->uid = 'bob';

		$repository = $this->createMock(DirectoryEntryRepository::class);
		$repository->method('findByUidsOrNames')->willReturn([]);
		$repository->method('getLoginKeys')->willReturnCallback(static function (array $logins): array {
			/** @var list<string> $logins */
			return array_combine($logins, array_map(mb_strtolower(...), $logins));
		});
		$repository->method('findByExternalIds')->willReturn([]);
		$repository->method('findByExternalRefHashes')->willReturn([]);
		// bob is added by another process while the first insert runs
		$repository->method('findByUids')->willReturnOnConsecutiveCalls([], [$existing]);
		$uniqueViolation = $this->createMock(Exception::class);
		$uniqueViolation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$attempts = 0;
		$insertedUids = [];
		$repository->expects($this->exactly(2))->method('insertAll')->willReturnCallback(
			/** @param non-empty-list<array{entry: DirectoryEntry}> $rows */
			function (array $rows) use (&$attempts, &$insertedUids, $uniqueViolation): void {
				if ($attempts++ === 0) {
					throw $uniqueViolation;
				}
				$insertedUids = array_map(static fn (array $row): string => $row['entry']->uid, $rows);
			});
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValuesByUsers')->willReturn([]);
		$snowflakeGenerator = $this->createMock(ISnowflakeGenerator::class);
		$snowflakeGenerator->method('nextId')->willReturn('1');

		$result = (new UserDirectory($repository, $userConfig, $snowflakeGenerator))->import(self::BACKEND, [
			new NewDirectoryEntry('ext-1', 'alice'),
			new NewDirectoryEntry('ext-2', 'bob'),
		]);

		$this->assertSame(['alice'], $insertedUids);
		$this->assertSame(['ext-1'], array_keys($result->getImported()));
		$this->assertSame(['ext-2' => $existing], $result->getConflicts());
	}

	public function testLookupCachesUserUnderAllKeys(): void {
		$entry = new DirectoryEntry();
		$entry->id = '42';
		$entry->uid = 'alice';
		$entry->name = 'Wonderland';
		$entry->backend = self::BACKEND;
		$entry->externalId = 'ext-1';

		$repository = $this->createMock(DirectoryEntryRepository::class);
		$repository->expects($this->once())->method('findByName')->willReturn($entry);
		$repository->expects($this->never())->method('findByUid');
		$repository->expects($this->never())->method('findByExternalId');
		$directory = new UserDirectory($repository, $this->createMock(IUserConfig::class), $this->createMock(ISnowflakeGenerator::class));

		$this->assertSame($entry, $directory->getByName('wonderland'));
		$this->assertSame($entry, $directory->getByLegacyUid('alice'));
		$this->assertSame($entry, $directory->getByExternalId(self::BACKEND, 'ext-1'));
	}

	public function testImportGivesUpAfterSecondConcurrentInsert(): void {
		$repository = $this->createMock(DirectoryEntryRepository::class);
		$repository->method('findByUids')->willReturn([]);
		$repository->method('findByUidsOrNames')->willReturn([]);
		$repository->method('getLoginKeys')->willReturnCallback(static function (array $logins): array {
			/** @var list<string> $logins */
			return array_combine($logins, array_map(mb_strtolower(...), $logins));
		});
		$repository->method('findByExternalIds')->willReturn([]);
		$repository->method('findByExternalRefHashes')->willReturn([]);
		$uniqueViolation = $this->createMock(Exception::class);
		$uniqueViolation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$repository->expects($this->exactly(2))->method('insertAll')->willThrowException($uniqueViolation);
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValuesByUsers')->willReturn([]);
		$snowflakeGenerator = $this->createMock(ISnowflakeGenerator::class);
		$snowflakeGenerator->method('nextId')->willReturn('1');

		$this->expectException(Exception::class);
		(new UserDirectory($repository, $userConfig, $snowflakeGenerator))->import(self::BACKEND, [new NewDirectoryEntry('ext-1', 'alice')]);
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

		$this->directory->setHome(self::BACKEND, $entry, '/srv/homes/alice');
		$this->assertSame('/srv/homes/alice', $this->newDirectory()->getByLegacyUid('alice')?->getHome());

		$this->directory->setHome(self::BACKEND, $entry, '');
		$this->assertNull($this->newDirectory()->getByLegacyUid('alice')?->getHome());
	}

	public function testSetDisplayName(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setDisplayName(self::BACKEND, $entry, 'Alice Doe');

		$this->assertSame('Alice Doe', $this->newDirectory()->getByLegacyUid('alice')?->getDisplayName());
	}

	public function testUnassignFreesUidAndName(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', null, 'ally');

		$this->directory->unassign(self::BACKEND, $entry);

		$this->assertNull($this->directory->getByLegacyUid('alice'));
		$this->assertNull($this->directory->getByName('ally'));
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

	public function testLegacyUidLookupIgnoresRenamedName(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'dup');
		$this->directory->import(self::BACKEND, [new NewDirectoryEntry('ext-1', 'Dup')]);

		$directory = $this->newDirectory();
		$this->assertSame('Dup', $directory->getByLegacyUid('Dup')?->getLegacyUid());
		$this->assertSame('Dup', $directory->getByName('dup_1')?->getLegacyUid());
		$this->assertNull($directory->getByLegacyUid('dup_1'));
		$this->assertNull($directory->getByLegacyUid('DUP_1'));
		$this->assertSame('dup', $directory->getByLegacyUid('DUP')?->getLegacyUid());
	}

	public function testRenamedUserKeepsItsUidReserved(): void {
		$original = $this->directory->assign(self::OTHER_BACKEND, 'other-1', 'dup');
		$this->directory->import(self::BACKEND, [new NewDirectoryEntry('ext-1', 'Dup')]);
		$this->directory->unassign(self::OTHER_BACKEND, $original);

		$directory = $this->newDirectory();
		$this->assertSame('Dup', $directory->getByLegacyUid('DUP')?->getLegacyUid());
		$this->expectException(AlreadyAssignedException::class);
		$directory->assign(self::OTHER_BACKEND, 'other-2', 'DUP');
	}

	public function testPasswordHash(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->assertNull($entry->getPasswordHash());

		$this->assertSame('hash1', $this->directory->setPasswordHash(self::BACKEND, $entry, 'hash1')->getPasswordHash());
		$this->assertSame('hash1', $this->newDirectory()->getByLegacyUid('alice')?->getPasswordHash());

		$this->directory->setPasswordHash(self::BACKEND, $entry, null);
		$this->assertNull(($this->newDirectory()->getByLegacyUid('alice') ?? $this->fail())->getPasswordHash());
	}

	public function testSavingStaleEntryKeepsNewPasswordHash(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice');
		$this->directory->setPasswordHash(self::BACKEND, $entry, 'old');
		$stale = $this->newDirectory()->getByLegacyUid('alice') ?? $this->fail();

		$this->directory->setPasswordHash(self::BACKEND, $entry, 'new');
		$this->newDirectory()->setDisplayName(self::BACKEND, $stale, 'Alice');

		$this->assertSame('new', $this->newDirectory()->getByLegacyUid('alice')?->getPasswordHash());
	}

	public function testSavingStaleEntryKeepsOtherChanges(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', home: '/srv/alice');
		$stale = $this->newDirectory()->getByLegacyUid('alice') ?? $this->fail();

		$this->directory->reassign(self::BACKEND, $entry, self::OTHER_BACKEND, 'other-1');
		$this->directory->setName(self::OTHER_BACKEND, $entry, 'ally');
		$this->newDirectory()->setDisplayName(self::BACKEND, $stale, 'Alice');
		$this->newDirectory()->setHome(self::BACKEND, $stale, '/srv/new');

		$stored = $this->newDirectory()->getByLegacyUid('alice') ?? $this->fail();
		$this->assertSame([self::OTHER_BACKEND, 'other-1', 'ally', 'Alice', '/srv/new'], [$stored->getBackendId(), $stored->getExternalId(), $stored->getName(), $stored->getDisplayName(), $stored->getHome()]);
	}

	public function testChangesThroughAnotherInstanceAreNotHiddenByTheCache(): void {
		$this->directory->assign(self::BACKEND, 'ext-1', 'carol');
		$directory = $this->newDirectory();
		$this->assertSame(self::BACKEND, $directory->getByLegacyUid('CAROL')?->getBackendId());

		$other = $this->newDirectory()->getByExternalId(self::BACKEND, 'ext-1') ?? $this->fail();
		$this->assertSame(self::BACKEND, $directory->getByName('carol')?->getBackendId());
		$directory->reassign(self::BACKEND, $directory->getByExternalId(self::BACKEND, 'ext-1') ?? $this->fail(), self::OTHER_BACKEND, 'other-1');
		$directory->setName(self::BACKEND, $other, 'caro');

		$this->assertSame(self::OTHER_BACKEND, $directory->getByLegacyUid('CAROL')?->getBackendId());
		$this->assertNull($directory->getByName('carol'));
		$this->assertSame('carol', $directory->getByName('caro')?->getLegacyUid());
	}

	public function testChangesByAnotherBackendAreRefused(): void {
		$entry = $this->directory->assign(self::BACKEND, 'ext-1', 'alice', 'Alice');
		$changes = [
			'setName' => fn (): DirectoryEntry => $this->directory->setName(self::OTHER_BACKEND, $entry, 'ally'),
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

		$stored = $this->newDirectory()->getByLegacyUid('alice') ?? $this->fail();
		$this->assertSame([self::BACKEND, 'ext-1', null, 'alice', 'Alice', null], [$stored->getBackendId(), $stored->getExternalId(), $stored->getExternalRef(), $stored->getName(), $stored->getDisplayName(), $stored->getHome()]);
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
		$this->assertSame('hash-alice', $this->newDirectory()->getByLegacyUid('alice')?->getPasswordHash());

		$this->assertNull($this->directory->reassign(self::BACKEND, $alice, self::OTHER_BACKEND, 'other-1')->getPasswordHash());
		$this->assertNull(($this->newDirectory()->getByLegacyUid('alice') ?? $this->fail())->getPasswordHash());

		$this->directory->reassign(self::BACKEND, $bob, self::OTHER_BACKEND, 'other-2', keepPasswordHash: true);
		$this->assertSame('hash-bob', $this->newDirectory()->getByLegacyUid('bob')?->getPasswordHash());
	}
}
