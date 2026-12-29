<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Storage\Wrapper;

use OC\Encryption\Exceptions\ModuleDoesNotExistsException;
use OC\Encryption\Util;
use OC\Files\Filesystem;
use OC\Files\Mount\Manager;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Common;
use OC\Files\Storage\LocalTempFileTrait;
use OC\Memcache\ArrayCache;
use OCP\Cache\CappedMemoryCache;
use OCP\Encryption\Exceptions\GenericEncryptionException;
use OCP\Encryption\Exceptions\InvalidHeaderException;
use OCP\Encryption\IEncryptionModule;
use OCP\Encryption\IFile;
use OCP\Encryption\IManager;
use OCP\Encryption\Keys\IStorage;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\GenericFileException;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage;
use OCP\Files\Storage\ISharedStorage;
use Psr\Log\LoggerInterface;

class Encryption extends Wrapper {
	use LocalTempFileTrait;

	private string $mountPoint;
	/**
	 * Unencrypted sizes of files that are not (yet) reflected in the file cache,
	 * the entries are dropped as soon as the file cache knows the size
	 * @var array<string, int|float>
	 */
	protected array $unencryptedSize = [];
	private IMountPoint $mount;
	/**
	 * Encrypted version that files moved to this storage continue from, by
	 * internal path of the target
	 * @var array<string, int>
	 */
	private array $movedVersions = [];
	/** for which path we execute the repair step to avoid recursions */
	private array $fixUnencryptedSizeOf = [];
	/** @var CappedMemoryCache<bool> */
	private CappedMemoryCache $encryptedPaths;
	private bool $enabled = true;

	/**
	 * @param array{storage: Storage\IStorage, ...} $parameters
	 */
	public function __construct(
		array $parameters,
		private IManager $encryptionManager,
		private Util $util,
		private LoggerInterface $logger,
		private IFile $fileHelper,
		private ?string $uid,
		private IStorage $keyStorage,
		private Manager $mountManager,
		private ArrayCache $arrayCache,
	) {
		$this->mountPoint = $parameters['mountPoint'];
		$this->mount = $parameters['mount'];
		$this->encryptedPaths = new CappedMemoryCache();
		parent::__construct($parameters);
	}

	#[\Override]
	public function filesize(string $path): int|float|false {
		$fullPath = $this->getFullPath($path);

		$info = $this->getCache()->get($path);

		// The size we tracked while writing the file is authoritative, even for
		// files that have no cache entry (yet), e.g. *.part files or files that
		// are only scanned once the caller is done writing them.
		if (isset($this->unencryptedSize[$fullPath])) {
			$size = $this->unencryptedSize[$fullPath];

			// Update file cache (only if file is already cached).
			// Certain files are not cached (e.g. *.part).
			if ($info !== false && isset($info['fileid'])) {
				$isEncryptedInCache = !empty($info['encrypted']);
				$info['encrypted'] = $info['encryptedVersion'];

				if ($size !== $info->getUnencryptedSize()) {
					$this->getCache()->update($info->getId(), [
						'unencrypted_size' => $size
					]);
				}

				// The file cache now holds the unencrypted size and is marked as encrypted,
				// so following calls can read the size from there and we can forget it here.
				if ($isEncryptedInCache) {
					unset($this->unencryptedSize[$fullPath]);
				}
			}

			return $size;
		}

		if ($info === false) {
			/* Pass call to wrapped storage, it may be a special file like a part file */
			return $this->getWrapperStorage()->filesize($path);
		}

		if (isset($info['fileid']) && $info['encrypted']) {
			return $this->verifyUnencryptedSize($path, $info->getUnencryptedSize());
		}

		return $this->getWrapperStorage()->filesize($path);
	}

	private function modifyMetaData(string $path, array $data): array {
		$fullPath = $this->getFullPath($path);
		$info = $this->getCache()->get($path);

		if (isset($this->unencryptedSize[$fullPath])) {
			$unencryptedSize = $this->unencryptedSize[$fullPath];
			$data['encrypted'] = true;
			$data['size'] = $unencryptedSize;
			$data['unencrypted_size'] = $data['size'];

			// Once the file cache holds the same size we do not need to remember it anymore
			if ($info instanceof ICacheEntry
				&& $info['encrypted']
				&& $info->getUnencryptedSize() === $unencryptedSize) {
				unset($this->unencryptedSize[$fullPath]);
			}
		} else {
			if (isset($info['fileid']) && $info['encrypted']) {
				$data['size'] = $this->verifyUnencryptedSize($path, $info->getUnencryptedSize());
				$data['encrypted'] = true;
				$data['unencrypted_size'] = $data['size'];
			}
		}

		if (isset($info['encryptedVersion']) && $info['encryptedVersion'] > 1) {
			$data['encryptedVersion'] = $info['encryptedVersion'];
		}

		return $data;
	}

	#[\Override]
	public function getMetaData(string $path): ?array {
		$data = $this->getWrapperStorage()->getMetaData($path);
		if (is_null($data)) {
			return null;
		}
		return $this->modifyMetaData($path, $data);
	}

	#[\Override]
	public function getDirectoryContent(string $directory): \Traversable {
		$parent = rtrim($directory, '/');
		foreach ($this->getWrapperStorage()->getDirectoryContent($directory) as $data) {
			yield $this->modifyMetaData($parent . '/' . $data['name'], $data);
		}
	}

