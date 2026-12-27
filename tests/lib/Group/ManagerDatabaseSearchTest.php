<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Group;

use OC\Group\Database as GroupDatabase;
use OC\Group\DisplayNameCache;
use OC\Group\Manager;
use OC\Lockdown\LockdownManager;
use OC\User\Database as UserDatabase;
use OC\User\Manager as UserManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\GroupInterface;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\Security\Ip\IRemoteAddress;
use OCP\Server;
use OCP\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Util\Group\Dummy as DummyGroupBackend;
use Test\Util\User\Dummy as DummyUserBackend;

/**
 * Searches in groups that only exist in the database take a different path than
 * searches in groups of other backends. Both have to find the same users.
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class ManagerDatabaseSearchTest extends TestCase {
	private IDBConnection $connection;
	private IConfig $config;
	private string $prefix;
	/** @var array<string, list<string>> */
	private array $members = [];
	/** @var list<string> */
	private array $userIds = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
		$this->config = Server::get(IConfig::class);
		$this->prefix = strtolower($this->getUniqueID('s'));
	}

	#[\Override]
	protected function tearDown(): void {
		foreach (['users' => 'uid', 'preferences' => 'userid', 'group_user' => 'uid', 'groups' => 'gid'] as $table => $column) {
			$qb = $this->connection->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->like($column, $qb->createNamedParameter($this->connection->escapeLikeParameter($this->prefix) . '%')))
				->executeStatement();
		}
		parent::tearDown();
	}

	private function createUser(string $name, ?string $displayName = null, ?string $email = null): string {
		$uid = $this->prefix . $name;
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('users')
			->values([
				'uid' => $qb->createNamedParameter($uid),
				'uid_lower' => $qb->createNamedParameter(mb_strtolower($uid)),
				'displayname' => $qb->createNamedParameter($displayName),
				'password' => $qb->createNamedParameter('not-a-real-hash'),
			])
			->executeStatement();
		if ($email !== null) {
			$this->config->setUserValue($uid, 'settings', 'email', $email);
		}
		$this->userIds[] = $uid;
		return $uid;
	}

	/**
	 * @param list<string> $userIds
	 */
	private function createGroup(string $name, array $userIds): string {
		$gid = $this->prefix . $name;
		$backend = new GroupDatabase($this->connection);
		$backend->createGroup($gid);
		foreach ($userIds as $userId) {
			$backend->addToGroup($userId, $gid);
		}
		$this->members[$gid] = $userIds;
		return $gid;
	}

	/**
	 * @param list<UserInterface> $userBackends
	 * @param list<GroupInterface> $groupBackends
	 */
	private function getManager(array $userBackends = [], array $groupBackends = []): Manager {
		$userManager = new UserManager(
			$this->config,
			Server::get(ICacheFactory::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(LoggerInterface::class),
		);
		foreach ([new UserDatabase(), ...$userBackends] as $backend) {
			$userManager->registerBackend($backend);
		}
		$manager = new Manager(
			$userManager,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(DisplayNameCache::class),
			$this->createMock(IRemoteAddress::class),
			$this->createMock(IUserSession::class),
			$this->createMock(LockdownManager::class),
		);
		foreach ([new GroupDatabase($this->connection), ...$groupBackends] as $backend) {
			$manager->addBackend($backend);
		}
		return $manager;
	}

	public function testSameResultAsWithOtherBackends(): void {
		mt_srand(42);
		$names = ['Anna', 'anna', 'ANNA B', 'Bernd', 'Émile', 'émilie', 'Zoë', 'zoe', '50% off', 'under_score', 'back\\slash', "O'Neil", '0', '李雷', ' space', null, null, ''];
		$emails = ['anna@example.org', 'Info@Example.com', 'under_score@example.org', 'a%b@example.org', null, null, null];
		for ($i = 0; $i < 150; $i++) {
			$this->createUser(
				$names[mt_rand(0, 5)] . ($i % 3 ? '_' : 'X') . $i,
				$names[mt_rand(0, count($names) - 1)],
				$emails[mt_rand(0, count($emails) - 1)],
			);
		}
		$gids = [];
		foreach ([0, 1, 5, 40, 100, 150] as $i => $size) {
			$userIds = $this->userIds;
			$keys = $size === 0 ? [] : (array)array_rand($userIds, $size);
			$gids[] = $this->createGroup('group' . $i, array_map(static fn (int $key): string => $userIds[$key], $keys));
		}
		// membership of a user that does not exist anymore
		(new GroupDatabase($this->connection))->addToGroup($this->prefix . 'Anna_deleted', $gids[3]);

		$manager = $this->getManager();
		$reference = $this->getManager([new DummyUserBackend()]);

		$found = 0;
		foreach ($gids as $gid) {
			foreach (['a', 'anna', 'ANNA', ' Anna ', 'É', 'ém', 'zoë', '%', '_', '_1', '\\', '0% ', "o'n", '雷', '@example', 'INFO@', 'a%b', 'x1', 'nobody', $this->prefix, '', '0'] as $search) {
				foreach ([[-1, 0], [2, 0], [2, 1], [5, 3], [25, 0], [25, 25], [25, 200]] as [$limit, $offset]) {
					$message = "'$search' in $gid, limit $limit, offset $offset";
					$expected = $reference->displayNamesInGroup($gid, $search, $limit, $offset);
					$actual = $manager->displayNamesInGroup($gid, $search, $limit, $offset);
					$this->assertSame($expected, $actual, $message);
					if ($search !== '' && $search !== '0') {
						$this->assertSame([], array_diff(array_keys($actual), $this->members[$gid]), $message);
					}
					$found += count($actual);
				}
			}
		}
		$this->assertGreaterThan(1000, $found);
	}

	public static function dataMatches(): array {
		return [
			'user id' => ['jd01'],
			'user id in other case' => ['JD01'],
			'display name' => ['jane d'],
			'email' => ['Doe@example'],
			'percent sign' => ['0%'],
		];
	}

	#[DataProvider('dataMatches')]
	public function testOnlyMembersAreFound(string $search): void {
		$member = $this->createUser('jd01', 'Jane Doe 100%', 'jane.doe@example.org');
		$other = $this->createUser('jd011', 'Jane Doe 100%', 'jane.doe@example.org');
		$gid = $this->createGroup('group', [$member]);
		$this->createGroup('other', [$other]);

		$this->assertSame([$member => 'Jane Doe 100%'], $this->getManager()->displayNamesInGroup($gid, $search, 25));
	}

	public function testManyMembersOutsideOfTheGroup(): void {
		for ($i = 0; $i < 120; $i++) {
			$this->createUser('a' . $i, 'Same name');
		}
		$last = $this->createUser('z', 'Same name');
		$gid = $this->createGroup('group', [$last]);

		$this->assertSame([$last => 'Same name'], $this->getManager()->displayNamesInGroup($gid, 'same', 1));
	}

	public function testNegativeLimit(): void {
		for ($i = 0; $i < 7; $i++) {
			$this->createUser('m' . $i, 'Same name');
		}
		$gid = $this->createGroup('group', $this->userIds);

		$this->assertSame(
			$this->getManager([new DummyUserBackend()])->displayNamesInGroup($gid, 'same', -5),
			$this->getManager()->displayNamesInGroup($gid, 'same', -5),
		);
	}

	public function testLimitAndOffsetBeyondIntegerRange(): void {
		$member = $this->createUser('jd01', 'Jane Doe');
		$gid = $this->createGroup('group', [$member]);

		$this->assertSame([$member => 'Jane Doe'], $this->getManager()->displayNamesInGroup($gid, 'jane', PHP_INT_MAX));
		$this->assertSame([], $this->getManager()->displayNamesInGroup($gid, 'jane', 25, PHP_INT_MAX));
	}

	public function testPagesContainEveryMemberOnce(): void {
		for ($i = 0; $i < 105; $i++) {
			$this->createUser('unnamed' . $i);
			$this->createUser('a' . $i, 'Anna');
			$this->createUser('z' . $i, 'Zoe');
		}
		$gid = $this->createGroup('group', $this->userIds);
		$manager = $this->getManager();

		$found = [];
		for ($offset = 0; $offset < 315; $offset++) {
			array_push($found, ...array_keys($manager->displayNamesInGroup($gid, $this->prefix, 1, $offset)));
		}

		$this->assertEqualsCanonicalizing($this->userIds, $found);
	}

	public function testGroupInSeveralBackends(): void {
		$databaseMember = $this->createUser('db', 'Same name');
		$otherMember = $this->createUser('other', 'Same name');
		$this->createUser('none', 'Same name');
		$gid = $this->createGroup('group', [$databaseMember]);

		$groupBackend = new DummyGroupBackend();
		$groupBackend->createGroup($gid);
		$groupBackend->addToGroup($otherMember, $gid);

		$this->assertEqualsCanonicalizing(
			[$databaseMember, $otherMember],
			array_keys($this->getManager([], [$groupBackend])->displayNamesInGroup($gid, 'same', 25)),
		);
	}

	public function testMemberFromOtherUserBackend(): void {
		$databaseMember = $this->createUser('db', 'Same name');
		$otherMember = $this->prefix . 'other';
		$gid = $this->createGroup('group', [$databaseMember, $otherMember]);

		$userBackend = new DummyUserBackend();
		$userBackend->createUser($otherMember, '');

		$this->assertEqualsCanonicalizing(
			[$databaseMember, $otherMember],
			array_keys($this->getManager([$userBackend])->displayNamesInGroup($gid, $this->prefix, 25)),
		);
	}
}
