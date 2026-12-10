<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Group;

use OC\Group\Database;
use OC\Group\Manager;
use OC\User\Manager as UserManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\SubGroupAddedEvent;
use OCP\Group\Events\SubGroupRemovedEvent;
use OCP\Group\Exception\CycleDetectedException;
use OCP\ICacheFactory;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Lock\NoopLockingProvider;
use OCP\Security\Ip\IRemoteAddress;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Integration test for nested-group membership resolution.
 *
 * Exercises the real OC\Group\Database backend against the real
 * OC\Group\Manager to verify transitive closure, caching, events, and
 * edge cleanup.
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class NestedGroupsTest extends TestCase {
	private Database $backend;
	/** @var UserManager&MockObject */
	private $userManager;
	/** @var IEventDispatcher&MockObject */
	private $dispatcher;
	/** @var LoggerInterface&MockObject */
	private $logger;
	/** @var ICacheFactory&MockObject */
	private $cacheFactory;
	/** @var IRemoteAddress&MockObject */
	private $remoteAddress;
	private Manager $manager;

	/** @var string[] */
	private array $createdGroups = [];

	protected function setUp(): void {
		parent::setUp();
		$this->backend = new Database();
		$this->userManager = $this->createMock(UserManager::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->remoteAddress = $this->createMock(IRemoteAddress::class);
		$this->remoteAddress->method('allowsAdminActions')->willReturn(true);

		$this->manager = new Manager(
			$this->userManager,
			$this->dispatcher,
			$this->logger,
			$this->cacheFactory,
			$this->remoteAddress,
			$this->createMock(IUserSession::class),
		);
		$this->manager->addBackend($this->backend);
	}

	protected function tearDown(): void {
		foreach ($this->createdGroups as $gid) {
			$this->backend->removeGroupEdges($gid);
			$this->backend->deleteGroup($gid);
		}
		parent::tearDown();
	}

	private function newGroup(string $prefix): string {
		$gid = $this->getUniqueID('nest_' . $prefix . '_');
		$this->backend->createGroup($gid);
		$this->createdGroups[] = $gid;
		return $gid;
	}

	private function mockUser(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	/** Map the userManager mock so get($uid) returns a mock whose getUID() === $uid. */
	private function userManagerReturnsIdentity(): void {
		$this->userManager->method('get')->willReturnCallback(
			fn (string $uid): IUser => $this->mockUser($uid),
		);
	}

	public function testGetUserEffectiveGroupIdsWalksAncestors(): void {
		$a = $this->newGroup('a');
		$b = $this->newGroup('b');
		$c = $this->newGroup('c');

		// Hierarchy: a -> b -> c (c is the leaf)
		$this->manager->addSubGroup($this->manager->get($a), $this->manager->get($b));
		$this->manager->addSubGroup($this->manager->get($b), $this->manager->get($c));

		$uid = 'nest_user_' . bin2hex(random_bytes(4));
		$this->backend->addToGroup($uid, $c);
		$this->userManagerReturnsIdentity();

		$effective = $this->manager->getUserEffectiveGroupIds($this->mockUser($uid));
		sort($effective);
		$expected = [$a, $b, $c];
		sort($expected);
		$this->assertSame($expected, $effective);
	}

	public function testDirectMembershipUnaffected(): void {
		$a = $this->newGroup('a');
		$b = $this->newGroup('b');
		$this->manager->addSubGroup($this->manager->get($a), $this->manager->get($b));

		$uid = 'nest_user_' . bin2hex(random_bytes(4));
		$this->backend->addToGroup($uid, $b);
		$this->userManagerReturnsIdentity();

		$direct = $this->manager->getUserGroupIds($this->mockUser($uid));
		$this->assertSame([$b], $direct);
	}

	public function testDiamondHierarchyDeduplicates(): void {
		// User in leaf L reachable via L -> M1 -> Top and L -> M2 -> Top.
		// Effective groups must include Top exactly once.
		$top = $this->newGroup('top');
		$m1 = $this->newGroup('m1');
		$m2 = $this->newGroup('m2');
		$leaf = $this->newGroup('leaf');
		$this->manager->addSubGroup($this->manager->get($top), $this->manager->get($m1));
		$this->manager->addSubGroup($this->manager->get($top), $this->manager->get($m2));
		$this->manager->addSubGroup($this->manager->get($m1), $this->manager->get($leaf));
		$this->manager->addSubGroup($this->manager->get($m2), $this->manager->get($leaf));

		$uid = 'nest_diamond_' . bin2hex(random_bytes(4));
		$this->backend->addToGroup($uid, $leaf);
		$this->userManagerReturnsIdentity();

		$effective = $this->manager->getUserEffectiveGroupIds($this->mockUser($uid));
		$this->assertSame(1, count(array_keys($effective, $top, true)));
		$this->assertContains($top, $effective);
		$this->assertContains($m1, $effective);
		$this->assertContains($m2, $effective);
		$this->assertContains($leaf, $effective);
		$this->assertCount(4, $effective);
	}

	public function testAddSubGroupDispatchesOnlySubGroupEvent(): void {
		$parent = $this->newGroup('parent');
		$child = $this->newGroup('child');
		$this->backend->addToGroup('nest_evt_' . bin2hex(random_bytes(4)), $child);
		$this->userManagerReturnsIdentity();

		$dispatched = [];
		$this->dispatcher->expects($this->atLeastOnce())
			->method('dispatchTyped')
			->willReturnCallback(function ($event) use (&$dispatched): void {
				$dispatched[] = $event;
			});

		$this->manager->addSubGroup(
			$this->manager->get($parent),
			$this->manager->get($child),
		);

		$this->assertCount(1, $dispatched);
		$this->assertInstanceOf(SubGroupAddedEvent::class, $dispatched[0]);
		$this->assertSame($parent, $dispatched[0]->getParent()->getGID());
		$this->assertSame($child, $dispatched[0]->getChild()->getGID());
	}

	public function testRemoveSubGroupDispatchesOnlySubGroupEvent(): void {
		$parent = $this->newGroup('parent');
		$child = $this->newGroup('child');
		$this->backend->addToGroup('nest_rm_' . bin2hex(random_bytes(4)), $child);
		$this->userManagerReturnsIdentity();

		$this->manager->addSubGroup(
			$this->manager->get($parent),
			$this->manager->get($child),
		);

		$dispatched = [];
		$this->dispatcher->expects($this->atLeastOnce())
			->method('dispatchTyped')
			->willReturnCallback(function ($event) use (&$dispatched): void {
				$dispatched[] = $event;
			});

		$this->manager->removeSubGroup(
			$this->manager->get($parent),
			$this->manager->get($child),
		);

		$this->assertCount(1, $dispatched);
		$this->assertInstanceOf(SubGroupRemovedEvent::class, $dispatched[0]);
		$this->assertSame($parent, $dispatched[0]->getParent()->getGID());
		$this->assertSame($child, $dispatched[0]->getChild()->getGID());
	}

	public function testCycleRejectedBetweenManagerEdges(): void {
		$a = $this->newGroup('a');
		$b = $this->newGroup('b');
		$this->manager->addSubGroup($this->manager->get($a), $this->manager->get($b));

		$this->expectException(CycleDetectedException::class);
		$this->manager->addSubGroup($this->manager->get($b), $this->manager->get($a));
	}

	public function testAddingExistingEdgeIsIdempotent(): void {
		$a = $this->newGroup('a');
		$b = $this->newGroup('b');
		$this->assertTrue(
			$this->manager->addSubGroup($this->manager->get($a), $this->manager->get($b))
		);
		$this->assertFalse(
			$this->manager->addSubGroup($this->manager->get($a), $this->manager->get($b))
		);
	}

	public function testGetGroupEffectiveDescendantIdsIncludesSelf(): void {
		$parent = $this->newGroup('p');
		$child = $this->newGroup('c');
		$this->manager->addSubGroup($this->manager->get($parent), $this->manager->get($child));

		$descendants = $this->manager->getGroupEffectiveDescendantIds($this->manager->get($parent));
		$this->assertContains($parent, $descendants);
		$this->assertContains($child, $descendants);
	}

	public function testCacheInvalidatedAfterRemoval(): void {
		$parent = $this->newGroup('parent');
		$child = $this->newGroup('child');
		$uid = 'nest_cache_' . bin2hex(random_bytes(4));
		$this->backend->addToGroup($uid, $child);
		$this->userManagerReturnsIdentity();

		$this->manager->addSubGroup($this->manager->get($parent), $this->manager->get($child));

		// Warm the cache
		$effectiveBefore = $this->manager->getUserEffectiveGroupIds($this->mockUser($uid));
		$this->assertContains($parent, $effectiveBefore);

		$this->manager->removeSubGroup($this->manager->get($parent), $this->manager->get($child));

		// After removal $parent must no longer appear in the effective set.
		$effectiveAfter = $this->manager->getUserEffectiveGroupIds($this->mockUser($uid));
		$this->assertNotContains($parent, $effectiveAfter);
		$this->assertContains($child, $effectiveAfter);
	}

	/**
	 * Verify that nesting does not leak transitive membership through any
	 * existing public API.  Every method an app could call to ask "which
	 * groups is this user in?" or "is this user in group X?" must still
	 * answer with direct memberships only.  Only the new opt-in
	 * `getUserEffectiveGroupIds()` returns the transitive closure.
	 *
	 * This guards against the concern that enabling nesting could silently
	 * grant unexpected access or data to apps that were never updated.
	 */
	public function testExistingApisReturnDirectMembershipsOnly(): void {
		// Build a 3-level hierarchy: top -> mid -> leaf
		$top = $this->newGroup('top');
		$mid = $this->newGroup('mid');
		$leaf = $this->newGroup('leaf');
		$this->manager->addSubGroup($this->manager->get($top), $this->manager->get($mid));
		$this->manager->addSubGroup($this->manager->get($mid), $this->manager->get($leaf));

		$uid = 'nest_api_' . bin2hex(random_bytes(4));
		$this->backend->addToGroup($uid, $leaf);
		$this->userManagerReturnsIdentity();

		$user = $this->mockUser($uid);

		// -- getUserGroupIds: direct only --------------------------------
		$directIds = $this->manager->getUserGroupIds($user);
		$this->assertSame([$leaf], $directIds,
			'getUserGroupIds() must return only the direct group, not ancestors');

		// -- getUserGroups: same contract, returns IGroup objects ---------
		$directGroups = $this->manager->getUserGroups($user);
		$directGroupIds = array_map(fn ($g) => $g->getGID(), $directGroups);
		$this->assertSame([$leaf], array_values($directGroupIds),
			'getUserGroups() must return only the direct group, not ancestors');

		// -- isInGroup: direct only --------------------------------------
		$this->assertTrue($this->manager->isInGroup($uid, $leaf),
			'isInGroup() must report true for the directly-joined group');
		$this->assertFalse($this->manager->isInGroup($uid, $mid),
			'isInGroup() must report false for an ancestor group the user did not directly join');
		$this->assertFalse($this->manager->isInGroup($uid, $top),
			'isInGroup() must report false for a transitive ancestor');

		// -- displayNamesInGroup: direct members only --------------------
		$namesInTop = $this->manager->displayNamesInGroup($top);
		$this->assertArrayNotHasKey($uid, $namesInTop,
			'displayNamesInGroup() must not include users from nested subgroups');
		$namesInLeaf = $this->manager->displayNamesInGroup($leaf);
		$this->assertArrayHasKey($uid, $namesInLeaf,
			'displayNamesInGroup() must still include direct members');

		// -- getUserEffectiveGroupIds: the only API that expands ---------
		$effective = $this->manager->getUserEffectiveGroupIds($user);
		sort($effective);
		$expected = [$leaf, $mid, $top];
		sort($expected);
		$this->assertSame($expected, $effective,
			'getUserEffectiveGroupIds() must return the full transitive closure');
	}

	public function testDirectChildListingIsShallow(): void {
		$top = $this->newGroup('top');
		$mid = $this->newGroup('mid');
		$leaf = $this->newGroup('leaf');
		$this->manager->addSubGroup($this->manager->get($top), $this->manager->get($mid));
		$this->manager->addSubGroup($this->manager->get($mid), $this->manager->get($leaf));

		$direct = $this->manager->getDirectChildGroupIds($top);
		$this->assertSame([$mid], $direct);
	}

	public function testAddGroupToGroupFailsWhileEdgeLockIsHeld(): void {
		$lockingProvider = Server::get(ILockingProvider::class);
		if ($lockingProvider instanceof NoopLockingProvider) {
			$this->markTestSkipped('File locking is disabled');
		}
		$parent = $this->newGroup('parent');
		$child = $this->newGroup('child');

		$lockingProvider->acquireLock('group_group', ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$this->backend->addGroupToGroup($child, $parent);
			$this->fail('Expected LockedException');
		} catch (LockedException) {
		} finally {
			$lockingProvider->releaseLock('group_group', ILockingProvider::LOCK_EXCLUSIVE);
		}

		$this->assertSame([], $this->backend->getChildGroups($parent));
		$this->assertTrue($this->backend->addGroupToGroup($child, $parent));
	}

	public function testGroupDeletedEventRemovesEdges(): void {
		$listeners = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('addListener')->willReturnCallback(
			function (string $eventName, callable $listener) use (&$listeners): void {
				$listeners[$eventName][] = $listener;
			},
		);
		$manager = new Manager(
			$this->userManager,
			$dispatcher,
			$this->logger,
			$this->cacheFactory,
			$this->remoteAddress,
			$this->createMock(IUserSession::class),
		);
		$manager->addBackend($this->backend);

		$top = $this->newGroup('top');
		$mid = $this->newGroup('mid');
		$leaf = $this->newGroup('leaf');
		$manager->addSubGroup($manager->get($top), $manager->get($mid));
		$manager->addSubGroup($manager->get($mid), $manager->get($leaf));
		$midGroup = $manager->get($mid);

		$this->assertNotEmpty($listeners[GroupDeletedEvent::class] ?? []);
		foreach ($listeners[GroupDeletedEvent::class] as $listener) {
			$listener(new GroupDeletedEvent($midGroup));
		}

		$this->assertSame([], $this->backend->getChildGroups($top));
		$this->assertSame([], $this->backend->getChildGroups($mid));
		$this->assertSame([], $this->backend->getParentGroupsBatch([$leaf])[$leaf]);
	}

	public function testBatchLookupsSpanMultipleChunks(): void {
		$parent = $this->newGroup('parent');
		$child = $this->newGroup('child');
		$this->backend->addGroupToGroup($child, $parent);

		$filler = [];
		for ($i = 0; $i < 1100; $i++) {
			$filler[] = 'nest_missing_' . $i;
		}

		$children = $this->backend->getChildGroupsBatch([...$filler, $parent]);
		$this->assertCount(1101, $children);
		$this->assertSame([$child], $children[$parent]);

		$parents = $this->backend->getParentGroupsBatch([...$filler, $child]);
		$this->assertCount(1101, $parents);
		$this->assertSame([$parent], $parents[$child]);
	}
}