	#[\Override]
	public function file_get_contents(string $path): string|false {
		$encryptionModule = $this->getEncryptionModule($path);

		if ($encryptionModule) {
			$handle = $this->fopen($path, 'r');
			if (!$handle) {
				return false;
			}
			$data = stream_get_contents($handle);
			fclose($handle);
			return $data;
		}
		return $this->getWrapperStorage()->file_get_contents($path);
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		// file put content will always be translated to a stream write
		$handle = $this->fopen($path, 'w');
		if (is_resource($handle)) {
			$written = fwrite($handle, $data);
			fclose($handle);
			return $written;
		}

		return false;
	}

	#[\Override]
	public function unlink(string $path): bool {
		$fullPath = $this->getFullPath($path);
		if ($this->util->isExcluded($fullPath)) {
			return $this->getWrapperStorage()->unlink($path);
		}

		$encryptionModule = $this->getEncryptionModule($path);
		if ($encryptionModule) {
			$this->keyStorage->deleteAllFileKeys($fullPath);
		}

		$result = $this->getWrapperStorage()->unlink($path);
		if ($result) {
			unset($this->unencryptedSize[$fullPath]);
		}

		return $result;
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		$result = $this->getWrapperStorage()->rename($source, $target);
		if (!$result) {
			return false;
		}

		$sourcePath = $this->getFullPath($source);
		$targetPath = $this->getFullPath($target);

		// the source no longer exists, so its remembered unencrypted sizes belong to the target now
		$this->moveUnencryptedSizes($sourcePath, $targetPath);

		if (
			// versions always use the keys from the original file, so we can skip
			// this step for versions
			$this->isVersion($target) === false
			&& $this->encryptionManager->isEnabled()
			&& !$this->util->isExcluded($sourcePath)
		) {
			$this->keyStorage->renameKeys($sourcePath, $targetPath);
			$module = $this->getEncryptionModule($target);
			if ($module) {
				$module->update($targetPath, $this->uid, []);
			}
		}

		return true;
	}

	#[\Override]
	public function rmdir(string $path): bool {
		$result = $this->getWrapperStorage()->rmdir($path);
		$fullPath = $this->getFullPath($path);
		if ($result) {
			$this->clearUnencryptedSizes($fullPath);
		}
		if ($result
			&& $this->util->isExcluded($fullPath) === false
			&& $this->encryptionManager->isEnabled()
		) {
			$this->keyStorage->deleteAllFileKeys($fullPath);
		}

		return $result;
	}

