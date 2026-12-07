<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Node;

use OC\Files\FileInfo;
use OC\Files\Filesystem;
use OC\Files\Mount\Manager;
use OC\Files\Utils\PathHelper;
use OC\Files\View;
use OC\Hooks\Emitter;
use OC\Hooks\PublicEmitter;
use OC\User\NoUserException;
use OCA\Files\AppInfo\Application;
use OCA\Files\ConfigLexicon;
use OCP\Cache\CappedMemoryCache;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Config\ICachedMountFileInfo;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Events\Node\FilesystemTornDownEvent;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node as INode;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use Override;
use Psr\Log\LoggerInterface;

/**
 * Class Root
 *
 * Hooks available in scope \OC\Files
 * - preWrite(\OCP\Files\Node $node)
 * - postWrite(\OCP\Files\Node $node)
 * - preCreate(\OCP\Files\Node $node)
 * - postCreate(\OCP\Files\Node $node)
 * - preDelete(\OCP\Files\Node $node)
 * - postDelete(\OCP\Files\Node $node)
 * - preTouch(\OC\FilesP\Node $node, int $mtime)
 * - postTouch(\OCP\Files\Node $node)
 * - preCopy(\OCP\Files\Node $source, \OCP\Files\Node $target)
 * - postCopy(\OCP\Files\Node $source, \OCP\Files\Node $target)
 * - preRename(\OCP\Files\Node $source, \OCP\Files\Node $target)
 * - postRename(\OCP\Files\Node $source, \OCP\Files\Node $target)
 *
 * @package OC\Files\Node
 * @psalm-suppress DeprecatedInterface, DeprecatedClass
 * @psalm-suppress ClassMustBeFinal Needed for PHPUnit doubling
 */
class Root extends Folder implements IRootFolder, Emitter {
	private readonly PublicEmitter $emitter;

	private CappedMemoryCache $userFolderCache;

	private readonly ICache $pathByIdCache;

	private readonly bool $useDefaultHomeFoldersPermissions;

	public function __construct(
		private readonly Manager $mountManager,
		View $view,
		private readonly ?IUser $user,
		private readonly IUserMountCache $userMountCache,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $userManager,
		IEventDispatcher $eventDispatcher,
		private readonly ICacheFactory $cacheFactory,
		IAppConfig $appConfig,
	) {
		parent::__construct($this, $view, '');
		/** @psalm-suppress DeprecatedClass */
		$this->emitter = new PublicEmitter();
		$this->userFolderCache = new CappedMemoryCache();
		$eventDispatcher->addListener(FilesystemTornDownEvent::class, function (): void {
			$this->userFolderCache = new CappedMemoryCache();
		});
		$this->pathByIdCache = $cacheFactory->createLocal('path-by-id');
		$this->useDefaultHomeFoldersPermissions = count($appConfig->getValueArray(Application::APP_ID, ConfigLexicon::OVERWRITES_HOME_FOLDERS)) === 0;
	}

	#[\Override]
	public function listen($scope, $method, callable $callback): void {
		/** @psalm-suppress DeprecatedMethod */
		$this->emitter->listen($scope, $method, $callback);
	}

	#[\Override]
	public function removeListener($scope = null, $method = null, ?callable $callback = null): void {
		/** @psalm-suppress DeprecatedMethod */
		$this->emitter->removeListener($scope, $method, $callback);
	}

	/**
	 * @param string $scope
	 * @param string $method
	 * @param Node[] $arguments
	 */
	public function emit($scope, $method, $arguments = []): void {
		/** @psalm-suppress DeprecatedMethod */
		$this->emitter->emit($scope, $method, $arguments);
	}

	#[\Override]
	public function getMount(string $mountPoint): IMountPoint {
		return $this->mountManager->find($mountPoint);
	}

	#[\Override]
	public function getMountsIn(string $mountPoint): array {
		return $this->mountManager->findIn($mountPoint);
	}

	#[\Override]
	public function get($path): INode {
		$path = $this->normalizePath($path);
		if (Filesystem::isValidPath($path)) {
			$fullPath = $this->getFullPath($path);
			$fileInfo = $this->view->getFileInfo($fullPath, false);
			if ($fileInfo) {
				return $this->createNode($fullPath, $fileInfo, false);
			}

			throw new NotFoundException($path);
		}

		throw new NotPermittedException();
	}

	//most operations can't be done on the root

	#[\Override]
	public function delete(): never {
		throw new NotPermittedException();
	}

	#[\Override]
	public function copy(string $targetPath): never {
		throw new NotPermittedException();
	}

	#[\Override]
	public function touch(?int $mtime = null): never {
		throw new NotPermittedException();
	}

	#[\Override]
	public function getStorage(): never {
		throw new NotFoundException();
	}

	#[\Override]
	public function getPath(): string {
		return '/';
	}

	#[\Override]
	public function getInternalPath(): string {
		return '';
	}

	#[\Override]
	public function getId(): int {
		return 0;
	}

