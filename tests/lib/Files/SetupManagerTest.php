<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files;

use OC\Files\Cache\CacheEntry;
use OC\Files\Cache\FileAccess;
use OC\Files\Config\MountProviderCollection;
use OC\Files\SetupManager;
use OC\Files\Storage\Storage;
use OC\Files\Storage\Wrapper\PermissionsMask;
use OC\Lockdown\LockdownManager;
use OC\Share20\ShareDisableChecker;
use OCP\App\IAppManager;
use OCP\Constants;
use OCP\Diagnostics\IEventLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IMountProvider;
use OCP\Files\Config\IPartialMountProvider;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Config\MountProviderArgs;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorageFactory;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SetupManagerTest extends TestCase {

	/**
	 * @var (object&\PHPUnit\Framework\MockObject\MockObject)|IUserManager|(IUserManager&object&\PHPUnit\Framework\MockObject\MockObject)|(IUserManager&\PHPUnit\Framework\MockObject\MockObject)|\PHPUnit\Framework\MockObject\MockObject
	 */
	private IUserManager&MockObject $userManager;
	private IUserMountCache&MockObject $userMountCache;
	private ICache&MockObject $cache;
	private FileAccess&MockObject $fileAccess;
	private MountProviderCollection&MockObject $mountProviderCollection;
	private IMountManager&MockObject $mountManager;
	private LockdownManager&MockObject $lockdownManager;
	private IStorageFactory&MockObject $storageFactory;
	private IUserSession&MockObject $userSession;
	private SetupManager $setupManager;
	private IUser&MockObject $user;
	private string $userId;
	private string $path;
	private string $mountPoint;
	private bool $canAccessFilesystem = true;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$eventLogger = $this->createMock(IEventLogger::class);
		$eventLogger->method('start');
		$eventLogger->method('end');

		$this->userManager = $this->createMock(IUserManager::class);
		$this->cache = $this->createMock(ICache::class);

		$this->userId = 'alice';
		$this->path = "/{$this->userId}/files/folder";
		$this->mountPoint = "{$this->path}/";

		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn($this->userId);
		$this->userManager->method('get')
			->with($this->userId)
			->willReturn($this->user);

		// avoid triggering full setup required check
		$this->cache->method('get')
			->with($this->userId)
			->willReturn(true);

		$this->mountProviderCollection = $this->createMock(MountProviderCollection::class);
		$this->mountManager = $this->createMock(IMountManager::class);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('addListener');
		$this->userMountCache = $this->createMock(IUserMountCache::class);
		$this->lockdownManager = $this->createMock(LockdownManager::class);
		$this->storageFactory = $this->createMock(IStorageFactory::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->expects($this->once())
			->method('createDistributed')
			->with('setupmanager::')
			->willReturn($this->cache);
		$logger = $this->createMock(LoggerInterface::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(false);
		$config->method('getSystemValueInt')->willReturnArgument(1);
		$shareDisableChecker = $this->createMock(ShareDisableChecker::class);
		$appManager = $this->createMock(IAppManager::class);
		$this->fileAccess = $this->createMock(FileAccess::class);

		$this->lockdownManager->method('canAccessFilesystem')->willReturnCallback(fn (): bool => $this->canAccessFilesystem);

		$this->setupManager = new SetupManager(
			$eventLogger,
			$this->mountProviderCollection,
			$this->mountManager,
			$this->userManager,
			$eventDispatcher,
			$this->userMountCache,
			$this->lockdownManager,
			$this->userSession,
			$cacheFactory,
			$logger,
			$config,
			$shareDisableChecker,
			$appManager,
			$this->fileAccess,
			$this->createMock(IAppConfig::class),
			$this->storageFactory,
		);
	}

	public static function tokenScopeMounts(): array {
		return [
			'user mount' => [Constants::PERMISSION_READ, '/user1/', Constants::PERMISSION_READ],
			'root mount stays writable' => [Constants::PERMISSION_READ, '/', null],
			'full access is not wrapped' => [Constants::PERMISSION_ALL, '/user1/', null],
		];
	}

	#[DataProvider('tokenScopeMounts')]
	public function testTokenScopeWrapper(int $filePermissions, string $mountPoint, ?int $expected): void {
		$wrappers = [];
		$this->storageFactory->method('addStorageWrapper')
			->willReturnCallback(function (string $name, callable $wrapper) use (&$wrappers) {
				$wrappers[$name] = $wrapper;
				return true;
			});
		$this->lockdownManager->method('filePermissions')->willReturn($filePermissions);
		$this->setupManager->setupRoot();

		$storage = $this->createMock(Storage::class);
		$storage->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$wrapped = $wrappers['token_scope']($mountPoint, $storage, $this->createMock(IMountPoint::class));
		if ($expected === null) {
			$this->assertSame($storage, $wrapped);
		} else {
			$this->assertInstanceOf(PermissionsMask::class, $wrapped);
			$this->assertSame($expected, $wrapped->getPermissions('files'));
		}
	}

	public function testTearDown(): void {
		$this->setupManager->tearDown();
	}

	public function testSetupForCurrentUserWithoutUserSetsUpRoot(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$rootMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getRootMounts')
			->willReturn([$rootMount]);
		$this->mountProviderCollection->expects($this->never())
			->method('getHomeMountForUser');
		$this->mountManager->expects($this->once())
			->method('addMount')
			->with($rootMount);

		$this->setupManager->setupForCurrentUser();
	}

	public function testSetupForCurrentUserWithUserSetsUpUser(): void {
		$this->userSession->method('getUser')->willReturn($this->user);
		$homeMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->with($this->user)
			->willReturn($homeMount);

		$this->setupManager->setupForCurrentUser();

		$this->assertTrue($this->setupManager->isSetupComplete($this->user));
	}

	/**
	 * Tests that a path is not set up twice for providers implementing
	 * IPartialMountProvider in setupForPath.
	 */
	public function testSetupForPathWithPartialProviderSkipsAlreadySetupPath(): void {
		$cachedMount = $this->getCachedMountInfo($this->mountPoint, 42);

		$this->userMountCache->expects($this->exactly(2))
			->method('getMountForPath')
			->with($this->user, $this->path)
			->willReturn($cachedMount);
		$this->userMountCache->expects($this->never())->method('registerMounts');
		$this->userMountCache->expects($this->never())->method('getMountsInPath');

		$this->fileAccess->expects($this->once())
			->method('getByFileId')
			->with(42)
			->willReturn($this->createMock(CacheEntry::class));

		$partialMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsFromProviderByPath')
			->with(
				SetupManagerTestPartialMountProvider::class,
				$this->path,
				false,
				$this->callback(function (array $args) use ($cachedMount) {
					$this->assertCount(1, $args);
					$this->assertInstanceOf(MountProviderArgs::class, $args[0]);
					$this->assertSame($cachedMount, $args[0]->mountInfo);
					return true;
				})
			)
			->willReturn([$partialMount]);

		$homeMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->willReturn($homeMount);

		$this->mountProviderCollection->expects($this->never())
			->method('getUserMountsForProviderClasses');

		$invokedCount = $this->exactly(2);
		$addMountExpectations = [
			1 => $homeMount,
			2 => $partialMount,
		];
		$this->mountManager->expects($invokedCount)
			->method('addMount')
			->willReturnCallback($this->getAddMountCheckCallback($invokedCount, $addMountExpectations));

		// setup called twice, provider should only be called once
		$this->setupManager->setupForPath($this->path, false);
		$this->setupManager->setupForPath($this->path, false);
	}

	#[TestWith([10, false])]
	#[TestWith([11, true])]
	public function testSetupForPathInHomeMountUsesCachedRootId(int $homeStorageId, bool $expectRootIdQuery): void {
		$cachedMount = $this->getCachedMountInfo("/{$this->userId}/", 42);
		$cachedMount->method('getStorageId')->willReturn(10);
		$this->userMountCache->method('getMountForPath')->willReturn($cachedMount);
		$this->fileAccess->method('getByFileId')->willReturn($this->createMock(CacheEntry::class));
		$this->mountProviderCollection->method('getUserMountsFromProviderByPath')->willReturn([]);

		$homeMount = $this->createMock(IMountPoint::class);
		$homeMount->method('getNumericStorageId')->willReturn($homeStorageId);
		$homeMount->expects($expectRootIdQuery ? $this->once() : $this->never())
			->method('getStorageRootId')
			->willReturn(42);
		$this->mountProviderCollection->method('getHomeMountForUser')->willReturn($homeMount);

		$this->setupManager->setupForPath($this->path, false);
	}

	#[TestWith([false, true])]
	#[TestWith([true, false])]
	public function testSetupForUserCreatesMissingFilesFolder(bool $hasFilesFolder, bool $expectCreation): void {
		$homeMount = $this->getHomeMountWithFilesFolder($hasFilesFolder, $expectCreation);
		$this->mountProviderCollection->method('getHomeMountForUser')->willReturn($homeMount);

		$this->setupManager->setupForUser($this->user);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testSetupForPathCreatesMissingFilesFolderAfterMountUpdate(bool $mountsUpdated): void {
		$cachedMount = $this->getCachedMountInfo("/{$this->userId}/", 42);
		$cachedMount->method('getStorageId')->willReturn(10);
		$this->userMountCache->method('getMountForPath')->willReturn($cachedMount);
		$this->fileAccess->method('getByFileId')->willReturn($this->createMock(CacheEntry::class));
		$homeMount = $this->getHomeMountWithFilesFolder(false, $mountsUpdated);
		$homeMount->method('getNumericStorageId')->willReturn(10);
		$this->mountProviderCollection->method('getHomeMountForUser')->willReturn($homeMount);
		if ($mountsUpdated) {
			(new \ReflectionProperty(SetupManager::class, 'usersMountsUpdated'))
				->setValue($this->setupManager, [$this->userId => true]);
		}

		$this->setupManager->setupForPath($this->path);
	}

	private function getHomeMountWithFilesFolder(bool $hasFilesFolder, bool $expectCreation): IMountPoint&MockObject {
		$storage = $this->createMock(Storage::class);
		$storage->method('file_exists')->with('files')->willReturn($hasFilesFolder);
		$storage->expects($expectCreation ? $this->once() : $this->never())
			->method('mkdir')
			->with('files');
		$homeMount = $this->createMock(IMountPoint::class);
		$homeMount->method('getStorage')->willReturn($storage);
		$homeMount->method('getStorageRootId')->willReturn(42);
		return $homeMount;
	}

	#[TestWith(['/'])]
	#[TestWith(['/files/'])]
	public function testSetupForPathUsesMountAddedDuringHomeSetup(string $previousMountPoint): void {
		$homeMount = $this->getCachedMountInfo("/{$this->userId}$previousMountPoint", 1);
		$addedMount = $this->getCachedMountInfo($this->mountPoint, 42);
		$this->userMountCache->method('getMountForPath')
			->willReturnOnConsecutiveCalls($homeMount, $addedMount);
		$this->fileAccess->method('getByFileId')
			->with(42)
			->willReturn($this->createMock(CacheEntry::class));

		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsFromProviderByPath')
			->with(SetupManagerTestPartialMountProvider::class, $this->path, false)
			->willReturn([$this->createMock(IMountPoint::class)]);

		$this->setupManager->setupForPath($this->path);
	}

	public function testSetupForPathSetsUpUserIfMountIsRemovedDuringHomeSetup(): void {
		$this->userMountCache->expects($this->exactly(2))
			->method('getMountForPath')
			->willReturnOnConsecutiveCalls($this->getCachedMountInfo($this->mountPoint, 42), $this->throwException(new NotFoundException()));

		$this->setupManager->setupForPath("{$this->path}/file");

		$this->assertTrue($this->setupManager->isSetupComplete($this->user));
	}

	#[TestWith([42, false])]
	#[TestWith([-1, true])]
	public function testSetupForPathSetsUpUserIfAMountIsNotScanned(int $rootId, bool $expectFullSetup): void {
		(new \ReflectionProperty(SetupManager::class, 'optimizeAuthoritativeProviders'))->setValue($this->setupManager, true);
		(new \ReflectionProperty(SetupManager::class, 'fullSetupRequired'))->setValue($this->setupManager, [$this->userId => true]);
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getStorageRootId')->willReturn($rootId);
		$mount->method('getMountPoint')->willReturn($this->mountPoint);
		$mount->method('getMountProvider')->willReturn(SetupManagerTestFullMountProvider::class);
		$this->mountManager->method('getAll')->willReturn([$this->mountPoint => $mount]);
		$this->mountProviderCollection->method('getProviders')->willReturn([new SetupManagerTestFullMountProvider()]);
		$this->mountProviderCollection->method('getUserMountsForProviderClasses')->willReturn([$mount]);
		$this->userMountCache->method('getMountForPath')
			->willReturn($this->getCachedMountInfo("/{$this->userId}/", 1, SetupManagerTestFullMountProvider::class));

		$this->cache->expects($expectFullSetup ? $this->never() : $this->once())->method('set');

		$this->setupManager->setupForPath($this->path);

		$this->assertSame($expectFullSetup, $this->setupManager->isSetupComplete($this->user));
	}

	public function testSetupForPathSetsUpWholeProviderAfterManyPaths(): void {
		$this->userMountCache->method('getMountForPath')
			->willReturnCallback(fn (IUser $user, string $path): ICachedMountInfo => $this->getCachedMountInfo($path . '/', 42));
		$this->fileAccess->method('getByFileId')->willReturn($this->createMock(CacheEntry::class));

		$this->mountProviderCollection->expects($this->exactly(10))
			->method('getUserMountsFromProviderByPath')
			->willReturn([]);
		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsForProviderClasses')
			->with($this->user, [SetupManagerTestPartialMountProvider::class])
			->willReturn([$this->createMock(IMountPoint::class)]);

		for ($i = 0; $i < 20; $i++) {
			$this->setupManager->setupForPath($this->path . $i);
		}
	}

	/**
	 * Tests that providers that are not implementing IPartialMountProvider are
	 * not set up more than once by setupForPath.
	 */
	public function testSetupForPathWithNonPartialProviderSkipsAlreadySetupProvider(): void {
		$cachedMount = $this->getCachedMountInfo($this->mountPoint, 42,
			IMountProvider::class);

		$this->userMountCache->expects($this->exactly(2))
			->method('getMountForPath')
			->with($this->user, $this->path)
			->willReturn($cachedMount);

		$this->userMountCache->expects($this->once())->method('registerMounts');
		$this->userMountCache->expects($this->never())->method('getMountsInPath');

		$providerMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsForProviderClasses')
			->with($this->user, [IMountProvider::class])
			->willReturn([$providerMount]);

		$homeMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->willReturn($homeMount);

		$invokedCount = $this->exactly(2);
		$addMountExpectations = [
			1 => $homeMount,
			2 => $providerMount,
		];
		$this->mountManager->expects($invokedCount)
			->method('addMount')
			->willReturnCallback($this->getAddMountCheckCallback($invokedCount, $addMountExpectations));

		// setup called twice, provider should only be called once
		$this->setupManager->setupForPath($this->path, false);
		$this->setupManager->setupForPath($this->path, false);
	}

	/**
	 * Tests that setupForPath does not instantiate already set up providers
	 * when called for the same path first with $withChildren set to true
	 * and then set to false.
	 */
	public function testSetupForPathWithChildrenAndNonPartialProviderSkipsAlreadySetupProvider(): void {
		$cachedMount = $this->getCachedMountInfo($this->mountPoint, 42, IMountProvider::class);
		$additionalCachedMount = $this->getCachedMountInfo($this->mountPoint . 'additional/', 43, SetupManagerTestFullMountProvider::class);

		$this->userMountCache->expects($this->exactly(2))
			->method('getMountForPath')
			->with($this->user, $this->path)
			->willReturn($cachedMount);

		$this->userMountCache->expects($this->once())->method('registerMounts');
		$this->userMountCache->expects($this->once())->method('getMountsInPath')
			->willReturn([$additionalCachedMount]);

		$mount = $this->createMock(IMountPoint::class);
		$additionalMount = $this->createMock(IMountPoint::class);

		$invokedCount = $this->exactly(2);
		$this->mountProviderCollection->expects($invokedCount)
			->method('getUserMountsForProviderClasses')
			->willReturnCallback(function (IUser $userArg, array $providersArg) use (
				$additionalMount,
				$mount,
				$invokedCount) {
				if ($invokedCount->numberOfInvocations() === 1) {
					$providers = [IMountProvider::class];
					$returnMounts = [$mount];
				} else {
					$providers = [SetupManagerTestFullMountProvider::class];
					$returnMounts = [$additionalMount];
				}

				$this->assertSame($this->user, $userArg);
				$this->assertSame($providersArg, $providers);

				return $returnMounts;
			});

		$homeMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->willReturn($homeMount);

		$invokedCount = $this->exactly(3);
		$addMountExpectations = [
			1 => $homeMount,
			2 => $mount,
			3 => $additionalMount,
		];
		$this->mountManager->expects($invokedCount)
			->method('addMount')
			->willReturnCallback($this->getAddMountCheckCallback($invokedCount, $addMountExpectations));

		// setup called twice, provider should only be called once
		$this->setupManager->setupForPath($this->path, true);
		$this->setupManager->setupForPath($this->path, false);
	}

	/**
	 * Tests that setupForPath does not set up child mounts again if a parent
	 * was set up with $withChildren set to true.
	 */
	public function testSetupForPathWithChildrenAndPartialProviderSkipsIfParentAlreadySetup():	void {
		$childPath = "{$this->path}/child";
		$childMountPoint = "{$childPath}/";

		$cachedMount = $this->getCachedMountInfo($this->mountPoint, 42);
		$cachedChildMount = $this->getCachedMountInfo($childMountPoint, 43);

		$invokedCount = $this->exactly(3);
		$this->userMountCache->expects($invokedCount)
			->method('getMountForPath')
			->willReturnCallback(function (IUser $userArg, string $pathArg) use (
				$cachedChildMount,
				$cachedMount,
				$childPath,
				$invokedCount) {
				if ($invokedCount->numberOfInvocations() === 1) {
					$expectedPath = $this->path;
					$returnMount = $cachedMount;
				} else {
					$expectedPath = $childPath;
					$returnMount = $cachedChildMount;
				}

				$this->assertSame($this->user, $userArg);
				$this->assertSame($expectedPath, $pathArg);

				return $returnMount;
			});

		$this->userMountCache->expects($this->never())->method('registerMounts');
		$this->userMountCache->expects($this->exactly(2))
			->method('getMountsInPath')
			->willReturn([$cachedChildMount]);

		$this->fileAccess->expects($this->once())
			->method('getByFileId')
			->with(42)
			->willReturn($this->createMock(CacheEntry::class));

		$this->fileAccess->expects($this->once())
			->method('getByFileIds')
			->with([43])
			->willReturn([43 => $this->createMock(CacheEntry::class)]);

		$partialMount = $this->createMock(IMountPoint::class);
		$partialChildMount = $this->createMock(IMountPoint::class);

		$invokedCount = $this->exactly(2);
		$this->mountProviderCollection->expects($invokedCount)
			->method('getUserMountsFromProviderByPath')
			->willReturnCallback(function (
				string $providerClass,
				string $pathArg,
				bool $forChildren,
				array $mountProviderArgs,
			) use (
				$cachedChildMount,
				$partialMount,
				$partialChildMount,
				$cachedMount,
				$invokedCount
			) {
				$expectedPath = $this->path;
				if ($invokedCount->numberOfInvocations() === 1) {
					// call for the parent
					$expectedCachedMount = $cachedMount;
					$mountPoints = [$partialMount];
					$expectedForChildren = false;
				} else {
					// call for the children
					$expectedCachedMount = $cachedChildMount;
					$mountPoints = [$partialChildMount];
					$expectedForChildren = true;
				}

				$this->assertSame(SetupManagerTestPartialMountProvider::class, $providerClass);
				$this->assertSame($expectedPath, $pathArg);
				$this->assertSame($expectedForChildren, $forChildren);
				$this->assertCount(1, $mountProviderArgs);
				$this->assertInstanceOf(MountProviderArgs::class, $mountProviderArgs[0]);
				$this->assertSame($expectedCachedMount, $mountProviderArgs[0]->mountInfo);

				return $mountPoints;
			});

		$homeMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->willReturn($homeMount);

		$this->mountProviderCollection->expects($this->never())
			->method('getUserMountsForProviderClasses');

		$invokedCount = $this->exactly(3);
		$addMountExpectations = [
			1 => $homeMount,
			2 => $partialMount,
			3 => $partialChildMount,
		];
		$this->mountManager->expects($invokedCount)
			->method('addMount')
			->willReturnCallback($this->getAddMountCheckCallback($invokedCount, $addMountExpectations));

		// once the setup for a path has been done with children, setup for sub
		// paths should not create the same new mounts again
		$this->setupManager->setupForPath($this->path, true);
		$this->setupManager->setupForPath($childPath, false);
		$this->setupManager->setupForPath($childPath, true);
	}

	public function testSetupForPathWithChildrenSetsUpUserIfAMountHasNoRoot(): void {
		$this->userMountCache->method('getMountForPath')
			->willReturn($this->getCachedMountInfo("/{$this->userId}/", 1, SetupManagerTestFullMountProvider::class));
		$this->userMountCache->method('getMountsInPath')
			->willReturn([$this->getCachedMountInfo("{$this->path}/share/", 42), $this->getCachedMountInfo("{$this->path}/unavailable/", -1)]);
		$this->fileAccess->method('getByFileIds')->willReturn([42 => $this->createMock(CacheEntry::class)]);
		$this->mountProviderCollection->expects($this->once())
			->method('addMountForUser')
			->willReturnCallback(function (IUser $user, IMountManager $mountManager, callable $providerFilter): array {
				$this->assertTrue($providerFilter(SetupManagerTestFullMountProvider::class));
				$this->assertTrue($providerFilter(SetupManagerTestPartialMountProvider::class));
				return [];
			});

		$this->setupManager->setupForPath($this->path, true);

		$this->assertTrue($this->setupManager->isSetupComplete($this->user));
	}

	public function testSetupForPathWithChildrenDoesNotCoverOtherFolders(): void {
		$otherPath = "/{$this->userId}/files/other/share";
		$homeMount = $this->getCachedMountInfo("/{$this->userId}/", 1, SetupManagerTestFullMountProvider::class);
		$childMount = $this->getCachedMountInfo("{$this->path}/share/", 42);
		$otherMount = $this->getCachedMountInfo("$otherPath/", 43);
		$this->userMountCache->method('getMountForPath')
			->willReturnCallback(fn (IUser $user, string $path): ICachedMountInfo => $path === $otherPath ? $otherMount : $homeMount);
		$this->userMountCache->method('getMountsInPath')->willReturn([$childMount]);
		$this->fileAccess->method('getByFileIds')->willReturn([42 => $this->createMock(CacheEntry::class)]);
		$this->fileAccess->method('getByFileId')->willReturn($this->createMock(CacheEntry::class));

		$setupPaths = [];
		$this->mountProviderCollection->method('getUserMountsFromProviderByPath')
			->willReturnCallback(function (string $provider, string $path) use (&$setupPaths): array {
				$setupPaths[] = $path;
				return [];
			});

		$this->setupManager->setupForPath($this->path, true);
		$this->setupManager->setupForPath($otherPath);

		$this->assertSame([$this->path, $otherPath], $setupPaths);
	}

	/**
	 * Tests that when called twice setupForPath does not set up mounts from
	 * providers implementing IPartialMountProviders or IMountProvider.
	 */
	public function testSetupForPathHandlesPartialAndFullProvidersWithChildren(): void {
		$parentPartialCachedMount = $this->getCachedMountInfo($this->mountPoint, 42);
		$childCachedPartialMount = $this->getCachedMountInfo("{$this->mountPoint}partial/", 43);
		$childCachedFullMount = $this->getCachedMountInfo("{$this->mountPoint}full/", 44, SetupManagerTestFullMountProvider::class);

		$this->userMountCache->expects($this->exactly(2))
			->method('getMountForPath')
			->with($this->user, $this->path)
			->willReturn($parentPartialCachedMount);
		$this->userMountCache->expects($this->exactly(2))
			->method('getMountsInPath')
			->with($this->user, $this->path)
			->willReturn([$childCachedPartialMount, $childCachedFullMount]);

		$homeMount = $this->createMock(IMountPoint::class);
		$parentPartialMount = $this->createMock(IMountPoint::class);
		$childPartialMount = $this->createMock(IMountPoint::class);
		$childFullProviderMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->willReturn($homeMount);

		$this->userMountCache->expects($this->once())
			->method('registerMounts')
			->with(
				$this->user, [$childFullProviderMount],
				[SetupManagerTestFullMountProvider::class],
			);

		$this->fileAccess->expects($this->once())
			->method('getByFileId')
			->with(42)
			->willReturn($this->createMock(CacheEntry::class));
		$childMetadata = $this->createMock(CacheEntry::class);
		$this->fileAccess->expects($this->once())
			->method('getByFileIds')
			->with([43])
			->willReturn([43 => $childMetadata]);

		$invokedCount = $this->exactly(2);
		$this->mountProviderCollection->expects($invokedCount)
			->method('getUserMountsFromProviderByPath')
			->willReturnCallback(function (string $providerClass, string $pathArg, bool $forChildren, array $mountProviderArgs) use (
				$childCachedPartialMount,
				$childPartialMount,
				$parentPartialMount,
				$parentPartialCachedMount,
				$invokedCount) {
				$expectedPath = $this->path;
				if ($invokedCount->numberOfInvocations() === 1) {
					// call for the parent
					$expectedCachedMount = $parentPartialCachedMount;
					$mountPoints = [$parentPartialMount];
					$expectedForChildren = false;
				} else {
					// call for the children
					$expectedCachedMount = $childCachedPartialMount;
					$mountPoints = [$childPartialMount];
					$expectedForChildren = true;
				}

				$this->assertSame(SetupManagerTestPartialMountProvider::class, $providerClass);
				$this->assertSame($expectedPath, $pathArg);
				$this->assertSame($expectedForChildren, $forChildren);
				$this->assertCount(1, $mountProviderArgs);
				$this->assertInstanceOf(MountProviderArgs::class, $mountProviderArgs[0]);
				$this->assertSame($expectedCachedMount, $mountProviderArgs[0]->mountInfo);

				return $mountPoints;
			});

		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsForProviderClasses')
			->with($this->user, [SetupManagerTestFullMountProvider::class])
			->willReturn([$childFullProviderMount]);

		$invokedCount = $this->exactly(4);
		$addMountExpectations = [
			1 => $homeMount,
			2 => $childFullProviderMount,
			3 => $parentPartialMount,
			4 => $childPartialMount,
		];
		$this->mountManager->expects($invokedCount)
			->method('addMount')
			->willReturnCallback($this->getAddMountCheckCallback($invokedCount, $addMountExpectations));

		// call twice to test that providers and mounts are only called once
		$this->setupManager->setupForPath($this->path, true);
		$this->setupManager->setupForPath($this->path, true);
	}

	public function testSetupForUserResetsUserPaths(): void {
		$cachedMount = $this->getCachedMountInfo($this->mountPoint, 42);

		$this->userMountCache->expects($this->once())
			->method('getMountForPath')
			->with($this->user, $this->path)
			->willReturn($cachedMount);
		$this->userMountCache->expects($this->never())
			->method('getMountsInPath');

		$this->fileAccess->expects($this->once())
			->method('getByFileId')
			->with(42)
			->willReturn($this->createMock(CacheEntry::class));

		$partialMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsFromProviderByPath')
			->with(
				SetupManagerTestPartialMountProvider::class,
				$this->path,
				false,
				$this->callback(function (array $args) use ($cachedMount) {
					$this->assertCount(1, $args);
					$this->assertInstanceOf(MountProviderArgs::class,
						$args[0]);
					$this->assertSame($cachedMount, $args[0]->mountInfo);
					return true;
				})
			)
			->willReturn([$partialMount]);

		$homeMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->willReturn($homeMount);
		$this->mountProviderCollection->expects($this->never())
			->method('getUserMountsForProviderClasses');

		$invokedCount = $this->exactly(2);
		$addMountExpectations = [
			1 => $homeMount,
			2 => $partialMount,
		];
		$this->mountManager->expects($invokedCount)
			->method('addMount')
			->willReturnCallback($this->getAddMountCheckCallback($invokedCount,
				$addMountExpectations));

		// setting up for $path but then for user should remove the setup path
		$this->setupManager->setupForPath($this->path, false);

		// note that only the mount known by SetupManrger is removed not the
		// home mount, because MountManager is mocked
		$this->mountManager->expects($this->once())
			->method('removeMount')
			->with($this->mountPoint);

		$this->setupManager->setupForUser($this->user);
	}

	/**
	 * Tests that after a path is setup by a
	 */
	public function testSetupForProviderResetsUserProviderPaths(): void {
		$cachedMount = $this->getCachedMountInfo($this->mountPoint, 42);

		$this->userMountCache->expects($this->once())
			->method('getMountForPath')
			->with($this->user, $this->path)
			->willReturn($cachedMount);
		$this->userMountCache->expects($this->never())
			->method('getMountsInPath');

		$this->fileAccess->expects($this->once())
			->method('getByFileId')
			->with(42)
			->willReturn($this->createMock(CacheEntry::class));

		$partialMount = $this->createMock(IMountPoint::class);
		$partialMount->expects($this->once())->method('getMountProvider')
			->willReturn(SetupManagerTestFullMountProvider::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsFromProviderByPath')
			->with(
				SetupManagerTestPartialMountProvider::class,
				$this->path,
				false,
				$this->callback(function (array $args) use ($cachedMount) {
					$this->assertCount(1, $args);
					$this->assertInstanceOf(MountProviderArgs::class,
						$args[0]);
					$this->assertSame($cachedMount, $args[0]->mountInfo);
					return true;
				})
			)
			->willReturn([$partialMount]);

		$homeMount = $this->createMock(IMountPoint::class);

		$this->mountProviderCollection->expects($this->once())
			->method('getHomeMountForUser')
			->willReturn($homeMount);

		$invokedCount = $this->exactly(2);
		$addMountExpectations = [
			1 => $homeMount,
			2 => $partialMount,
		];
		$this->mountManager->expects($invokedCount)
			->method('addMount')
			->willReturnCallback($this->getAddMountCheckCallback($invokedCount,
				$addMountExpectations));
		$this->mountManager->method('getAll')
			->willReturn([$this->mountPoint => $partialMount]);

		// setting up for $path but then for user should remove the setup path
		$this->setupManager->setupForPath($this->path, false);

		// note that only the mount known by SetupManrger is removed not the
		// home mount, because MountManager is mocked
		$this->mountManager->expects($this->once())
			->method('removeMount')
			->with($this->mountPoint);

		$this->mountProviderCollection->expects($this->once())
			->method('getUserMountsForProviderClasses')
			->with($this->user, [SetupManagerTestFullMountProvider::class]);

		$this->setupManager->setupForProvider($this->path,
			[SetupManagerTestFullMountProvider::class]);
	}

	public function testSetupForProviderWithoutFilesystemAccess(): void {
		$this->canAccessFilesystem = false;

		$this->mountProviderCollection->expects($this->never())
			->method('getUserMountsForProviderClasses');

		$this->setupManager->setupForProvider($this->path,
			[SetupManagerTestFullMountProvider::class]);

		$this->assertTrue($this->setupManager->isSetupComplete($this->user));
	}

	private function getAddMountCheckCallback(InvokedCount $invokedCount, $expectations): \Closure {
		return function (IMountPoint $actualMount) use ($invokedCount, $expectations): void {
			$expectedMount = $expectations[$invokedCount->numberOfInvocations()] ?? null;
			$this->assertSame($expectedMount, $actualMount);
		};
	}

	public function getCachedMountInfo(string $mountPoint, int $rootId, string $providerClass = SetupManagerTestPartialMountProvider::class): ICachedMountInfo&MockObject {
		$cachedMount = $this->createMock(ICachedMountInfo::class);
		$cachedMount->method('getMountProvider')->willReturn($providerClass);
		$cachedMount->method('getMountPoint')->willReturn($mountPoint);
		$cachedMount->method('getRootId')->willReturn($rootId);

		return $cachedMount;
	}
}

class SetupManagerTestPartialMountProvider implements IPartialMountProvider {
	#[\Override]
	public function getMountsForUser(IUser $user, IStorageFactory $loader): array {
		return [];
	}

	#[\Override]
	public function getMountsForPath(string $path, bool $forChildren, array $mountProviderArgs, IStorageFactory $loader): array {
		return [];
	}
}

class SetupManagerTestFullMountProvider implements IMountProvider {
	#[\Override]
	public function getMountsForUser(IUser $user, IStorageFactory $loader): array {
		return [];
	}
}