	#[\Override]
	public function isReadable(string $path): bool {
		$isReadable = true;

		$metaData = $this->getMetaData($path);
		if (
			!$this->is_dir($path)
			&& isset($metaData['encrypted'])
			&& $metaData['encrypted'] === true
		) {
			$fullPath = $this->getFullPath($path);
			$module = $this->getEncryptionModule($path);
			$isReadable = $module->isReadable($fullPath, $this->uid);
		}

		return $this->getWrapperStorage()->isReadable($path) && $isReadable;
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		$sourcePath = $this->getFullPath($source);

		if ($this->util->isExcluded($sourcePath)) {
			return $this->getWrapperStorage()->copy($source, $target);
		}

		// need to stream copy file by file in case we copy between a encrypted
		// and a unencrypted storage
		$this->unlink($target);
		return $this->copyFromStorage($this, $source, $target);
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		// check if the file is stored in the array cache, this means that we
		// copy a file over to the versions folder, in this case we don't want to
		// decrypt it
		if ($this->arrayCache->hasKey('encryption_copy_version_' . $path)) {
			$this->arrayCache->remove('encryption_copy_version_' . $path);
			return $this->getWrapperStorage()->fopen($path, $mode);
		}

		if (!$this->enabled) {
			return $this->getWrapperStorage()->fopen($path, $mode);
		}

		$encryptionEnabled = $this->encryptionManager->isEnabled();
		$shouldEncrypt = false;
		$encryptionModule = null;
		$header = $this->getHeader($path);
		$signed = isset($header['signed']) && $header['signed'] === 'true';
		$fullPath = $this->getFullPath($path);
		$encryptionModuleId = $this->util->getEncryptionModuleId($header);

		if ($this->util->isExcluded($fullPath) === false) {
			$size = $unencryptedSize = 0;
			$realFile = $this->util->stripPartialFileExtension($path);
			$targetExists = $this->is_file($realFile) || $this->file_exists($path);
			$targetIsEncrypted = false;
			if ($targetExists) {
				// in case the file exists we require the explicit module as
				// specified in the file header - otherwise we need to fail hard to
				// prevent data loss on client side
				if (!empty($encryptionModuleId)) {
					$targetIsEncrypted = true;
					$encryptionModule = $this->encryptionManager->getEncryptionModule($encryptionModuleId);
				}

				if ($this->file_exists($path)) {
					$size = $this->getWrapperStorage()->filesize($path);
					$unencryptedSize = $this->filesize($path);
				} else {
					$size = $unencryptedSize = 0;
				}
			}

			try {
				if (
					$mode === 'w'
					|| $mode === 'w+'
					|| $mode === 'wb'
					|| $mode === 'wb+'
				) {
					// if we update a encrypted file with a un-encrypted one we change the db flag
					if ($targetIsEncrypted && $encryptionEnabled === false) {
						$cache = $this->getWrapperStorage()->getCache();
						$entry = $cache->get($path);
						$cache->update($entry->getId(), ['encrypted' => 0]);
					}
					if ($encryptionEnabled) {
						// if $encryptionModuleId is empty, the default module will be used
						$encryptionModule = $this->encryptionManager->getEncryptionModule($encryptionModuleId);
						$shouldEncrypt = $encryptionModule->shouldEncrypt($fullPath);
						$signed = true;
						// never taken from the header stored with the file
						$header['previousVersion'] = $this->movedVersions[$path] ?? 0;
					}
				} else {
					$info = $this->getCache()->get($path);
					// only get encryption module if we found one in the header
					// or if file should be encrypted according to the file cache
					if (!empty($encryptionModuleId)) {
						$encryptionModule = $this->encryptionManager->getEncryptionModule($encryptionModuleId);
						$shouldEncrypt = true;
					} elseif ($info !== false && $info['encrypted'] === true) {
						// we come from a old installation. No header and/or no module defined
						// but the file is encrypted. In this case we need to use the
						// OC_DEFAULT_MODULE to read the file
						$encryptionModule = $this->encryptionManager->getEncryptionModule('OC_DEFAULT_MODULE');
						$shouldEncrypt = true;
						$targetIsEncrypted = true;
					}
				}
			} catch (ModuleDoesNotExistsException $e) {
				$this->logger->warning('Encryption module "' . $encryptionModuleId . '" not found, file will be stored unencrypted', [
					'exception' => $e,
					'app' => 'core',
				]);
			}

			// encryption disabled on write of new file and write to existing unencrypted file -> don't encrypt
			if (!$this->shouldEncrypt($path)) {
				if (!$targetExists || !$targetIsEncrypted) {
					$shouldEncrypt = false;
				}
			}

			if ($shouldEncrypt === true && $encryptionModule !== null) {
				$this->encryptedPaths->set($this->util->stripPartialFileExtension($path), true);
				$headerSize = $this->getHeaderSize($path);
				if ($mode === 'r' && $headerSize === 0) {
					$firstBlock = $this->readFirstBlock($path);
					if (!$firstBlock) {
						throw new InvalidHeaderException("Unable to get header block for $path");
					} elseif (!str_starts_with($firstBlock, Util::HEADER_START)) {
						throw new InvalidHeaderException("Unable to get header size for $path, file doesn't start with encryption header");
					} else {
						throw new InvalidHeaderException("Unable to get header size for $path, even though file does start with encryption header");
					}
				}
				$source = $this->getWrapperStorage()->fopen($path, $mode);
				if (!is_resource($source)) {
					return false;
				}
				$handle = \OC\Files\Stream\Encryption::wrap($source, $path, $fullPath, $header,
					$this->uid, $encryptionModule, $this->getWrapperStorage(), $this, $this->util, $this->fileHelper, $mode,
					$size, $unencryptedSize, $headerSize, $signed);

				return $handle;
			}
		}

		return $this->getWrapperStorage()->fopen($path, $mode);
	}

	/**
	 * perform some plausibility checks if the unencrypted size is correct.
	 * If not, we calculate the correct unencrypted size and return it
	 *
	 * @param string $path internal path relative to the storage root
	 * @param int $unencryptedSize size of the unencrypted file
	 *
	 * @return int unencrypted size
	 */
	protected function verifyUnencryptedSize(string $path, int $unencryptedSize): int {
		$size = $this->getWrapperStorage()->filesize($path);
		$result = $unencryptedSize;

		if ($unencryptedSize < 0
			|| ($size > 0 && $unencryptedSize === $size)
			|| $unencryptedSize > $size
			|| ($unencryptedSize === 0 && $size > $this->util->getHeaderSize())
		) {
			// check if we already calculate the unencrypted size for the
			// given path to avoid recursions
			if (isset($this->fixUnencryptedSizeOf[$this->getFullPath($path)]) === false) {
				$this->fixUnencryptedSizeOf[$this->getFullPath($path)] = true;
				try {
					$result = $this->fixUnencryptedSize($path, $size, $unencryptedSize);
				} catch (\Exception $e) {
					$this->logger->error('Couldn\'t re-calculate unencrypted size for ' . $path, ['exception' => $e]);
				}
				unset($this->fixUnencryptedSizeOf[$this->getFullPath($path)]);
			}
		}

		return $result;
	}