	#[\Override]
	public function stat(): array {
		return [
			'mtime' => 0,
			'size' => 0,
		];
	}

	#[\Override]
	public function getMTime(): int {
		return 0;
	}

	#[\Override]
	public function getSize(bool $includeMounts = true): int {
		return 0;
	}

	#[\Override]
	public function getEtag(): string {
		return '';
	}

	#[\Override]
	public function getPermissions(): int {
		return Constants::PERMISSION_CREATE;
	}

	#[\Override]
	public function isReadable(): bool {
		return false;
	}

	#[\Override]
	public function isUpdateable(): bool {
		return false;
	}

	#[\Override]
	public function isDeletable(): bool {
		return false;
	}

	#[\Override]
	public function isShareable(): bool {
		return false;
	}

	#[\Override]
	public function getParent(): \OCP\Files\Folder {
		throw new NotFoundException();
	}

	#[\Override]
	public function getName(): string {
		return '';
	}

	#[\Override]
	public function getUserFolder(string $userId): IUserFolder {
		$userObject = $this->userManager->get($userId);

		if (is_null($userObject)) {
			// Change this to UserNotFoundException in the future when all consumers
			// are ported to the new exception
			$e = new NoUserException('Backends provided no user object');
			$this->logger->error(
				sprintf(
					'Backends provided no user object for %s',
					$userId
				),
				[
					'app' => 'files',
					'exception' => $e,
				]
			);
			throw $e;
		}

		$userId = $userObject->getUID();

		if (!$this->userFolderCache->hasKey($userId)) {
			if ($this->mountManager->getSetupManager()->isSetupComplete($userObject)) {
				$realFolder = $this->getOrCreateFolder('/' . $userId . '/files', maxRetries: 1);
				$folder = new UserFolder(
					$this,
					$this->view,
					$realFolder->getPath(),
					null,
					Server::get(IConfig::class),
					$userObject,
					$this->cacheFactory,
				);
			} else {
				$folder = new LazyUserFolder($this, $userObject, $this->mountManager, $this->useDefaultHomeFoldersPermissions);
			}

			$this->userFolderCache->set($userId, $folder);
			return $folder;
		}

		/** @var IUserFolder $folder */
		$folder = $this->userFolderCache->get($userId);
		return $folder;
	}

	#[\Override]
	public function getFirstNodeByIdInPath(int $id, string $path): ?INode {
		// scope the cache by user, so we don't return nodes for different users
		if ($this->user instanceof IUser) {
			/** @var ?string $cachedPath */
			$cachedPath = $this->pathByIdCache->get($this->user->getUID() . '::' . $id);
			// the cached path has to be inside $path, sharing its prefix is not enough:
			// "/user/files_trashbin/files/a.txt" starts with "/user/files" too
			if ($cachedPath !== null && PathHelper::getRelativePath($path, $cachedPath) !== null) {
				// getting the node by path is significantly cheaper than finding it by id
				try {
					$node = $this->get($cachedPath);
					// by validating that the cached path still has the requested fileid we can work around the need to invalidate the cached path
					// if the cached path is invalid or a different file now we fall back to the uncached logic
					if ($node->getId() === $id) {
						return $node;
					}
				} catch (NotFoundException|NotPermittedException) {
					// The file may be moved but the old path still in cache
				}
			}
		}

		$node = current($this->getByIdInPath($id, $path));
		if (!$node) {
			return null;
		}

		if ($this->user instanceof IUser) {
			$this->pathByIdCache->set($this->user->getUID() . '::' . $id, $node->getPath());
		}

		return $node;
	}

