<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Storage;

use OC\Files\Filesystem;
use OC\Files\Storage\Wrapper\Encryption;
use OC\Files\Storage\Wrapper\Jail;
use OC\LargeFileHelper;
use OCA\FilesAccessControl\StorageWrapper;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\ForbiddenException;
use OCP\Files\GenericFileException;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\Server;
use OCP\Util;
use Psr\Log\LoggerInterface;
use function fopen;

/**
 * for local filestore, we only have to map the paths
 */
class Local extends Common {
	protected $datadir;

	protected $dataDirLength;

	protected $realDataDir;

	private IConfig $config;

	private IMimeTypeDetector $mimeTypeDetector;

	private $defUMask;

	protected bool $unlinkOnTruncate;

	protected bool $caseInsensitive = false;

	private int $minFreeSpace = 0;

	public function __construct(array $parameters) {
		if (!isset($parameters['datadir']) || !is_string($parameters['datadir'])) {
			throw new \InvalidArgumentException('No data directory set for local storage');
		}
		$this->datadir = str_replace('//', '/', $parameters['datadir']);
		// some crazy code uses a local storage on root...
		if ($this->datadir === '/') {
			$this->realDataDir = $this->datadir;
		} else {
			$realPath = realpath($this->datadir) ?: $this->datadir;
			$this->realDataDir = rtrim($realPath, '/') . '/';
		}
		if (!str_ends_with($this->datadir, '/')) {
			$this->datadir .= '/';
		}
		$this->dataDirLength = strlen($this->realDataDir);
		$this->config = Server::get(IConfig::class);
		$this->mimeTypeDetector = Server::get(IMimeTypeDetector::class);
		$this->defUMask = $this->config->getSystemValue('localstorage.umask', 0022);
		$this->caseInsensitive = $this->config->getSystemValueBool('localstorage.case_insensitive', false);

		// support Write-Once-Read-Many file systems
		$this->unlinkOnTruncate = $this->config->getSystemValueBool('localstorage.unlink_on_truncate', false);

		// amount of physical disk space to keep available, so that filling up
		// the storage cannot starve the database, temp files or logs and render
		// the instance unrecoverable. Reported free space is reduced by this
		// margin, so uploads are blocked before the disk is actually full.
		$this->minFreeSpace = max(0, (int)$this->config->getSystemValue('localstorage.min_free_space', 100 * 1024 * 1024));

		if (isset($parameters['isExternal']) && $parameters['isExternal'] && !$this->stat('')) {
			// data dir not accessible or available, can happen when using an external storage of type Local
			// on an unmounted system mount point
			throw new StorageNotAvailableException('Local storage path does not exist "' . $this->getSourcePath('') . '"');
		}
	}

	public function __destruct() {
	}

	#[\Override]
	public function getId(): string {
		return 'local::' . $this->datadir;
	}

	#[\Override]
	public function mkdir(string $path): bool {
		$sourcePath = $this->getSourcePath($path);
		$oldMask = umask($this->defUMask);
		$result = @mkdir($sourcePath, 0777, true);
		umask($oldMask);
		return $result;
	}

	#[\Override]
	public function rmdir(string $path): bool {
		if (!$this->isDeletable($path)) {
			return false;
		}
		try {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($this->getSourcePath($path)),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			/**
			 * RecursiveDirectoryIterator on an NFS path isn't iterable with foreach
			 * This bug is fixed in PHP 5.5.9 or before
			 * See #8376
			 */
			$it->rewind();
			while ($it->valid()) {
				/**
				 * @var \SplFileInfo $file
				 */
				$file = $it->current();
				clearstatcache(true, $file->getRealPath());
				if (in_array($file->getBasename(), ['.', '..'], true)) {
					$it->next();
					continue;
				} elseif ($file->isFile() || $file->isLink()) {
					unlink($file->getPathname());
				} elseif ($file->isDir()) {
					rmdir($file->getPathname());
				}
				$it->next();
			}
			unset($it);  // Release iterator and thereby its potential directory lock (e.g. in case of VirtualBox shared folders)
			clearstatcache(true, $this->getSourcePath($path));
			return rmdir($this->getSourcePath($path));
		} catch (\UnexpectedValueException $e) {
			return false;
		}
	}