	/**
	 * calculate the unencrypted size
	 *
	 * @param string $path internal path relative to the storage root
	 * @param int $size size of the physical file
	 * @param int $unencryptedSize size of the unencrypted file
	 */
	protected function fixUnencryptedSize(string $path, int $size, int $unencryptedSize): int {
		$headerSize = $this->getHeaderSize($path);
		$header = $this->getHeader($path);
		$encryptionModule = $this->getEncryptionModule($path);

		$stream = $this->getWrapperStorage()->fopen($path, 'r');

		// if we couldn't open the file we return the old unencrypted size
		if (!is_resource($stream)) {
			$this->logger->error('Could not open ' . $path . '. Recalculation of unencrypted size aborted.');
			return $unencryptedSize;
		}

		$newUnencryptedSize = 0;
		$size -= $headerSize;
		$blockSize = $this->util->getBlockSize();

		// if a header exists we skip it
		if ($headerSize > 0) {
			$this->fread_block($stream, $headerSize);
		}

		// fast path, else the calculation for $lastChunkNr is bogus
		if ($size === 0) {
			return 0;
		}

		// the block size depends on the encoding the module reads from the header
		$encryptionModule->begin($this->getFullPath($path), $this->uid, 'r', $header, []);
		$signed = isset($header['signed']) && $header['signed'] === 'true';
		$unencryptedBlockSize = $encryptionModule->getUnencryptedBlockSize($signed);

		// calculate last chunk nr
		// next highest is end of chunks, one subtracted is last one
		// we have to read the last chunk, we can't just calculate it (because of padding etc)
		$lastChunkNr = (int)ceil($size / $blockSize) - 1;
		// calculate last chunk position
		$lastChunkPos = ($lastChunkNr * $blockSize);
		// try to fseek to the last chunk, if it fails we have to read the whole file
		if (@fseek($stream, $lastChunkPos, SEEK_CUR) === 0) {
			$newUnencryptedSize += $lastChunkNr * $unencryptedBlockSize;
		}

		$lastChunkContentEncrypted = '';
		$count = $blockSize;

		while ($count > 0) {
			$data = $this->fread_block($stream, $blockSize);
			$count = strlen($data);
			$lastChunkContentEncrypted .= $data;
			if (strlen($lastChunkContentEncrypted) > $blockSize) {
				$newUnencryptedSize += $unencryptedBlockSize;
				$lastChunkContentEncrypted = substr($lastChunkContentEncrypted, $blockSize);
				$lastChunkNr++;
			}
		}

		fclose($stream);

		// we have to decrypt the last chunk to get it actual size
		$decryptedLastChunk = $encryptionModule->decrypt($lastChunkContentEncrypted, $lastChunkNr . 'end');
		$decryptedLastChunk .= $encryptionModule->end($this->getFullPath($path), $lastChunkNr . 'end');

		// calc the real file size with the size of the last chunk
		$newUnencryptedSize += strlen($decryptedLastChunk);

		$this->updateUnencryptedSize($this->getFullPath($path), $newUnencryptedSize);

		// write to cache if applicable
		$cache = $this->getWrapperStorage()->getCache();
		$entry = $cache->get($path);
		$cache->update($entry['fileid'], [
			'unencrypted_size' => $newUnencryptedSize
		]);

		return $newUnencryptedSize;
	}

	/**
	 * fread_block
	 *
	 * This function is a wrapper around the fread function.  It is based on the
	 * stream_read_block function from lib/private/Files/Streams/Encryption.php
	 * It calls stream read until the requested $blockSize was received or no remaining data is present.
	 * This is required as stream_read only returns smaller chunks of data when the stream fetches from a
	 * remote storage over the internet and it does not care about the given $blockSize.
	 *
	 * @param resource $handle the stream to read from
	 * @param int $blockSize Length of requested data block in bytes
	 * @return string Data fetched from stream.
	 */
	private function fread_block($handle, int $blockSize): string {
		$remaining = $blockSize;
		$data = '';

		do {
			$chunk = fread($handle, $remaining);
			$chunk_len = strlen($chunk);
			$data .= $chunk;
			$remaining -= $chunk_len;
		} while (($remaining > 0) && ($chunk_len > 0));

		return $data;
	}

	#[\Override]
	public function moveFromStorage(
		Storage\IStorage $sourceStorage,
		string $sourceInternalPath,
		string $targetInternalPath,
		$preserveMtime = true,
	): bool {
		if ($sourceStorage === $this) {
			return $this->rename($sourceInternalPath, $targetInternalPath);
		}

		// TODO clean this up once the underlying moveFromStorage in OC\Files\Storage\Wrapper\Common is fixed:
		// - call $this->getWrapperStorage()->moveFromStorage() instead of $this->copyBetweenStorage
		// - copy the file cache update from  $this->copyBetweenStorage to this method
		// - copy the copyKeys() call from  $this->copyBetweenStorage to this method
		// - remove $this->copyBetweenStorage

		if (!$sourceStorage->isDeletable($sourceInternalPath)) {
			return false;
		}

		$result = $this->copyBetweenStorage($sourceStorage, $sourceInternalPath, $targetInternalPath, $preserveMtime, true);
		if ($result) {
			$setPreserveCacheOnDelete = $sourceStorage->instanceOfStorage(ObjectStoreStorage::class) && !$this->instanceOfStorage(ObjectStoreStorage::class);
			if ($setPreserveCacheOnDelete) {
				/** @var ObjectStoreStorage $sourceStorage */
				$sourceStorage->setPreserveCacheOnDelete(true);
			}
			try {
				if ($sourceStorage->is_dir($sourceInternalPath)) {
					$result = $sourceStorage->rmdir($sourceInternalPath);
				} else {
					$result = $sourceStorage->unlink($sourceInternalPath);
				}
			} finally {
				if ($setPreserveCacheOnDelete) {
					/** @var ObjectStoreStorage $sourceStorage */
					$sourceStorage->setPreserveCacheOnDelete(false);
				}
			}
		}
		return $result;
	}