	#[\Override]
	public function getByIdInPath(int $id, string $path): array {
		$setupManager = $this->mountManager->getSetupManager();
		if ($path !== '' && strpos($path, '/', 1) > 0) {
			[, $user] = explode('/', $path);
		} else {
			$user = null;
		}

		$mountInfosContainingFiles = $this->userMountCache->getMountsForFileId($id, $user);

		// if the mount isn't in the cache yet, perform a setup first, then try again
		if (count($mountInfosContainingFiles) === 0) {
			$setupManager->setupForPath($path, true);
			$mountInfosContainingFiles = $this->userMountCache->getMountsForFileId($id, $user);
		}

		// when a user has access through the same storage through multiple paths
		// (such as an external storage that is both mounted for a user and shared to the user)
		// the mount cache will only hold a single entry for the storage
		// this can lead to issues as the different ways the user has access to a storage can have different permissions
		//
		// so instead of using the cached entries directly, we instead filter the current mounts by the rootid of the cache entry

		$mountRootIds = array_map(fn (ICachedMountFileInfo $mount): int => $mount->getRootId(), $mountInfosContainingFiles);
		$mountRootPaths = array_map(fn (ICachedMountFileInfo $mount): string => $mount->getRootInternalPath(), $mountInfosContainingFiles);
		$mountProviders = array_unique(array_map(fn (ICachedMountFileInfo $mount): string => $mount->getMountProvider(), $mountInfosContainingFiles));
		$mountPoints = array_map(fn (ICachedMountInfo $mountInfo): string => $mountInfo->getMountPoint(), $mountInfosContainingFiles);
		$mountRoots = array_combine($mountRootIds, $mountRootPaths);

		$mounts = $this->mountManager->getMountsByMountProvider($path, $mountProviders);
		$mountsContainingFile = array_filter($mounts, fn (IMountPoint $mount): bool => in_array($mount->getMountPoint(), $mountPoints, true));

		// if we haven't found a relevant mount that is setup, but we do have relevant mount infos
		// we try to load them from the mount info.
		if (count($mountsContainingFile) === 0 && count($mountInfosContainingFiles) > 0) {
			// in order to minimize the cost of this, we only use the mount infos from one user.
			// if we don't have a user from the path, use the user from the current filesystem setup
			$user ??= $this->user?->getUID();

			if ($user === null) {
				// if there also isn't a current filesystem user, just use the user from the first mount info
				$firstMount = current($mountInfosContainingFiles);
				$user = $firstMount->getUser()->getUID();
			}

			// get the mount infos for the user we picked, and get the mounts for it
			$mountInfosContainingFiles = array_filter($mountInfosContainingFiles, fn (ICachedMountInfo $mountInfo): bool => $mountInfo->getUser()->getUID() === $user);
			$mountsContainingFile = array_filter(array_map($this->mountManager->getMountFromMountInfo(...), $mountInfosContainingFiles));
		}

		if (count($mountsContainingFile) === 0) {
			if ($user === $this->getAppDataDirectoryName()) {
				$folder = $this->get($path);
				if ($folder instanceof Folder) {
					return $folder->getByIdInRootMount($id);
				}

				throw new \Exception('getByIdInPath with non folder');
			}

			return [];
		}

		$nodes = array_map(function (IMountPoint $mount) use ($id, $mountRoots): ?INode {
			$rootInternalPath = $mountRoots[$mount->getStorageRootId()];
			$storage = $mount->getStorage();
			if ($storage === null) {
				throw new \RuntimeException('Storage returned from mount point is null.');
			}

			$cacheEntry = $storage->getCache()->get($id);
			if (!$cacheEntry) {
				return null;
			}

			// cache jails will hide the "true" internal path
			$internalPath = ltrim($rootInternalPath . '/' . $cacheEntry->getPath(), '/');
			$pathRelativeToMount = substr($internalPath, strlen($rootInternalPath));
			$pathRelativeToMount = ltrim($pathRelativeToMount, '/');

			$absolutePath = rtrim($mount->getMountPoint() . $pathRelativeToMount, '/');
			$storage = $mount->getStorage();
			if ($storage === null) {
				return null;
			}

			$ownerId = $storage->getOwner($pathRelativeToMount);
			if ($ownerId !== false) {
				$owner = Server::get(IUserManager::class)->get($ownerId);
			} else {
				$owner = null;
			}

			return $this->createNode($absolutePath, new FileInfo(
				$absolutePath,
				$storage,
				$cacheEntry->getPath(),
				$cacheEntry,
				$mount,
				$owner,
			));
		}, $mountsContainingFile);

		$nodes = array_filter($nodes);

		$folders = array_filter($nodes, fn (INode $node): bool => PathHelper::getRelativePath($path, $node->getPath()) !== null);
		usort($folders, static fn (INode $a, INode $b): int => $b->getPath() <=> $a->getPath());
		return $folders;
	}

	#[\Override]
	public function getNodeFromCacheEntryAndMount(ICacheEntry $cacheEntry, IMountPoint $mountPoint): INode {
		$path = $cacheEntry->getPath();
		$fullPath = $mountPoint->getMountPoint() . $path;
		$storage = $mountPoint->getStorage();
		if ($storage === null) {
			throw new \RuntimeException('Storage returned from mount point is null.');
		}

		// todo: LazyNode?
		$info = new FileInfo($fullPath, $storage, $path, $cacheEntry, $mountPoint);
		$parentPath = dirname($fullPath);
		$parent = new LazyFolder($this, function () use ($parentPath): \OCP\Files\Folder {
			$parent = $this->get($parentPath);
			if ($parent instanceof \OCP\Files\Folder) {
				return $parent;
			}

			throw new \Exception("parent $parentPath is not a folder");
		}, [
			'path' => $parentPath,
		]);
		$isDir = $info->getType() === FileInfo::TYPE_FOLDER;
		$view = new View('');
		if ($isDir) {
			return new Folder($this, $view, $fullPath, $info, $parent);
		}

		return new File($this, $view, $fullPath, $info, $parent);
	}

	#[Override]
	public function getAppDataDirectoryName(): string {
		$instanceId = Server::get(IConfig::class)->getSystemValueString('instanceid');
		return 'appdata_' . $instanceId;
	}
}
