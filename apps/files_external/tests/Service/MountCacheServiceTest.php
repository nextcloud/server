<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Tests\Service;

use OC\Files\Cache\CacheEntry;
use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\GlobalStoragesService;
use OCA\Files_External\Service\MountCacheService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\Event\UserMountAddedEvent;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\ITempManager;
use OCP\IUser;
use OCP\Server;
use OCP\User\Events\UserLoggedInEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
class MountCacheServiceTest extends TestCase {
	use UserTrait;

	private GlobalStoragesService $storagesService;
	private IUserMountCache $mountCache;
	private IUser $user;
	private IGroup $group;
	private ?StorageConfig $storage = null;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->storagesService = Server::get(GlobalStoragesService::class);
		$this->mountCache = Server::get(IUserMountCache::class);
		$this->user = $this->createUser('mountuser', 'password');
		$this->group = Server::get(IGroupManager::class)->createGroup('mountgroup');
		$this->group->addUser($this->user);
	}

	#[\Override]
	protected function tearDown(): void {
		if ($this->storage !== null) {
			$this->storagesService->removeStorage($this->storage->getId());
		}
		$this->mountCache->removeUserMounts($this->user);
		$this->mountCache->clear();
		$this->group->delete();
		parent::tearDown();
	}

	private function addStorage(array $applicableUsers, array $applicableGroups): void {
		$this->storage = $this->storagesService->addStorage($this->storagesService->createStorage(
			'/external',
			'local',
			'null::null',
			['datadir' => Server::get(ITempManager::class)->getTemporaryFolder()],
			null,
			$applicableUsers,
			$applicableGroups,
		));
		$this->mountCache->removeUserMounts($this->user);
	}

	/**
	 * @return list<int> Numeric ids of the storages that are registered after the login
	 */
	private function login(): array {
		$this->mountCache->clear();
		Server::get(MountCacheService::class)->handle(new UserLoggedInEvent($this->user, 'mountuser', null, true));
		$mounts = array_filter(
			$this->mountCache->getMountsForUser($this->user),
			fn (ICachedMountInfo $mount): bool => $mount->getMountPoint() === '/mountuser/files/external/' && $mount->getMountId() === $this->storage->getId(),
		);
		return array_values(array_map(static fn (ICachedMountInfo $mount): int => $mount->getStorageId(), $mounts));
	}

	#[TestWith([[], []])]
	#[TestWith([['mountuser'], []])]
	#[TestWith([[], ['mountgroup']])]
	public function testLoginRegistersMounts(array $applicableUsers, array $applicableGroups): void {
		$this->addStorage($applicableUsers, $applicableGroups);

		$this->assertCount(1, $this->login());
	}

	public function testLoginRegistersMountsOnlyOnce(): void {
		$this->addStorage([], ['mountgroup']);
		$added = 0;
		$listener = static function () use (&$added): void {
			$added++;
		};
		$eventDispatcher = Server::get(IEventDispatcher::class);
		$eventDispatcher->addListener(UserMountAddedEvent::class, $listener);

		$firstLogin = $this->login();
		$secondLogin = $this->login();

		$eventDispatcher->removeListener(UserMountAddedEvent::class, $listener);
		$this->assertCount(1, $firstLogin);
		$this->assertSame($firstLogin, $secondLogin);
		$this->assertSame(1, $added);
	}

	public function testLoginRegistersChangedStorage(): void {
		$this->addStorage([], ['mountgroup']);
		$previousStorages = $this->login();

		$this->storage->setBackendOption('datadir', Server::get(ITempManager::class)->getTemporaryFolder());
		$this->storage = $this->storagesService->updateStorage($this->storage);

		$this->assertCount(1, array_diff($this->login(), $previousStorages));
	}

	public function testLoginRegistersStorageWhoseRootIsGone(): void {
		$this->addStorage([], ['mountgroup']);
		[$storageId] = $this->login();
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		self::invokePrivate(Server::get(MountCacheService::class), 'storageRootCache')->clear();

		$this->login();
		$this->mountCache->clear();

		$this->assertSame('/mountuser/files/external/', $this->mountCache->getMountForPath($this->user, '/mountuser/files/external/file')->getMountPoint());
	}

	public function testLoginDoesNotHideMissingRoots(): void {
		$this->addStorage([], ['mountgroup']);
		$this->login();
		$missingRoot = new CacheEntry(['fileid' => PHP_INT_MAX, 'storage' => 1, 'path' => '']);
		$this->mountCache->addMount($this->user, '/mountuser/', $missingRoot, 'home');
		$this->mountCache->clear();
		Server::get(MountCacheService::class)->handle(new UserLoggedInEvent($this->user, 'mountuser', null, true));

		$this->expectException(NotFoundException::class);
		$this->mountCache->getMountForPath($this->user, '/mountuser/files');
	}
}