	#[\Override]
	public function copyFromStorage(
		Storage\IStorage $sourceStorage,
		string $sourceInternalPath,
		string $targetInternalPath,
		$preserveMtime = false,
		$isRename = false,
	): bool {
		// TODO clean this up once the underlying moveFromStorage in OC\Files\Storage\Wrapper\Common is fixed:
		// - call $this->getWrapperStorage()->copyFromStorage() instead of $this->copyBetweenStorage
		// - copy the file cache update from  $this->copyBetweenStorage to this method
		// - copy the copyKeys() call from  $this->copyBetweenStorage to this method
		// - remove $this->copyBetweenStorage

		return $this->copyBetweenStorage($sourceStorage, $sourceInternalPath, $targetInternalPath, $preserveMtime, $isRename);
	}

	/**
	 * Update the encrypted cache version in the database
	 */
	private function updateEncryptedVersion(
		Storage\IStorage $sourceStorage,
		string $sourceInternalPath,
		string $targetInternalPath,
		bool $isRename,
		bool $keepEncryptionVersion,
		int $movedVersion = 0,
	): void {
		$isEncrypted = $this->shouldEncrypt($targetInternalPath);
		$cacheInformation = [
			'encrypted' => $isEncrypted,
		];
		if ($isEncrypted) {
			$sourceCacheEntry = $sourceStorage->getCache()->get($sourceInternalPath);
			$targetCacheEntry = $this->getCache()->get($targetInternalPath);

			// Rename of the cache already happened, so we do the cleanup on the target
			if ($sourceCacheEntry === false && $targetCacheEntry !== false) {
				$isRename = false;
			}

			if ($keepEncryptionVersion) {
				// a 1:1 copy reuses the keys and the ciphertext of the source, so the
				// target stays at the version of the source
				if ($sourceCacheEntry !== false) {
					$encryptedVersion = (int)($sourceCacheEntry['encryptedVersion'] ?? 0);
				} elseif ($targetCacheEntry !== false) {
					$encryptedVersion = (int)($targetCacheEntry['encryptedVersion'] ?? 0);
				} else {
					// a file that is not in the file cache, e.g. a part file, is at version 1
					$encryptedVersion = 1;
				}
			} elseif ($movedVersion > 0) {
				// the encryption stream continued from the version of the moved file
				$encryptedVersion = $movedVersion + 1;
				if ($targetCacheEntry !== false) {
					// an object store keeps the cache entry the write created for the target
					$this->getCache()->put($targetInternalPath, ['encrypted' => true, 'encryptedVersion' => $encryptedVersion]);
				}
			} else {
				// The target was written through the encryption stream, which signs the
				// blocks with the version that follows the version of the file they
				// replaced and records it on the target's cache entry. A target that has
				// no cache entry was written at version 1.
				$encryptedVersion = $targetCacheEntry === false ? 1 : (int)($targetCacheEntry['encryptedVersion'] ?? 0);
			}

			// In case of a move operation from an unencrypted to an encrypted
			// storage the old encrypted version would stay with "0" while the
			// correct value would be "1". Thus we manually set the value to "1"
			// for those cases.
			// See also https://github.com/owncloud/core/issues/23078
			if ($encryptedVersion === 0) {
				$encryptedVersion = 1;
			}

			$cacheInformation['encryptedVersion'] = $encryptedVersion;
		}

		// in case of a rename we need to manipulate the source cache because
		// this information will be kept for the new target
		if ($isRename) {
			$sourceStorage->getCache()->put($sourceInternalPath, $cacheInformation);
		} else {
			$this->getCache()->put($targetInternalPath, $cacheInformation);
		}
	}