	#[\Override]
	public function opendir(string $path) {
		return opendir($this->getSourcePath($path));
	}

	#[\Override]
	public function is_dir(string $path): bool {
		if ($this->caseInsensitive && !$this->file_exists($path)) {
			return false;
		}
		if (str_ends_with($path, '/')) {
			$path = substr($path, 0, -1);
		}
		return is_dir($this->getSourcePath($path));
	}

	#[\Override]
	public function is_file(string $path): bool {
		if ($this->caseInsensitive && !$this->file_exists($path)) {
			return false;
		}
		return is_file($this->getSourcePath($path));
	}

	#[\Override]
	public function stat(string $path): array|false {
		$fullPath = $this->getSourcePath($path);
		clearstatcache(true, $fullPath);
		if (!file_exists($fullPath)) {
			return false;
		}
		$statResult = @stat($fullPath);
		if (PHP_INT_SIZE === 4 && $statResult && !$this->is_dir($path)) {
			$filesize = $this->filesize($path);
			$statResult['size'] = $filesize;
			$statResult[7] = $filesize;
		}
		if (is_array($statResult)) {
			$statResult['full_path'] = $fullPath;
		}
		return $statResult;
	}

	#[\Override]
	public function getMetaData(string $path): ?array {
		try {
			$stat = $this->stat($path);
		} catch (ForbiddenException $e) {
			return null;
		}
		if (!$stat) {
			return null;
		}

		$permissions = Constants::PERMISSION_SHARE;
		$statPermissions = $stat['mode'];
		$isDir = ($statPermissions & 0x4000) === 0x4000 && !($statPermissions & 0x8000);
		if ($statPermissions & 0x0100) {
			$permissions += Constants::PERMISSION_READ;
		}
		if ($statPermissions & 0x0080) {
			$permissions += Constants::PERMISSION_UPDATE;
			if ($isDir) {
				$permissions += Constants::PERMISSION_CREATE;
			}
		}

		if (!($path === '' || $path === '/')) { // deletable depends on the parents unix permissions
			$parent = dirname($stat['full_path']);
			if (is_writable($parent)) {
				$permissions += Constants::PERMISSION_DELETE;
			}
		}

		$data = [];
		$data['mimetype'] = $isDir ? 'httpd/unix-directory' : $this->mimeTypeDetector->detectPath($path);
		$data['mtime'] = $stat['mtime'];
		if ($data['mtime'] === false) {
			$data['mtime'] = time();
		}
		if ($isDir) {
			$data['size'] = -1; //unknown
		} else {
			$data['size'] = $stat['size'];
		}
		$data['etag'] = $this->calculateEtag($path, $stat);
		$data['storage_mtime'] = $data['mtime'];
		$data['permissions'] = $permissions;
		$data['name'] = basename($path);

		return $data;
	}

	#[\Override]
	public function filetype(string $path): string|false {
		$filetype = @filetype($this->getSourcePath($path));
		if ($filetype === 'link') {
			$filetype = filetype(realpath($this->getSourcePath($path)));
		}
		return $filetype;
	}

	#[\Override]
	public function filesize(string $path): int|float|false {
		$type = $this->filetype($path);
		if ($type === false) {
			return false;
		}
		if ($type !== 'file') {
			return 0;
		}
		$fullPath = $this->getSourcePath($path);
		if (PHP_INT_SIZE === 4) {
			$helper = new LargeFileHelper;
			return $helper->getFileSize($fullPath);
		}
		return filesize($fullPath);
	}

	#[\Override]
	public function isReadable(string $path): bool {
		return is_readable($this->getSourcePath($path));
	}

	#[\Override]
	public function isUpdatable(string $path): bool {
		return is_writable($this->getSourcePath($path));
	}

	#[\Override]
	public function file_exists(string $path): bool {
		if ($this->caseInsensitive) {
			$fullPath = $this->getSourcePath($path);
			$parentPath = dirname($fullPath);
			if (!is_dir($parentPath)) {
				return false;
			}
			$content = scandir($parentPath, SCANDIR_SORT_NONE);
			return is_array($content) && array_search(basename($fullPath), $content, true) !== false;
		} else {
			return file_exists($this->getSourcePath($path));
		}
	}

