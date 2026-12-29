<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files;

use OC\Files\Cache\FileAccess;
use OC\Files\Config\MountProviderCollection;
use OC\Files\Mount\HomeMountPoint;
use OC\Files\Mount\MountPoint;
use OC\Files\Storage\Common;
use OC\Files\Storage\Wrapper\Availability;
use OC\Files\Storage\Wrapper\Encoding;
use OC\Files\Storage\Wrapper\PermissionsMask;
use OC\Files\Storage\Wrapper\Quota;
use OC\Lockdown\Filesystem\NullStorage;
use OC\Lockdown\LockdownManager;
use OC\ServerNotAvailableException;
use OC\Share20\ShareDisableChecker;
use OC_Hook;
use OCP\App\IAppManager;
use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Diagnostics\IEventLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IAuthoritativeMountProvider;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IHomeMountProvider;
use OCP\Files\Config\IMountProvider;
use OCP\Files\Config\IPartialMountProvider;
use OCP\Files\Config\IRootMountProvider;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Config\MountProviderArgs;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\FilesystemTornDownEvent;
use OCP\Files\Events\UserHomeSetupEvent;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IExternalMountPoint;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\ISharedMountPoint;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IStorageFactory;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\HintException;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\Events\ShareCreatedEvent;
use Override;
use Psr\Log\LoggerInterface;
use function array_key_exists;
use function count;
use function dirname;
use function in_array;

class SetupManager implements ISetupManager {
	private bool $rootSetup = false;
	// List of users for which at least one mount is setup
	private array $setupUsers = [];
	// List of users for which all mounts are setup
	private array $setupUsersComplete = [];
	// List of users for which we've already refreshed the non-authoritative mounts
	private array $usersMountsUpdated = [];
	/**
	 * An array of provider classes that have been set up, indexed by UserUID.
	 *
	 * @var array<string, class-string<IMountProvider>[]>
	 */
	private array $setupUserMountProviders = [];
	/**
	 * An array of paths that have already been set up
	 *
	 * @var array<string, int>
	 */
	private array $setupMountProviderPaths = [];
	/**
	 * Number of mounts that were set up one by one, per user and provider
	 *
	 * @var array<string, array<string, int>>
	 */
	private array $partialSetupCounts = [];
	private ICache $cache;
	private bool $listeningForProviders;
	private array $fullSetupRequired = [];
	private bool $setupBuiltinWrappersDone = false;
	private bool $forceFullSetup;
	private bool $optimizeAuthoritativeProviders;
	private const int SETUP_WITH_CHILDREN = 1;
	private const int SETUP_WITHOUT_CHILDREN = 0;
	private const int MAX_PARTIAL_SETUPS = 10;

	private bool $updatingProviders = false;

	public function __construct(
		private IEventLogger $eventLogger,
		private MountProviderCollection $mountProviderCollection,
		private IMountManager $mountManager,
		private IUserManager $userManager,
		private IEventDispatcher $eventDispatcher,
		private IUserMountCache $userMountCache,
		private LockdownManager $lockdownManager,
		private IUserSession $userSession,
		ICacheFactory $cacheFactory,
		private LoggerInterface $logger,
		private IConfig $config,
		private ShareDisableChecker $shareDisableChecker,
		private IAppManager $appManager,
		private FileAccess $fileAccess,
		private IAppConfig $appConfig,
		private IStorageFactory $storageFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('setupmanager::');
		$this->listeningForProviders = false;
		$this->forceFullSetup = $this->config->getSystemValueBool('debug.force-full-fs-setup');
		$this->optimizeAuthoritativeProviders = $this->config->getSystemValueBool('debug.optimize-authoritative-providers', true);

		$this->setupListeners();
	}

	private function isSetupStarted(IUser $user): bool {
		return in_array($user->getUID(), $this->setupUsers, true);
	}

	#[Override]
	public function isSetupComplete(IUser $user): bool {
		return in_array($user->getUID(), $this->setupUsersComplete, true);
	}