	/**
	 * copy file between two storages
	 * @throws \Exception
	 */
	private function copyBetweenStorage(
		Storage\IStorage $sourceStorage,
		string $sourceInternalPath,
		string $targetInternalPath,
		bool $preserveMtime,
		bool $isRename,
	): bool {
		// A copied file has a file key of its own (see below), so the versions of
		// it are encrypted again with that key like the file itself.
		$isVersionOfCopy = !$isRename
			&& $this->isVersion($sourceInternalPath)
			&& $this->isVersion($targetInternalPath);

		// all other versions use the key of the file they belong to, so they are
		// copied 1:1
		if (!$isVersionOfCopy
			&& ($this->isVersion($targetInternalPath) || $this->isVersion($sourceInternalPath))) {
			// remember that we try to create a version so that we can detect it during
			// fopen($sourceInternalPath) and by-pass the encryption in order to
			// create a 1:1 copy of the file
			$this->arrayCache->set('encryption_copy_version_' . $sourceInternalPath, true);
			$result = $this->getWrapperStorage()->copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
			$this->arrayCache->remove('encryption_copy_version_' . $sourceInternalPath);
			if ($result) {
				$info = $this->getCache('', $sourceStorage)->get($sourceInternalPath);
				// make sure that we update the unencrypted size for the version
				if (isset($info['encrypted']) && $info['encrypted'] === true) {
					$this->updateUnencryptedSize(
						$this->getFullPath($targetInternalPath),
						$info->getUnencryptedSize()
					);
				}
				$this->updateEncryptedVersion($sourceStorage, $sourceInternalPath, $targetInternalPath, $isRename, true);
			}
			return $result;
		}

		// A moved file keeps its file key, its versions are encrypted with it. So does
		// a file copied from one trash bin to another, its versions are moved there 1:1.
		// Any other copy gets a file key of its own when it is written: the signature
		// of a block does not cover the file it belongs to, so the blocks of files that
		// share a file key could be exchanged unnoticed.
		$keepFileKey = $isRename
			|| ($this->isInTrashbin($sourceInternalPath) && $this->isInTrashbin($targetInternalPath));

		// the files of a folder keep their keys one by one
		if ($sourceStorage->is_dir($sourceInternalPath)) {
			$dh = $sourceStorage->opendir($sourceInternalPath);
			if (!$this->is_dir($targetInternalPath)) {
				$result = $this->mkdir($targetInternalPath);
			} else {
				$result = true;
			}
			if (is_resource($dh)) {
				while ($result && ($file = readdir($dh)) !== false) {
					if (!Filesystem::isIgnoredDir($file)) {
						$result = $this->copyFromStorage($sourceStorage, $sourceInternalPath . '/' . $file, $targetInternalPath . '/' . $file, $preserveMtime, $isRename);
					}
				}
			}
		} else {
			$movedVersion = 0;
			// Without a cache entry the version the key was last used with is unknown,
			// so the target gets a file key of its own.
			$sourceCacheEntry = $keepFileKey ? $sourceStorage->getCache()->get($sourceInternalPath) : false;
			if ($sourceCacheEntry !== false && $sourceCacheEntry['encrypted']) {
				$this->keepFileKey($sourceStorage, $sourceInternalPath, $targetInternalPath);
				// A moved file keeps its file key, so its version must not start over:
				// blocks written before were signed with the same key and lower versions.
				$sourceVersion = (int)($sourceCacheEntry['encryptedVersion'] ?? 0);
				if ($isRename && $sourceVersion > 0) {
					$targetCacheEntry = $this->getCache()->get($targetInternalPath);
					$targetVersion = $targetCacheEntry === false ? 0 : (int)($targetCacheEntry['encryptedVersion'] ?? 0);
					$movedVersion = max($sourceVersion, $targetVersion);
					$this->movedVersions[$targetInternalPath] = $movedVersion;
				}
			} elseif ($sourceCacheEntry !== false && $this->areVersionsEncrypted($sourceStorage, $sourceInternalPath)) {
				// Keys at the path of a file that is not encrypted are left over from an
				// earlier state of it. Its versions are still encrypted with them, so
				// they are kept, but the version they were last used with is lost.
				$this->keepFileKey($sourceStorage, $sourceInternalPath, $targetInternalPath);
			}

			$source = false;
			$target = false;
			$skipVersion = false;
			try {
				$source = $sourceStorage->fopen($sourceInternalPath, 'r');
				$target = $this->fopen($targetInternalPath, 'w');
				if ($source === false || $target === false) {
					$result = false;
				} else {
					$result = stream_copy_to_stream($source, $target);
					if ($result !== false) {
						$result = true;
					}
				}
			} catch (GenericEncryptionException|InvalidHeaderException $e) {
				if (!$isVersionOfCopy) {
					throw $e;
				}
				// The copy could not read a 1:1 copy of the version either, as it has a file
				// key of its own. Such a version must not fail the copy of its file.
				$this->logger->warning('Could not encrypt version ' . $sourceInternalPath . ' again, it is not copied', ['exception' => $e]);
				$result = false;
				$skipVersion = true;
			} finally {
				unset($this->movedVersions[$targetInternalPath]);
				if ($source !== false) {
					fclose($source);
				}
				if ($target !== false) {
					fclose($target);
				}
			}
			if ($result) {
				if ($preserveMtime) {
					$this->touch($targetInternalPath, $sourceStorage->filemtime($sourceInternalPath));
				}
				$this->updateEncryptedVersion($sourceStorage, $sourceInternalPath, $targetInternalPath, $isRename, false, $movedVersion);
			} else {
				// delete partially written target file
				$this->unlink($targetInternalPath);
				// delete cache entry that was created by fopen
				$this->getCache()->remove($targetInternalPath);
			}
			if ($skipVersion) {
				$result = true;
			}
		}
		return $result;
	}

	#[\Override]
	public function getLocalFile(string $path): string|false {
		if ($this->encryptionManager->isEnabled()) {
			$cachedFile = $this->getCachedFile($path);
			if (is_string($cachedFile)) {
				return $cachedFile;
			}
		}
		return $this->getWrapperStorage()->getLocalFile($path);
	}

	#[\Override]
	public function isLocal(): bool {
		if ($this->encryptionManager->isEnabled()) {
			return false;
		}
		return $this->getWrapperStorage()->isLocal();
	}

	/**
	 * A direct download serves the stored bytes, which are encrypted for encrypted files.
	 */
	#[\Override]
	public function getDirectDownload(string $path): array|false {
		if ($this->isEncryptedInCache($path)) {
			return false;
		}
		return $this->getWrapperStorage()->getDirectDownload($path);
	}