	#[\Override]
	public function filemtime(string $path): int|false {
		$fullPath = $this->getSourcePath($path);
		clearstatcache(true, $fullPath);
		if (!$this->file_exists($path)) {
			return false;
		}
		if (PHP_INT_SIZE === 4) {
			$helper = new LargeFileHelper();
			return $helper->getFileMtime($fullPath);
		}
		return filemtime($fullPath);
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		// sets the modification time of the file to the given value.
		// If mtime is nil the current time is set.
		// note that the access time of the file always changes to the current time.
		if ($this->file_exists($path) && !$this->isUpdatable($path)) {
			return false;
		}
		$oldMask = umask($this->defUMask);
		if (!is_null($mtime)) {
			$result = @touch($this->getSourcePath($path), $mtime);
		} else {
			$result = @touch($this->getSourcePath($path));
		}
		umask($oldMask);
		if ($result) {
			clearstatcache(true, $this->getSourcePath($path));
		}

		return $result;
	}

	#[\Override]
	public function file_get_contents(string $path): string|false {
		return file_get_contents($this->getSourcePath($path));
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		$oldMask = umask($this->defUMask);
		if ($this->unlinkOnTruncate) {
			$this->unlink($path);
		}
		$result = file_put_contents($this->getSourcePath($path), $data);
		umask($oldMask);
		return $result;
	}

	#[\Override]
	public function unlink(string $path): bool {
		if ($this->is_dir($path)) {
			return $this->rmdir($path);
		} elseif ($this->is_file($path)) {
			return unlink($this->getSourcePath($path));
		} else {
			return false;
		}
	}