	/**
	 * Checks if a path has been cached either directly or through a full setup
	 * of one of its parents.
	 */
	private function isPathSetup(string $path): bool {
		// if the exact path was already setup with or without children
		if (array_key_exists($path, $this->setupMountProviderPaths)) {
			return true;
		}

		// or if any of the ancestors was fully setup
		while (($path = dirname($path)) !== '/') {
			$setupPath = $this->setupMountProviderPaths[$path . '/'] ?? null;
			if ($setupPath === self::SETUP_WITH_CHILDREN) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param IMountPoint[] $existingMounts
	 */
	private function setupBuiltinWrappers(array $existingMounts): void {
		if ($this->setupBuiltinWrappersDone) {
			return;
		}
		$this->setupBuiltinWrappersDone = true;

		// load all filesystem apps before, so no setup-hook gets lost
		$this->appManager->loadApps(['filesystem']);

		$this->storageFactory->addStorageWrapper('mount_options', function (string $mountPoint, IStorage $storage, IMountPoint $mount): IStorage {
			if ($storage->instanceOfStorage(Common::class)) {
				$options = array_merge($mount->getOptions(), ['mount_point' => $mountPoint]);
				$storage->setMountOptions($options);
			}
			return $storage;
		}, 50, $existingMounts);

		$reSharingEnabled = $this->appConfig->getValueBool('core', 'shareapi_allow_resharing', true);
		$user = $this->userSession->getUser();
		$sharingEnabledForUser = $user ? !$this->shareDisableChecker->sharingDisabledForUser($user->getUID()) : true;
		$this->storageFactory->addStorageWrapper(
			'sharing_mask',
			function ($mountPoint, IStorage $storage, IMountPoint $mount) use ($reSharingEnabled, $sharingEnabledForUser) {
				$sharingEnabledForMount = $mount->getOption('enable_sharing', true);
				$isShared = $mount instanceof ISharedMountPoint;
				if (!$sharingEnabledForMount || !$sharingEnabledForUser || (!$reSharingEnabled && $isShared)) {
					return new PermissionsMask([
						'storage' => $storage,
						'mask' => Constants::PERMISSION_ALL - Constants::PERMISSION_SHARE,
					]);
				}
				return $storage;
			}, 50, $existingMounts);

		// install storage availability wrapper, before most other wrappers
		$this->storageFactory->addStorageWrapper(Availability::class, function (string $mountPoint, IStorage $storage, IMountPoint $mount) {
			$externalMount = $mount instanceof IExternalMountPoint;
			if ($externalMount && !$storage->isLocal()) {
				return new Availability(['storage' => $storage]);
			}
			return $storage;
		}, 50, $existingMounts);

		$this->storageFactory->addStorageWrapper(Encoding::class, function (string $mountPoint, IStorage $storage, IMountPoint $mount) {
			if ($mount->getOption('encoding_compatibility', false) && !$mount instanceof ISharedMountPoint) {
				return new Encoding(['storage' => $storage]);
			}
			return $storage;
		}, 50, $existingMounts);

		$this->storageFactory->addStorageWrapper('readonly', function (string $mountPoint, IStorage $storage, IMountPoint $mount) {
			/*
			 * Do not allow any operations that modify the storage
			 */
			if ($mount->getOption('readonly', false)) {
				return new PermissionsMask([
					'storage' => $storage,
					'mask' => Constants::PERMISSION_ALL & ~(
						Constants::PERMISSION_UPDATE
						| Constants::PERMISSION_CREATE
						| Constants::PERMISSION_DELETE
					),
				]);
			}
			return $storage;
		}, 50, $existingMounts);

		$this->storageFactory->addStorageWrapper('token_scope', function (string $mountPoint, IStorage $storage, IMountPoint $mount) {
			// The root mount holds appdata, which reading also writes to (previews)
			if ($mountPoint === '/') {
				return $storage;
			}
			$permissions = $this->lockdownManager->filePermissions();
			if ($permissions === Constants::PERMISSION_ALL) {
				return $storage;
			}
			return new PermissionsMask([
				'storage' => $storage,
				'mask' => $permissions,
			]);
		}, 50, $existingMounts);
	}

	/**
	 * Some wrapper are inited after BeforeFileSystemSetupEvent, to permit
	 * custom apps to preventively register their own handler
	 *
	 * @param IMountPoint[] $existingMounts
	 */
	private function setupCustomizableWrappers(array $existingMounts): void {
		$quotaIncludeExternal = $this->config->getSystemValue('quota_include_external_storage', false);
		$this->storageFactory->addStorageWrapper(Quota::class, function ($mountPoint, $storage, IMountPoint $mount) use ($quotaIncludeExternal) {
			// set up quota for home storages, even for other users
			// which can happen when using sharing
			if ($mount instanceof HomeMountPoint) {
				$user = $mount->getUser();
				return new Quota(['storage' => $storage, 'quotaCallback' => function () use ($user) {
					return $user->getQuotaBytes();
				}, 'root' => 'files', 'include_external_storage' => $quotaIncludeExternal, 'user' => $user]);
			}

			return $storage;
		}, 50, $existingMounts);
	}

	/**
	 * Update the cached mounts for all non-authoritative mount providers for a user.
	 *
	 * @return bool false if there are mounts that can't be found through the mount cache
	 */
	private function updateNonAuthoritativeProviders(IUser $user): bool {
		if (isset($this->usersMountsUpdated[$user->getUID()])) {
			return true;
		}

		// prevent recursion loop from when getting mounts from providers ends up setting up the filesystem
		if ($this->updatingProviders) {
			return true;
		}
		$this->updatingProviders = true;

		$providers = $this->mountProviderCollection->getProviders();
		$nonAuthoritativeProviders = array_filter(
			$providers,
			fn (IMountProvider $provider) => !(
				$provider instanceof IAuthoritativeMountProvider
				|| $provider instanceof IRootMountProvider
				|| $provider instanceof IHomeMountProvider
			)
		);
		$providerNames = array_map(fn (IMountProvider $provider) => get_class($provider), $nonAuthoritativeProviders);
		$mounts = $this->mountProviderCollection->getUserMountsForProviderClasses($user, $providerNames);
		$this->userMountCache->registerMounts($user, $mounts, $providerNames);

		$this->usersMountsUpdated[$user->getUID()] = true;
		$this->updatingProviders = false;
		return $this->canCacheMounts($mounts);
	}

	/**
	 * Mounts without a scanned root are not part of the mount cache
	 *
	 * @param IMountPoint[] $mounts
	 */
	private function canCacheMounts(array $mounts): bool {
		return array_all($mounts, static fn (IMountPoint $mount): bool => $mount->getStorageRootId() !== -1);
	}

	#[Override]
	public function setupForUser(IUser $user): void {
		if ($this->isSetupComplete($user)) {
			return;
		}
		$this->setupUsersComplete[] = $user->getUID();

		$this->eventLogger->start('fs:setup:user:full', 'Setup full filesystem for user');

		$this->dropPartialMountsForUser($user);

		$this->setupUserMountProviders[$user->getUID()] ??= [];
		$previouslySetupProviders = $this->setupUserMountProviders[$user->getUID()];

		$this->setupForUserWith($user, function () use ($user): void {
			$this->mountProviderCollection->addMountForUser($user, $this->mountManager, function (
				string $providerClass,
			) use ($user) {
				return !in_array($providerClass, $this->setupUserMountProviders[$user->getUID()], true);
			});
		});
		$this->afterUserFullySetup($user, $previouslySetupProviders);
		$this->eventLogger->end('fs:setup:user:full');
	}

	/**
	 * Part of the user setup that is run only once per user.
	 *
	 * @param ICachedMountInfo|null $cachedHomeMount the home mount from the mount cache, if already loaded
	 */
	private function oneTimeUserSetup(IUser $user, ?ICachedMountInfo $cachedHomeMount = null): void {
		if ($this->isSetupStarted($user)) {
			return;
		}
		$this->setupUsers[] = $user->getUID();

		$this->setupRoot();

		$this->eventLogger->start('fs:setup:user:onetime', 'Onetime filesystem for user');

		$mounts = $this->mountManager->getAll();
		$this->setupBuiltinWrappers($mounts);

		// TODO remove hook
		$prevLogging = Filesystem::logWarningWhenAddingStorageWrapper(false);
		OC_Hook::emit('OC_Filesystem', 'preSetup', ['user' => $user->getUID()]);

		$event = new BeforeFileSystemSetupEvent($user);
		$this->eventDispatcher->dispatchTyped($event);
		Filesystem::logWarningWhenAddingStorageWrapper($prevLogging);

		$storageWrappers = $event->getStorageWrappers();
		if ($storageWrappers !== []) {
			foreach ($storageWrappers as $wrapperName => $wrapper) {
				$this->storageFactory->addStorageWrapper($wrapperName, $wrapper['callable'], $wrapper['priority'], $mounts);
			}
		}

		$this->setupCustomizableWrappers($mounts);

		$userDir = '/' . $user->getUID() . '/files';

		Filesystem::initInternal($userDir);

		if ($this->lockdownManager->canAccessFilesystem()) {
			$this->eventLogger->start('fs:setup:user:home', 'Setup home filesystem for user');
			// home mounts are handled separate since we need to ensure this is mounted before we call the other mount providers
			$homeMount = $this->mountProviderCollection->getHomeMountForUser($user);
			$this->mountManager->addMount($homeMount);

			// A cached home mount of the same storage has a root, which spares the query for it
			$isHomeScanned = $cachedHomeMount !== null
				&& $cachedHomeMount->getStorageId() === $homeMount->getNumericStorageId()
				&& $cachedHomeMount->getRootId() > 0;
			if (!$isHomeScanned && $homeMount->getStorageRootId() === -1) {
				$this->eventLogger->start('fs:setup:user:home:scan', 'Scan home filesystem for user');
				$homeMount->getStorage()->mkdir('');
				$homeMount->getStorage()->getScanner()->scan('');
				$this->eventLogger->end('fs:setup:user:home:scan');
			}
			$this->ensureFilesFolder($user, $homeMount, $isHomeScanned);
			$this->eventLogger->end('fs:setup:user:home');

			$event = new UserHomeSetupEvent($user, $homeMount);
			$this->eventDispatcher->dispatchTyped($event);
		} else {
			$this->mountManager->addMount(new MountPoint(
				new NullStorage([]),
				'/' . $user->getUID()
			));
			$this->mountManager->addMount(new MountPoint(
				new NullStorage([]),
				'/' . $user->getUID() . '/files'
			));
			$this->setupUsersComplete[] = $user->getUID();
		}

		$this->listenForNewMountProviders();

		$this->eventLogger->end('fs:setup:user:onetime');
	}

	/**
	 * Creates the files folder of a home storage that does not have one yet.
	 *
	 * A home mount from the mount cache is only checked when the cached mounts
	 * of the user were updated in the same request.
	 */
	private function ensureFilesFolder(IUser $user, IMountPoint $homeMount, bool $isHomeCached): void {
		if ($isHomeCached && !isset($this->usersMountsUpdated[$user->getUID()])) {
			return;
		}

		$storage = $homeMount->getStorage();
		if ($storage !== null && !$storage->file_exists('files')) {
			$storage->mkdir('files');
		}
	}

	/**
	 * Final housekeeping after a user has been fully setup
	 */
	private function afterUserFullySetup(IUser $user, array $previouslySetupProviders): void {
		$this->eventLogger->start('fs:setup:user:full:post', 'Housekeeping after user is setup');
		$userRoot = '/' . $user->getUID() . '/';
		$mounts = $this->mountManager->getAll();
		$mounts = array_filter($mounts, function (IMountPoint $mount) use ($userRoot) {
			return str_starts_with($mount->getMountPoint(), $userRoot);
		});
		$allProviders = array_map(function (IMountProvider|IHomeMountProvider|IRootMountProvider $provider) {
			return get_class($provider);
		}, array_merge(
			$this->mountProviderCollection->getProviders(),
			$this->mountProviderCollection->getHomeProviders(),
			$this->mountProviderCollection->getRootProviders(),
		));
		$newProviders = array_diff($allProviders, $previouslySetupProviders);
		$mounts = array_filter($mounts, function (IMountPoint $mount) use ($previouslySetupProviders) {
			return !in_array($mount->getMountProvider(), $previouslySetupProviders, true);
		});
		$this->registerMounts($user, $mounts, $newProviders);

		$nonAuthoritativeMounts = array_filter($mounts, static fn (IMountPoint $mount): bool => !is_a($mount->getMountProvider(), IAuthoritativeMountProvider::class, true));
		if ($this->canCacheMounts($nonAuthoritativeMounts)) {
			$this->markUserMountsCached($user);
		}
		$this->eventLogger->end('fs:setup:user:full:post');
	}

	private function markUserMountsCached(IUser $user): void {
		$cacheDuration = $this->config->getSystemValueInt('fs_mount_cache_duration', 5 * 60);
		if ($cacheDuration > 0) {
			$this->cache->set($user->getUID(), true, $cacheDuration);
			$this->fullSetupRequired[$user->getUID()] = false;
		}
	}

	/**
	 * Executes the one-time user setup and, if the user can access the
	 * filesystem, executes $mountCallback.
	 *
	 * @throws HintException
	 * @throws ServerNotAvailableException
	 * @see self::oneTimeUserSetup()
	 */
	private function setupForUserWith(IUser $user, callable $mountCallback): void {
		$this->oneTimeUserSetup($user);

		if ($this->lockdownManager->canAccessFilesystem()) {
			$mountCallback();
		}
		$this->eventLogger->start('fs:setup:user:post-init-mountpoint', 'post_initMountPoints legacy hook');
		\OC_Hook::emit('OC_Filesystem', 'post_initMountPoints', ['user' => $user->getUID()]);
		$this->eventLogger->end('fs:setup:user:post-init-mountpoint');

		$userDir = '/' . $user->getUID() . '/files';
		$this->eventLogger->start('fs:setup:user:setup-hook', 'setup legacy hook');
		OC_Hook::emit('OC_Filesystem', 'setup', ['user' => $user->getUID(), 'user_dir' => $userDir]);
		$this->eventLogger->end('fs:setup:user:setup-hook');
	}

	/**
	 * Set up the root filesystem
	 */
	public function setupRoot(): void {
		//setting up the filesystem twice can only lead to trouble
		if ($this->rootSetup) {
			return;
		}

		$mounts = $this->mountManager->getAll();
		$this->setupBuiltinWrappers($mounts);

		$this->rootSetup = true;

		$this->eventLogger->start('fs:setup:root', 'Setup root filesystem');

		$rootMounts = $this->mountProviderCollection->getRootMounts();
		foreach ($rootMounts as $rootMountProvider) {
			$this->mountManager->addMount($rootMountProvider);
		}

		$this->eventLogger->end('fs:setup:root');
	}

	/**
	 * Set up the filesystem for the logged-in user, or only the root
	 * filesystem if no user is logged in.
	 */
	public function setupForCurrentUser(): void {
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$this->setupForUser($user);
		} else {
			$this->setupRoot();
		}
	}

	/**
	 * Get the user to setup for a path or `null` if the root needs to be setup
	 *
	 * @param string $path
	 * @return IUser|null
	 */
	private function getUserForPath(string $path, bool $includeChildren = false): ?IUser {
		if (($path === '' || $path === '/') && !$includeChildren) {
			return null;
		} elseif (str_starts_with($path, '/__groupfolders')) {
			return null;
		} elseif (substr_count($path, '/') < 2) {
			if ($user = $this->userSession->getUser()) {
				return $user;
			} else {
				return null;
			}
		} elseif (str_starts_with($path, '/appdata_' . \OC_Util::getInstanceId()) || str_starts_with($path, '/files_external/')) {
			return null;
		} else {
			[, $userId] = explode('/', $path);
		}

		return $this->userManager->get($userId);
	}

	#[Override]
	public function setupForPath(string $path, bool $includeChildren = false): void {
		$user = $this->getUserForPath($path, $includeChildren);
		if (!$user) {
			$this->setupRoot();
			return;
		}

		if ($this->isSetupComplete($user)) {
			return;
		}

		if ($this->fullSetupRequired($user)) {
			if ($this->optimizeAuthoritativeProviders && $this->updateNonAuthoritativeProviders($user)) {
				$this->markUserMountsCached($user);
			} else {
				$this->setupForUser($user);
				return;
			}
		}

		// for the user's home folder, and includes children we need everything always
		if (rtrim($path) === '/' . $user->getUID() . '/files' && $includeChildren) {
			$this->setupForUser($user);
			return;
		}

		if (!isset($this->setupUserMountProviders[$user->getUID()])) {
			$this->setupUserMountProviders[$user->getUID()] = [];
		}
		$setupProviders = &$this->setupUserMountProviders[$user->getUID()];
		$currentProviders = [];

		try {
			$cachedMount = $this->userMountCache->getMountForPath($user, $path);
			if (!$this->isSetupStarted($user)) {
				$isHomeMount = $cachedMount->getMountPoint() === '/' . $user->getUID() . '/';
				$this->oneTimeUserSetup($user, $isHomeMount ? $cachedMount : null);
				if ($cachedMount->getMountPoint() !== rtrim($path, '/') . '/') {
					$cachedMount = $this->userMountCache->getMountForPath($user, $path);
				}
			}
		} catch (NotFoundException $e) {
			$this->setupForUser($user);
			return;
		}

		$this->eventLogger->start('fs:setup:user:path', "Setup $path filesystem for user");
		$this->eventLogger->start('fs:setup:user:path:find', "Find mountpoint for $path");

		$fullProviderMounts = [];
		$authoritativeMounts = [];

		$mountProvider = $cachedMount->getMountProvider();
		$mountPoint = $cachedMount->getMountPoint();
		$isMountProviderSetup = in_array($mountProvider, $setupProviders, true);
		$isPathSetupAsAuthoritative = $this->isPathSetup($mountPoint);
		if (!$isMountProviderSetup && !$isPathSetupAsAuthoritative) {
			if ($mountProvider === '') {
				$this->logger->debug('mount at ' . $cachedMount->getMountPoint() . ' has no provider set, performing full setup');
				$this->eventLogger->end('fs:setup:user:path:find');
				$this->setupForUser($user);
				$this->eventLogger->end('fs:setup:user:path');
				return;
			}

			$partialSetupCount = $this->partialSetupCounts[$user->getUID()][$mountProvider] ?? 0;
			if ($partialSetupCount < self::MAX_PARTIAL_SETUPS && is_a($mountProvider, IPartialMountProvider::class, true)) {
				$this->partialSetupCounts[$user->getUID()][$mountProvider] = $partialSetupCount + 1;
				$rootId = $cachedMount->getRootId();
				$rootMetadata = $this->fileAccess->getByFileId($rootId);
				if (!$rootMetadata) {
					$this->setupForUser($user);
					return;
				}
				$providerArgs = new MountProviderArgs($cachedMount, $rootMetadata);
				// mark the path as cached (without children for now...)
				$this->setupMountProviderPaths[$mountPoint] = self::SETUP_WITHOUT_CHILDREN;
				$authoritativeMounts[] = array_values(
					$this->mountProviderCollection->getUserMountsFromProviderByPath(
						$mountProvider,
						$path,
						false,
						[$providerArgs]
					)
				);
			} else {
				/** @var class-string<IMountProvider> $mountProvider */
				$this->dropPartialMountsForUser($user, [$mountProvider]);
				$currentProviders[] = $mountProvider;
				$setupProviders[] = $mountProvider;
				$fullProviderMounts[] = $this->mountProviderCollection->getUserMountsForProviderClasses($user, [$mountProvider]);
			}
		}

		if ($includeChildren) {
			$subCachedMounts = $this->userMountCache->getMountsInPath($user, $path);
			$this->eventLogger->end('fs:setup:user:path:find');

			$needsFullSetup = array_any(
				$subCachedMounts,
				fn (ICachedMountInfo $info) => $info->getMountProvider() === ''
			);

			if ($needsFullSetup) {
				$this->logger->debug('mount has no provider set, performing full setup');
				$this->setupForUser($user);
				$this->eventLogger->end('fs:setup:user:path');
				return;
			}

			/** @var array<class-string<IMountProvider>, list<ICachedMountInfo>> $authoritativeCachedMounts */
			$authoritativeCachedMounts = [];
			foreach ($subCachedMounts as $cachedMount) {
				/** @var class-string<IMountProvider> $mountProvider */
				$mountProvider = $cachedMount->getMountProvider();

				// skip setup for already set up providers
				if (in_array($mountProvider, $setupProviders, true)) {
					continue;
				}

				if (is_a($mountProvider, IPartialMountProvider::class, true)) {
					// skip setup if path was set up as authoritative before
					if ($this->isPathSetup($cachedMount->getMountPoint())) {
						continue;
					}
					// collect cached mount points for authoritative providers
					$authoritativeCachedMounts[$mountProvider] ??= [];
					$authoritativeCachedMounts[$mountProvider][] = $cachedMount;
					continue;
				}

				$currentProviders[] = $mountProvider;
				$setupProviders[] = $mountProvider;
				$fullProviderMounts[] = $this->mountProviderCollection->getUserMountsForProviderClasses(
					$user,
					[$mountProvider]
				);
			}

			if (!empty($authoritativeCachedMounts)) {
				$rootIds = array_map(
					fn (ICachedMountInfo $mount) => $mount->getRootId(),
					array_merge(...array_values($authoritativeCachedMounts)),
				);

				$rootsMetadata = [];
				foreach (array_chunk($rootIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
					foreach ($this->fileAccess->getByFileIds($chunk) as $id => $fileMetadata) {
						$rootsMetadata[$id] = $fileMetadata;
					}
				}
				if (array_diff($rootIds, array_keys($rootsMetadata)) !== []) {
					$setupProviders = array_values(array_diff($setupProviders, $currentProviders));
					$this->setupForUser($user);
					$this->eventLogger->end('fs:setup:user:path');
					return;
				}
				$this->setupMountProviderPaths[rtrim($path, '/') . '/'] = self::SETUP_WITH_CHILDREN;
				foreach ($authoritativeCachedMounts as $providerClass => $cachedMounts) {
					$providerArgs = array_map(
						static fn (ICachedMountInfo $info): MountProviderArgs => new MountProviderArgs($info, $rootsMetadata[$info->getRootId()]),
						$cachedMounts
					);
					$authoritativeMounts[] = $this->mountProviderCollection->getUserMountsFromProviderByPath(
						$providerClass,
						$path,
						true,
						$providerArgs,
					);
				}
			}
		} else {
			$this->eventLogger->end('fs:setup:user:path:find');
		}

		$fullProviderMounts = array_merge(...$fullProviderMounts);
		$authoritativeMounts = array_merge(...$authoritativeMounts);

		if (count($fullProviderMounts) || count($authoritativeMounts)) {
			if (count($fullProviderMounts)) {
				$this->registerMounts($user, $fullProviderMounts, $currentProviders);
			}

			$this->setupForUserWith($user, function () use ($fullProviderMounts, $authoritativeMounts): void {
				$allMounts = [...$fullProviderMounts, ...$authoritativeMounts];
				array_walk($allMounts, $this->mountManager->addMount(...));
			});
		} elseif (!$this->isSetupStarted($user)) {
			$this->oneTimeUserSetup($user);
		}
		$this->eventLogger->end('fs:setup:user:path');
	}

	private function fullSetupRequired(IUser $user): bool {
		if ($this->forceFullSetup) {
			return true;
		}

		// we perform a "cached" setup only after having done the full setup recently
		// this is also used to trigger a full setup after handling events that are likely
		// to change the available mounts
		if (!isset($this->fullSetupRequired[$user->getUID()])) {
			$this->fullSetupRequired[$user->getUID()] = !$this->cache->get($user->getUID());
		}
		return $this->fullSetupRequired[$user->getUID()];
	}

	/**
	 * @param string[] $providers
	 */
	#[Override]
	public function setupForProvider(string $path, array $providers): void {
		$user = $this->getUserForPath($path);
		if (!$user) {
			$this->setupRoot();
			return;
		}

		if ($this->isSetupComplete($user)) {
			return;
		}

		$providersAreAuthoritative = true;
		foreach ($providers as $provider) {
			if (!(
				is_a($provider, IAuthoritativeMountProvider::class, true)
				|| is_a($provider, IRootMountProvider::class, true)
				|| is_a($provider, IHomeMountProvider::class, true)
			)) {
				$providersAreAuthoritative = false;
			}
		}

		if (!$providersAreAuthoritative && $this->fullSetupRequired($user)) {
			if ($this->optimizeAuthoritativeProviders && $this->updateNonAuthoritativeProviders($user)) {
				$this->markUserMountsCached($user);
			} else {
				$this->setupForUser($user);
				return;
			}
		}

		$this->eventLogger->start('fs:setup:user:providers', 'Setup filesystem for ' . implode(', ', $providers));

		$this->oneTimeUserSetup($user);

		if (!$this->lockdownManager->canAccessFilesystem()) {
			$this->eventLogger->end('fs:setup:user:providers');
			return;
		}

		// home providers are always used
		$providers = array_filter($providers, function (string $provider) {
			return !is_subclass_of($provider, IHomeMountProvider::class);
		});

		if (in_array('', $providers, true)) {
			$this->setupForUser($user);
			return;
		}
		$setupProviders = $this->setupUserMountProviders[$user->getUID()] ?? [];

		$providers = array_diff($providers, $setupProviders);
		if (count($providers) === 0) {
			if (!$this->isSetupStarted($user)) {
				$this->oneTimeUserSetup($user);
			}
			$this->eventLogger->end('fs:setup:user:providers');
			return;
		} else {
			$this->dropPartialMountsForUser($user, $providers);
			$this->setupUserMountProviders[$user->getUID()] = array_merge($setupProviders, $providers);
			$mounts = $this->mountProviderCollection->getUserMountsForProviderClasses($user, $providers);
		}

		$this->registerMounts($user, $mounts, $providers);
		$this->setupForUserWith($user, function () use ($mounts): void {
			array_walk($mounts, [$this->mountManager, 'addMount']);
		});
		$this->eventLogger->end('fs:setup:user:providers');
	}

	#[Override]
	public function tearDown(): void {
		$this->setupUsers = [];
		$this->setupUsersComplete = [];
		$this->setupUserMountProviders = [];
		$this->setupMountProviderPaths = [];
		$this->partialSetupCounts = [];
		$this->fullSetupRequired = [];
		$this->usersMountsUpdated = [];
		$this->rootSetup = false;
		$this->mountManager->clear();
		$this->userMountCache->clear();
		$this->eventDispatcher->dispatchTyped(new FilesystemTornDownEvent());
	}

	/**
	 * Get mounts from mount providers that are registered after setup
	 */
	private function listenForNewMountProviders() {
		if (!$this->listeningForProviders) {
			$this->listeningForProviders = true;
			$this->mountProviderCollection->listen('\OC\Files\Config', 'registerMountProvider', function (
				IMountProvider $provider,
			): void {
				foreach ($this->setupUsers as $userId) {
					$user = $this->userManager->get($userId);
					if ($user) {
						$mounts = $provider->getMountsForUser($user, Filesystem::getLoader());
						array_walk($mounts, [$this->mountManager, 'addMount']);
					}
				}
			});
		}
	}

	private function setupListeners(): void {
		// note that this event handling is intentionally pessimistic
		// clearing the cache to often is better than not enough

		$this->eventDispatcher->addListener(UserAddedEvent::class, function (UserAddedEvent $event): void {
			$this->cache->remove($event->getUser()->getUID());
		});
		$this->eventDispatcher->addListener(UserRemovedEvent::class, function (UserRemovedEvent $event): void {
			$this->cache->remove($event->getUser()->getUID());
		});
		$this->eventDispatcher->addListener(ShareCreatedEvent::class, function (ShareCreatedEvent $event): void {
			$this->cache->remove($event->getShare()->getSharedWith());
		});
		$this->eventDispatcher->addListener(BeforeNodeRenamedEvent::class, function (BeforeNodeRenamedEvent $event): void {
			// update cache information that is cached by mount point
			$from = rtrim($event->getSource()->getPath(), '/') . '/';
			$to = rtrim($event->getTarget()->getPath(), '/') . '/';
			$existingMount = $this->setupMountProviderPaths[$from] ?? null;
			if ($existingMount !== null) {
				$this->setupMountProviderPaths[$to] = $this->setupMountProviderPaths[$from];
				unset($this->setupMountProviderPaths[$from]);
			}
		});
		$this->eventDispatcher->addListener(InvalidateMountCacheEvent::class, function (InvalidateMountCacheEvent $event,
		): void {
			if ($user = $event->getUser()) {
				$this->cache->remove($user->getUID());
			} else {
				$this->cache->clear();
			}
		});

		$genericEvents = [
			'OCA\Circles\Events\CreatingCircleEvent',
			'OCA\Circles\Events\DestroyingCircleEvent',
			'OCA\Circles\Events\AddingCircleMemberEvent',
			'OCA\Circles\Events\RemovingCircleMemberEvent',
		];

		foreach ($genericEvents as $genericEvent) {
			$this->eventDispatcher->addListener($genericEvent, function ($event): void {
				$this->cache->clear();
			});
		}
	}

	private function registerMounts(IUser $user, array $mounts, ?array $mountProviderClasses = null): void {
		if ($this->lockdownManager->canAccessFilesystem()) {
			$this->userMountCache->registerMounts($user, $mounts, $mountProviderClasses);
		}
	}

	/**
	 * Drops partially set-up mounts for the given user
	 *
	 * @param class-string<IMountProvider>[] $providers
	 */
	public function dropPartialMountsForUser(IUser $user, array $providers = []): void {
		// mounts are cached by mount-point
		$mounts = $this->mountManager->getAll();
		$partialMounts = array_filter($this->setupMountProviderPaths,
			static function (string $mountPoint) use (
				$providers,
				$user,
				$mounts
			) {
				$isUserMount = str_starts_with($mountPoint, '/' . $user->getUID() . '/files');

				if (!$isUserMount) {
					return false;
				}

				$mountProvider = ($mounts[$mountPoint] ?? null)?->getMountProvider();

				return empty($providers)
					|| \in_array($mountProvider, $providers, true);
			},
			ARRAY_FILTER_USE_KEY);

		if (!empty($partialMounts)) {
			// remove partially set up mounts
			foreach ($partialMounts as $mountPoint => $_mount) {
				$this->mountManager->removeMount($mountPoint);
				unset($this->setupMountProviderPaths[$mountPoint]);
			}
		}
	}
}