	#[\Override]
	public function getDirectDownloadById(string $fileId): array|false {
		if ($this->isEncryptedInCache((int)$fileId)) {
			return false;
		}
		return $this->getWrapperStorage()->getDirectDownloadById($fileId);
	}

	/**
	 * Files without a cache entry are treated as encrypted.
	 */
	private function isEncryptedInCache(string|int $file): bool {
		$info = $this->getCache()->get($file);
		return $info === false || !empty($info['encrypted']);
	}

	#[\Override]
	public function stat(string $path): array|false {
		$stat = $this->getWrapperStorage()->stat($path);
		if (!$stat) {
			return false;
		}
		$fileSize = $this->filesize($path);
		$stat['size'] = $fileSize;
		$stat[7] = $fileSize;
		$stat['hasHeader'] = $this->getHeaderSize($path) > 0;
		return $stat;
	}

	#[\Override]
	public function hash(string $type, string $path, bool $raw = false): string|false {
		$fh = $this->fopen($path, 'rb');
		if ($fh === false) {
			return false;
		}
		$ctx = hash_init($type);
		hash_update_stream($ctx, $fh);
		fclose($fh);
		return hash_final($ctx, $raw);
	}

	/**
	 * return full path, including mount point
	 *
	 * @param string $path relative to mount point
	 * @return string full path including mount point
	 */
	protected function getFullPath(string $path): string {
		return Filesystem::normalizePath($this->mountPoint . '/' . $path);
	}

	/**
	 * read first block of encrypted file, typically this will contain the
	 * encryption header
	 */
	protected function readFirstBlock(string $path): string {
		$firstBlock = '';
		if ($this->getWrapperStorage()->is_file($path)) {
			$handle = $this->getWrapperStorage()->fopen($path, 'r');
			if ($handle === false) {
				return '';
			}
			$firstBlock = fread($handle, $this->util->getHeaderSize());
			fclose($handle);
		}
		return $firstBlock;
	}

	/**
	 * return header size of given file
	 */
	protected function getHeaderSize(string $path): int {
		$headerSize = 0;
		$realFile = $this->util->stripPartialFileExtension($path);
		if ($this->getWrapperStorage()->is_file($realFile)) {
			$path = $realFile;
		}
		$firstBlock = $this->readFirstBlock($path);

		if (str_starts_with($firstBlock, Util::HEADER_START)) {
			$headerSize = $this->util->getHeaderSize();
		}

		return $headerSize;
	}

	/**
	 * read header from file
	 */
	protected function getHeader(string $path): array {
		$realFile = $this->util->stripPartialFileExtension($path);
		$exists = $this->getWrapperStorage()->is_file($realFile);
		if ($exists) {
			$path = $realFile;
		}

		$result = [];

		$isEncrypted = $this->encryptedPaths->get($realFile);
		if (is_null($isEncrypted)) {
			$info = $this->getCache()->get($path);
			$isEncrypted = isset($info['encrypted']) && $info['encrypted'] === true;
		}

		if ($isEncrypted) {
			$firstBlock = $this->readFirstBlock($path);
			$result = $this->util->parseRawHeader($firstBlock);

			// if the header doesn't contain a encryption module we check if it is a
			// legacy file. If true, we add the default encryption module
			if (!isset($result[Util::HEADER_ENCRYPTION_MODULE_KEY]) && (!empty($result) || $exists)) {
				$result[Util::HEADER_ENCRYPTION_MODULE_KEY] = 'OC_DEFAULT_MODULE';
			}
		}

		return $result;
	}

	/**
	 * read encryption module needed to read/write the file located at $path
	 *
	 * @throws ModuleDoesNotExistsException
	 * @throws \Exception
	 */
	protected function getEncryptionModule(string $path): ?IEncryptionModule {
		$encryptionModule = null;
		$header = $this->getHeader($path);
		$encryptionModuleId = $this->util->getEncryptionModuleId($header);
		if (!empty($encryptionModuleId)) {
			try {
				$encryptionModule = $this->encryptionManager->getEncryptionModule($encryptionModuleId);
			} catch (ModuleDoesNotExistsException $e) {
				$this->logger->critical('Encryption module defined in "' . $path . '" not loaded!');
				throw $e;
			}
		}

		return $encryptionModule;
	}

	/**
	 * Remember the unencrypted size of a file until it is written to the file cache
	 *
	 * @param string $path path relative to data/
	 */
	public function updateUnencryptedSize(string $path, int|float $unencryptedSize): void {
		$this->unencryptedSize[$path] = $unencryptedSize;
	}

	/**
	 * Forget the remembered unencrypted sizes of a path and everything below it
	 *
	 * @param string $fullPath path relative to data/
	 */
	private function clearUnencryptedSizes(string $fullPath): void {
		$prefix = rtrim($fullPath, '/') . '/';
		foreach (array_keys($this->unencryptedSize) as $path) {
			if ($path === $fullPath || str_starts_with($path, $prefix)) {
				unset($this->unencryptedSize[$path]);
			}
		}
	}