	private function checkTreeForForbiddenItems(string $path): void {
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path));
		foreach ($iterator as $file) {
			/** @var \SplFileInfo $file */
			if (Filesystem::isFileBlacklisted($file->getBasename())) {
				throw new ForbiddenException('Invalid path: ' . $file->getPathname(), false);
			}
		}
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		// renaming a path onto itself must not remove anything; a missing
		// source is not a success
		if ($source === $target) {
			return $this->file_exists($source);
		}

		$srcParent = dirname($source);
		$dstParent = dirname($target);

		$logger = Server::get(LoggerInterface::class);

		if (!$this->isUpdatable($srcParent)) {
			$logger->error('unable to rename, source directory is not writable : ' . $srcParent, ['app' => 'core']);
			return false;
		}

		if (!$this->isUpdatable($dstParent)) {
			$logger->error('unable to rename, destination directory is not writable : ' . $dstParent, ['app' => 'core']);
			return false;
		}

		if (!$this->file_exists($source)) {
			$logger->error('unable to rename, file does not exists : ' . $source, ['app' => 'core']);
			return false;
		}

		if ($this->file_exists($target) && $this->is_dir($target)) {
			// a directory target keeps the previous behavior: it is cleared
			// recursively, then the rename puts the source in its place
			$this->rmdir($target);
		}
		// a file target is not removed first: rename() replaces it
		// atomically, so a refused rename keeps the old bytes

		$absoluteSource = $this->getSourcePath($source);
		$absoluteTarget = $this->getSourcePath($target);

		if ($this->is_dir($source)) {
			$this->checkTreeForForbiddenItems($absoluteSource);
		}

		if (@rename($absoluteSource, $absoluteTarget)) {
			if ($this->caseInsensitive) {
				if (mb_strtolower($target) === mb_strtolower($source) && !$this->file_exists($target)) {
					return false;
				}
			}
			return true;
		} else {
			$logger->error('failed to rename ' . $absoluteSource . ' to ' . $absoluteTarget . ', trying copy+delete fallback instead', [
				'app' => 'core',
				'last_error' => error_get_last(),
			]);
		}

		if (!$this->copy($source, $target)) {
			$logger->error('failed to copy ' . $absoluteSource . ' to ' . $absoluteTarget . ' as part of rename fallback', [
				'app' => 'core',
				'last_error' => error_get_last(),
			]);
			return false;
		}

		if (!$this->unlink($source)) {
			$logger->error('failed to delete ' . $absoluteSource . ' as part of rename fallback', [
				'app' => 'core',
				'last_error' => error_get_last(),
			]);
			return false;
		}
		return true;
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		if ($this->is_dir($source)) {
			return parent::copy($source, $target);
		} else {
			$oldMask = umask($this->defUMask);
			try {
				// Copying a path onto itself is a no-op; a missing source is
				// not a success. A failed copy never removes a foreign file:
				// a fresh target name is claimed exclusively, an existing
				// target is replaced through a verified temp copy and a
				// rename, and a refused rename swaps nothing. On 32-bit PHP
				// the copy() stream fast paths overflow the 32-bit stream
				// offset and corrupt files larger than 2 GiB, so the bytes
				// are copied in bounded int chunks there; the counter stays
				// float and an empty read before feof is a broken stream,
				// not a success.
				if ($source === $target) {
					return $this->file_exists($source);
				}
				$sourcePath = $this->getSourcePath($source);
				$targetPath = $this->getSourcePath($target);
				$replaces = $this->file_exists($target);
				// raw filesize() wraps beyond 2 GiB on 32-bit PHP; the
				// storage method routes through LargeFileHelper there
				$expected = $this->filesize($source);
				$destPath = null;
				if ($replaces) {
					// stage the new content in the target directory; the
					// exclusive create means a name collision with a foreign
					// file fails the copy instead of deleting the foreign
					// file
					for ($i = 0; $i < 3 && $destPath === null; $i++) {
						$candidate = $targetPath . '.' . bin2hex(random_bytes(6)) . '.part';
						$fh = @fopen($candidate, 'xb');
						if ($fh !== false) {
							fclose($fh);
							$destPath = $candidate;
						}
					}
					if ($destPath === null) {
						// no stageable temp file (read-only directory or
						// persistent collisions): the old target is untouched
						return false;
					}
				} else {
					// claim the fresh target name exclusively: a file that
					// raced into the name is foreign and the copy fails
					// without truncating it
					$fh = @fopen($targetPath, 'xb');
					if ($fh === false) {
						return false;
					}
					fclose($fh);
					$destPath = $targetPath;
				}
				$result = false;
				$copied = 0.0;
				if (PHP_INT_SIZE === 8) {
					// 64-bit stream offsets cannot overflow, keep the fast
					// path; the destination is this call's own empty file
					$result = @copy($sourcePath, $destPath);
					if ($result) {
						$copied = (float)(filesize($destPath) ?: 0);
					}
				} else {
					$sourceStream = @fopen($sourcePath, 'rb');
					$targetStream = $sourceStream === false ? false : @fopen($destPath, 'wb');
					if ($sourceStream !== false && $targetStream !== false) {
						try {
							$result = true;
							for (;;) {
								$buf = fread($sourceStream, 4 * 1024 * 1024);
								if ($buf === false) {
									$result = false;
									break;
								}
								if ($buf === '') {
									if (!feof($sourceStream)) {
										$result = false;
									}
									break;
								}
								if (fwrite($targetStream, $buf) !== strlen($buf)) {
									$result = false;
									break;
								}
								$copied += strlen($buf);
							}
						} catch (\Throwable $e) {
							// only the temp or partial file of this call is dropped
							@unlink($destPath);
							throw $e;
						} finally {
							fclose($targetStream);
							fclose($sourceStream);
						}
					} elseif ($sourceStream !== false) {
						fclose($sourceStream);
					}
				}
				if ($result && $expected !== false && (float)$expected !== $copied) {
					// the byte count must match the source file exactly;
					// filesize() reports int|float, exact up to 2^53 as float
					$result = false;
				}
				if ($result && $replaces && !@rename($destPath, $targetPath)) {
					// a refused rename swaps nothing: the previous target
					// and the source stay intact, only the temp is dropped
					// below
					$result = false;
				}
				if (!$result) {
					// drop only the temp or partial file this call created
					@unlink($destPath);
				}
				if ($this->caseInsensitive) {
					if (mb_strtolower($target) === mb_strtolower($source) && !$this->file_exists($target)) {
						return false;
					}
				}
				return $result;
			} finally {
				umask($oldMask);
			}
		}
	}

	/** The scope this has to keep is pinned by the stale realpath cache tests in LocalTest. */
	private function clearRealpathCache(string $sourcePath): void {
		$root = rtrim($this->datadir, '/');
		$path = $sourcePath;
		while (str_starts_with($path, $root . '/')) {
			clearstatcache(true, $path);
			$parent = dirname($path);
			if ($parent === $path) {
				return;
			}
			$path = $parent;
		}
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		$sourcePath = $this->getSourcePath($path);
		if (!file_exists($sourcePath) && $mode === 'r') {
			return false;
		}
		$oldMask = umask($this->defUMask);
		try {
			if (($mode === 'w' || $mode === 'w+') && $this->unlinkOnTruncate) {
				$this->unlink($path);
			}
			$result = @fopen($sourcePath, $mode);
			if ($result === false) {
				// fopen() resolves through the realpath cache, so a false can just mean
				// this process still has the path cached as a file after another one
				// turned it into a directory, for up to realpath_cache_ttl.
				$this->clearRealpathCache($sourcePath);
				$result = @fopen($sourcePath, $mode);
			}
		} finally {
			umask($oldMask);
		}
		return $result;
	}

	#[\Override]
	public function hash(string $type, string $path, bool $raw = false): string|false {
		return hash_file($type, $this->getSourcePath($path), $raw);
	}

	#[\Override]
	public function free_space(string $path): int|float|false {
		$sourcePath = $this->getSourcePath($path);
		// using !is_dir because $sourcePath might be a part file or
		// non-existing file, so we'd still want to use the parent dir
		// in such cases
		if (!is_dir($sourcePath)) {
			// disk_free_space doesn't work on files
			$sourcePath = dirname($sourcePath);
		}
		$space = (function_exists('disk_free_space') && is_dir($sourcePath)) ? disk_free_space($sourcePath) : false;
		if ($space === false || is_null($space)) {
			return FileInfo::SPACE_UNKNOWN;
		}
		// keep a reserved margin available so the instance cannot be driven into
		// an unrecoverable out-of-disk state, never report a negative value
		return max(0, Util::numericToNumber($space) - $this->minFreeSpace);
	}

	public function search(string $query): array {
		return $this->searchInDir($query);
	}

	#[\Override]
	public function getLocalFile(string $path): string|false {
		return $this->getSourcePath($path);
	}

	#[\Override]
	protected function searchInDir(string $query, string $dir = ''): array {
		$files = [];
		$physicalDir = $this->getSourcePath($dir);
		foreach (scandir($physicalDir) as $item) {
			if (Filesystem::isIgnoredDir($item)) {
				continue;
			}
			$physicalItem = $physicalDir . '/' . $item;

			if (strstr(strtolower($item), strtolower($query)) !== false) {
				$files[] = $dir . '/' . $item;
			}
			if (is_dir($physicalItem)) {
				$files = array_merge($files, $this->searchInDir($query, $dir . '/' . $item));
			}
		}
		return $files;
	}

	#[\Override]
	public function hasUpdated(string $path, int $time): bool {
		if ($this->file_exists($path)) {
			return $this->filemtime($path) > $time;
		} else {
			return true;
		}
	}

	/**
	 * Get the source path (on disk) of a given path
	 *
	 * @throws ForbiddenException
	 */
	public function getSourcePath(string $path): string {
		if (Filesystem::isFileBlacklisted($path)) {
			throw new ForbiddenException('Invalid path: ' . $path, false);
		}

		$fullPath = $this->datadir . $path;
		$currentPath = $path;
		$allowSymlinks = $this->config->getSystemValueBool('localstorage.allowsymlinks', false);
		if ($allowSymlinks || $currentPath === '') {
			return $fullPath;
		}
		$pathToResolve = $fullPath;
		$realPath = realpath($pathToResolve);
		while ($realPath === false) { // for non existing files check the parent directory
			$currentPath = dirname($currentPath);
			/** @psalm-suppress TypeDoesNotContainType Let's be extra cautious and still check for empty string */
			if ($currentPath === '' || $currentPath === '.') {
				return $fullPath;
			}
			$realPath = realpath($this->datadir . $currentPath);
		}
		if ($realPath) {
			$realPath = $realPath . '/';
		}
		if (substr($realPath, 0, $this->dataDirLength) === $this->realDataDir) {
			return $fullPath;
		}

		Server::get(LoggerInterface::class)->error("Following symlinks is not allowed ('$fullPath' -> '$realPath' not inside '{$this->realDataDir}')", ['app' => 'core']);
		throw new ForbiddenException('Following symlinks is not allowed', false);
	}

	#[\Override]
	public function isLocal(): bool {
		return true;
	}

	#[\Override]
	public function getETag(string $path): string|false {
		return $this->calculateEtag($path, $this->stat($path));
	}

	private function calculateEtag(string $path, array $stat): string|false {
		if ($stat['mode'] & 0x4000 && !($stat['mode'] & 0x8000)) { // is_dir & not socket
			return parent::getETag($path);
		} else {
			if ($stat === false) {
				return md5('');
			}

			$toHash = '';
			if (isset($stat['mtime'])) {
				$toHash .= $stat['mtime'];
			}
			if (isset($stat['ino'])) {
				$toHash .= $stat['ino'];
			}
			if (isset($stat['dev'])) {
				$toHash .= $stat['dev'];
			}
			if (isset($stat['size'])) {
				$toHash .= $stat['size'];
			}

			return md5($toHash);
		}
	}

	private function canDoCrossStorageMove(IStorage $sourceStorage): bool {
		/** @psalm-suppress UndefinedClass,InvalidArgument */
		return $sourceStorage->instanceOfStorage(Local::class)
			// Don't treat ACLStorageWrapper like local storage where copy can be done directly.
			// Instead, use the slower recursive copying in php from Common::copyFromStorage with
			// more permissions checks.
			&& !$sourceStorage->instanceOfStorage('OCA\GroupFolders\ACL\ACLStorageWrapper')
			// Same for access control
			&& !$sourceStorage->instanceOfStorage(StorageWrapper::class)
			// when moving encrypted files we have to handle keys and the target might not be encrypted
			&& !$sourceStorage->instanceOfStorage(Encryption::class);
	}

	#[\Override]
	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath, bool $preserveMtime = false): bool {
		if ($this->canDoCrossStorageMove($sourceStorage)) {
			// resolve any jailed paths
			while ($sourceStorage->instanceOfStorage(Jail::class)) {
				/**
				 * @var Jail $sourceStorage
				 */
				$sourceInternalPath = $sourceStorage->getUnjailedPath($sourceInternalPath);
				$sourceStorage = $sourceStorage->getUnjailedStorage();
			}
			/**
			 * @var Local $sourceStorage
			 */
			$rootStorage = new Local(['datadir' => '/']);
			return $rootStorage->copy($sourceStorage->getSourcePath($sourceInternalPath), $this->getSourcePath($targetInternalPath));
		} else {
			return parent::copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
		}
	}

	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		if ($this->canDoCrossStorageMove($sourceStorage)) {
			// check before resolving the jail, as that also drops any permission mask of the source
			if (!$sourceStorage->isDeletable($sourceInternalPath)) {
				return false;
			}

			// resolve any jailed paths
			while ($sourceStorage->instanceOfStorage(Jail::class)) {
				/**
				 * @var Jail $sourceStorage
				 */
				$sourceInternalPath = $sourceStorage->getUnjailedPath($sourceInternalPath);
				$sourceStorage = $sourceStorage->getUnjailedStorage();
			}
			/**
			 * @var Local $sourceStorage
			 */
			$rootStorage = new Local(['datadir' => '/']);
			return $rootStorage->rename($sourceStorage->getSourcePath($sourceInternalPath), $this->getSourcePath($targetInternalPath));
		} else {
			return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
		}
	}

	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int {
		/** @var int|false $result We consider here that returned size will never be a float because we write less than 4GB */
		$result = $this->file_put_contents($path, $stream);
		if (is_resource($stream)) {
			fclose($stream);
		}
		if ($result === false) {
			throw new GenericFileException("Failed write stream to $path");
		} else {
			return $result;
		}
	}
}