	/**
	 * Re-key the remembered unencrypted sizes of a path and everything below it
	 *
	 * @param string $sourceFullPath path relative to data/
	 * @param string $targetFullPath path relative to data/
	 */
	private function moveUnencryptedSizes(string $sourceFullPath, string $targetFullPath): void {
		$sourcePrefix = rtrim($sourceFullPath, '/') . '/';
		$targetPrefix = rtrim($targetFullPath, '/') . '/';
		foreach ($this->unencryptedSize as $path => $size) {
			if ($path === $sourceFullPath) {
				$this->unencryptedSize[$targetFullPath] = $size;
			} elseif (str_starts_with($path, $sourcePrefix)) {
				$this->unencryptedSize[$targetPrefix . substr($path, strlen($sourcePrefix))] = $size;
			} else {
				continue;
			}
			unset($this->unencryptedSize[$path]);
		}
	}

	/**
	 * copy keys to new location
	 *
	 * @param string $source path relative to data/
	 * @param string $target path relative to data/
	 */
	protected function copyKeys(string $source, string $target): bool {
		if (!$this->util->isExcluded($source)) {
			return $this->keyStorage->copyKeys($source, $target);
		}

		return false;
	}

	/**
	 * Copy the keys of the source so that the target is encrypted with the same file key
	 */
	private function keepFileKey(Storage\IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): void {
		if ($sourceStorage->instanceOfStorage(Common::class) && $sourceStorage->getMountOption('mount_point')) {
			$mountPoint = $sourceStorage->getMountOption('mount_point');
			$source = Filesystem::normalizePath($mountPoint . '/' . $this->getPathInMountPointStorage($sourceStorage, $sourceInternalPath));
			$this->copyKeys($source, $this->getFullPath($targetInternalPath));
		} else {
			$this->logger->error('Could not find mount point, can\'t keep encryption keys');
		}
	}

	/**
	 * The versions of a file are copies of its stored content in the home storage
	 * of its owner, they can only be read with the key of the file if that storage
	 * is encrypted.
	 */
	private function areVersionsEncrypted(Storage\IStorage $storage, string $internalPath): bool {
		$owner = $storage->getOwner($internalPath);
		if ($owner === false) {
			return false;
		}
		try {
			return $this->encryptionManager->getEncryptionModule()->shouldEncrypt('/' . $owner . '/files_versions/' . basename($internalPath));
		} catch (ModuleDoesNotExistsException) {
			return false;
		}
	}

	/**
	 * A received share has no mount options of its own, it answers with those of
	 * the share owner's storage. Its internal path is relative to the shared node,
	 * so it has to be unjailed to name the same file below that mount point.
	 */
	private function getPathInMountPointStorage(Storage\IStorage $storage, string $internalPath): string {
		while ($storage instanceof Wrapper) {
			if ($storage instanceof Jail && $storage instanceof ISharedStorage) {
				$internalPath = $storage->getUnjailedPath($internalPath);
			}
			$storage = $storage->getWrapperStorage();
		}
		return $internalPath;
	}

	/**
	 * check if path points to a files version
	 */
	protected function isVersion(string $path): bool {
		$normalized = Filesystem::normalizePath($path);
		return substr($normalized, 0, strlen('/files_versions/')) === '/files_versions/';
	}

	/**
	 * check if path points to a file or folder in the trash bin
	 */
	protected function isInTrashbin(string $path): bool {
		return str_starts_with(Filesystem::normalizePath($path), '/files_trashbin/');
	}

	/**
	 * check if the given storage should be encrypted or not
	 */
	public function shouldEncrypt(string $path): bool {
		if (!$this->encryptionManager->isEnabled()) {
			return false;
		}
		$fullPath = $this->getFullPath($path);
		$mountPointConfig = $this->mount->getOption('encrypt', true);
		if ($mountPointConfig === false || $mountPointConfig === '') {
			return false;
		}

		try {
			$encryptionModule = $this->getEncryptionModule($fullPath);
		} catch (ModuleDoesNotExistsException $e) {
			return false;
		}

		if ($encryptionModule === null) {
			$encryptionModule = $this->encryptionManager->getEncryptionModule();
		}

		return $encryptionModule->shouldEncrypt($fullPath);
	}

	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int {
		// always fall back to fopen
		$target = $this->fopen($path, 'w');
		if ($target === false) {
			throw new GenericFileException("Failed to open $path for writing");
		}
		$count = stream_copy_to_stream($stream, $target);
		if ($count === false) {
			$result = false;
			$count = 0;
		} else {
			$result = true;
		}
		fclose($stream);
		fclose($target);

		// object store, stores the size after write and doesn't update this during scan
		// manually store the unencrypted size
		if ($result && $this->getWrapperStorage()->instanceOfStorage(ObjectStoreStorage::class) && $this->shouldEncrypt($path)) {
			$this->getCache()->put($path, ['unencrypted_size' => $count]);
		}

		return $count;
	}

	public function clearIsEncryptedCache(): void {
		$this->encryptedPaths->clear();
	}

	/**
	 * Allow temporarily disabling the wrapper
	 */
	public function setEnabled(bool $enabled): void {
		$this->enabled = $enabled;
	}

	/**
	 * Check if the on-disk data for a file has a valid encrypted header
	 *
	 * @param string $path
	 * @return bool
	 */
	public function hasValidHeader(string $path): bool {
		$firstBlock = $this->readFirstBlock($path);
		$header = $this->util->parseRawHeader($firstBlock);
		return (count($header) > 0);
	}
}
