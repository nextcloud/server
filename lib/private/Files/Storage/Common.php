<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Storage;

use OC\Files\Cache\Cache;
use OC\Files\Cache\CacheDependencies;
use OC\Files\Cache\Propagator;
use OC\Files\Cache\Scanner;
use OC\Files\Cache\Updater;
use OC\Files\Cache\Watcher;
use OC\Files\FilenameValidator;
use OC\Files\Filesystem;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Wrapper\Encryption;
use OC\Files\Storage\Wrapper\Jail;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Constants;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\IPropagator;
use OCP\Files\Cache\IScanner;
use OCP\Files\Cache\IUpdater;
use OCP\Files\Cache\IWatcher;
use OCP\Files\FileInfo;
use OCP\Files\ForbiddenException;
use OCP\Files\GenericFileException;
use OCP\Files\IFilenameValidator;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\InvalidPathException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IConstructableStorage;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IWriteStreamStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Server;
use OCP\Util;
use Override;
use Psr\Log\LoggerInterface;

/**
 * Storage backend class for providing common filesystem operation methods
 * which are not storage-backend specific.
 *
 * \OC\Files\Storage\Common is never used directly; it is extended by all other
 * storage backends, where its methods may be overridden, and additional
 * (backend-specific) methods are defined.
 *
 * Some \OC\Files\Storage\Common methods call functions which are first defined
 * in classes which extend it, e.g. $this->stat() .
 */
abstract class Common implements Storage, ILockingStorage, IWriteStreamStorage, IConstructableStorage {
	use LocalTempFileTrait;

	protected ?Cache $cache = null;
	protected ?Scanner $scanner = null;
	protected ?Watcher $watcher = null;
	protected ?Propagator $propagator = null;
	protected $storageCache;
	protected ?Updater $updater = null;

	protected array $mountOptions = [];
	protected $owner = null;

	private ?bool $shouldLogLocks = null;
	private ?LoggerInterface $logger = null;
	private ?IFilenameValidator $filenameValidator = null;

	private ?CacheDependencies $cacheDependencies = null;

	public function __construct(array $parameters) {
	}

	protected function remove(string $path): bool {
		if ($this->file_exists($path)) {
			if ($this->is_dir($path)) {
				return $this->rmdir($path);
			} elseif ($this->is_file($path)) {
				return $this->unlink($path);
			}
		}
		return false;
	}

	#[\Override]
	public function is_dir(string $path): bool {
		return $this->filetype($path) === 'dir';
	}

	#[\Override]
	public function is_file(string $path): bool {
		return $this->filetype($path) === 'file';
	}

	#[\Override]
	public function filesize(string $path): int|float|false {
		$type = $this->filetype($path);
		if ($type === false) {
			return false;
		}
		if ($type !== 'file') {
			return 0;
		} else {
			$stat = $this->stat($path);
			return $stat['size'] ?? 0;
		}
	}

	#[\Override]
	public function isReadable(string $path): bool {
		// at least check whether it exists
		// subclasses might want to implement this more thoroughly
		return $this->file_exists($path);
	}

	#[\Override]
	public function isUpdatable(string $path): bool {
		// at least check whether it exists
		// subclasses might want to implement this more thoroughly
		// a non-existing file/folder isn't updatable
		return $this->file_exists($path);
	}

	#[\Override]
	public function isCreatable(string $path): bool {
		if ($this->is_dir($path) && $this->isUpdatable($path)) {
			return true;
		}
		return false;
	}

	#[\Override]
	public function isDeletable(string $path): bool {
		if ($path === '' || $path === '/') {
			return $this->isUpdatable($path);
		}
		$parent = dirname($path);
		return $this->isUpdatable($parent) && $this->isUpdatable($path);
	}

	#[\Override]
	public function isSharable(string $path): bool {
		return $this->isReadable($path);
	}

	#[\Override]
	public function getPermissions(string $path): int {
		$permissions = 0;
		if ($this->isCreatable($path)) {
			$permissions |= Constants::PERMISSION_CREATE;
		}
		if ($this->isReadable($path)) {
			$permissions |= Constants::PERMISSION_READ;
		}
		if ($this->isUpdatable($path)) {
			$permissions |= Constants::PERMISSION_UPDATE;
		}
		if ($this->isDeletable($path)) {
			$permissions |= Constants::PERMISSION_DELETE;
		}
		if ($this->isSharable($path)) {
			$permissions |= Constants::PERMISSION_SHARE;
		}
		return $permissions;
	}

	#[\Override]
	public function filemtime(string $path): int|false {
		$stat = $this->stat($path);
		if (isset($stat['mtime']) && $stat['mtime'] > 0) {
			return $stat['mtime'];
		} else {
			return 0;
		}
	}

	#[\Override]
	public function file_get_contents(string $path): string|false {
		$handle = $this->fopen($path, 'r');
		if (!$handle) {
			return false;
		}
		$data = stream_get_contents($handle);
		fclose($handle);
		return $data;
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		$handle = $this->fopen($path, 'w');
		if (!$handle) {
			return false;
		}
		$this->removeCachedFile($path);
		$count = fwrite($handle, $data);
		fclose($handle);
		return $count;
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		// renaming a path onto itself must not remove anything: checked
		// before the directory handling, the removals and the copy; a
		// missing source is not a success
		if ($source === $target) {
			return $this->file_exists($source);
		}

		if ($this->is_dir($target)) {
			// a directory target keeps the previous behavior: an empty
			// directory is replaced, a non-empty one fails the removal and
			// the rename; a file target is never removed before the copy,
			// so a failed copy leaves both the source and the old target
			if (!$this->remove($target)) {
				return false;
			}
		}

		$this->removeCachedFile($source);
		return $this->copy($source, $target) && $this->remove($source);
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		// copying a path onto itself must not enter the directory handling
		// or the transfer: the directory branch removes the target first,
		// which would destroy the source; a missing source is not a success
		if ($source === $target) {
			return $this->file_exists($source);
		}

		if ($this->is_dir($source)) {
			$this->remove($target);
			$dir = $this->opendir($source);
			$this->mkdir($target);
			while (($file = readdir($dir)) !== false) {
				if (!Filesystem::isIgnoredDir($file)) {
					if (!$this->copy($source . '/' . $file, $target . '/' . $file)) {
						closedir($dir);
						return false;
					}
				}
			}
			closedir($dir);
			return true;
		}

		// The target is only opened for writing after the source has proven
		// readable, so a broken source never even truncates an existing
		// target. The byte count must match the source size exactly
		// afterwards.
		$sourceStream = $this->fopen($source, 'r');
		if ($sourceStream === false) {
			$this->removeCachedFile($target);
			return false;
		}
		try {
			$firstChunk = fread($sourceStream, 8 * 1024);
		} catch (\Throwable $e) {
			fclose($sourceStream);
			throw $e;
		}
		if ($firstChunk === false || ($firstChunk === '' && !feof($sourceStream))) {
			fclose($sourceStream);
			$this->removeCachedFile($target);
			Server::get(LoggerInterface::class)->warning("Failed to read data while copying $source to $target");
			return false;
		}
		$targetExisted = $this->file_exists($target);
		if ($targetExisted && $this->is_dir($target)) {
			// a file never replaces a directory target
			fclose($sourceStream);
			return false;
		}
		// an existing target is written in place and a failed in-place
		// write cannot undo the truncation, so the old bytes go into an
		// exclusively created sibling snapshot first and a failed replace
		// restores them from it; backends that can replace atomically do
		// not run through here at all
		$backupPath = null;
		$snapshotBytes = 0.0;
		// whether this call created the target itself, so a failed copy
		// can drop the partial file without touching anything else
		$targetOwned = false;
		if ($targetExisted) {
			try {
				$expectedTargetSize = $this->filesize($target);
			} catch (\Throwable $e) {
				// nothing has been touched yet: the target still holds its
				// bytes, only the open source handle has to go
				fclose($sourceStream);
				throw $e;
			}
			try {
				$backupPath = $this->claimExclusiveSibling($target);
			} catch (\Throwable $e) {
				// the claim failed before any name was touched: the target
				// still holds its bytes, only the open source handle goes
				fclose($sourceStream);
				throw $e;
			}
			if ($backupPath === null) {
				fclose($sourceStream);
				return false;
			}
			try {
				$snapshotBytes = $this->snapshotTarget($target, $backupPath);
			} catch (\Throwable $e) {
				fclose($sourceStream);
				$this->removeSnapshot($backupPath);
				throw $e;
			}
			if ($snapshotBytes === false
				|| !$this->snapshotIsComplete($expectedTargetSize, $snapshotBytes)) {
				// a snapshot that cannot be proven complete never backs a
				// replacement that truncates the target; the untouched
				// target is still the intact copy of the old bytes
				fclose($sourceStream);
				$this->removeSnapshot($backupPath);
				Server::get(LoggerInterface::class)->warning("Failed to read $target while copying $source to $target");
				return false;
			}
		}
		$openException = null;
		$openRefused = false;
		if ($targetExisted) {
			// the snapshot above backs this in-place write; an open
			// refusal does not prove the target untouched, because a
			// wrapper can truncate inside stream_open before it refuses,
			// so a refused or thrown open goes to the rollback with
			// everything that fails after it
			try {
				$targetStream = $this->fopen($target, 'w');
			} catch (\Throwable $e) {
				$openException = $e;
				$targetStream = false;
			}
		} else {
			try {
				$claim = $this->openExclusiveCreate($target);
			} catch (\Throwable $e) {
				// a real failure of the exclusive create travels on: the
				// target name stays free, only the open source handle goes
				fclose($sourceStream);
				throw $e;
			}
			if (is_resource($claim)) {
				// 'w' would truncate a file that raced into the name
				// between the exists check and this open, the exclusive
				// create fails the copy instead and leaves that foreign
				// file untouched, and the transfer runs through the very
				// handle the claim returned
				$targetStream = $claim;
				$targetOwned = true;
			} elseif ($claim === false) {
				// the backend refused the create without an error: the
				// name is not provably free, so 'w' is not safe either
				fclose($sourceStream);
				$this->removeCachedFile($target);
				return false;
			} else {
				// this backend has the known broken 'x' emulation: its
				// fopen('x') fails with the wrapper's refusal instead of
				// refusing a taken name, so the plain create open keeps the
				// exposure this backend has always had
				try {
					$targetStream = $this->fopen($target, 'w');
				} catch (\Throwable $e) {
					// nothing exists to roll back on a fresh target, but
					// the open source handle must not leak
					fclose($sourceStream);
					throw $e;
				}
			}
		}
		if ($targetStream === false && $openException === null) {
			if ($backupPath === null) {
				// a fresh target that could not be opened: nothing was
				// claimed and nothing truncated
				$this->removeCachedFile($target);
				return false;
			}
			// a refusal does not prove the target untouched: a wrapper
			// can truncate inside stream_open before it refuses, so with
			// a snapshot in place this is a failure like any later one
			$openRefused = true;
		}
		$result = false;
		$copied = 0.0;
		$exception = $openException;
		$closeError = null;
		try {
			if ($exception === null && !$openRefused) {
				// the chunk read above the target open goes out first; a short
				// write here fails the copy before the bulk transfer starts
				$flushed = true;
				if ($firstChunk !== '') {
					$flushed = fwrite($targetStream, $firstChunk) === strlen($firstChunk);
					$copied += strlen($firstChunk);
				}
				if ($flushed) {
					if (PHP_INT_SIZE === 8) {
						// 64-bit stream offsets cannot overflow, keep the fast path
						$count = stream_copy_to_stream($sourceStream, $targetStream);
						$result = ($count !== false);
						if ($count !== false) {
							$copied += (float)$count;
						}
					} else {
						// the stream fast paths overflow the 32-bit offset and
						// silently corrupt files larger than 2 GiB on 32-bit PHP:
						// copy in bounded int chunks, the byte counter stays
						// float; an empty read before feof is a broken stream,
						// not a success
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
					}
				}
				if ($result) {
					// a buffered backend accepts the bytes at fwrite and can
					// lose them at flush time: fclose does not surface that
					// failure, so the explicit flush is the checkable end of
					// the write
					$result = $this->finishWrite($targetStream);
				}
			}
		} catch (\Throwable $e) {
			// the failure travels on after the streams are closed and the
			// rollback ran, see below
			$exception = $e;
		} finally {
			// the writer closes before any rollback: a backend may refuse
			// a second open of the same path while the first is alive; a
			// failing close must not bypass the rollback, so both closes
			// are caught and travel like any other failure
			if (is_resource($targetStream)) {
				try {
					@fclose($targetStream);
				} catch (\Throwable $e) {
					$closeError = $e;
				}
			}
			try {
				fclose($sourceStream);
			} catch (\Throwable $e) {
				$closeError = $closeError ?? $e;
			}
		}
		// a stream wrapper can throw from stream_close, which the function
		// signatures of fclose cannot express, so psalm reads these catches
		// as dead code and the close checks below as redundant - both are
		// live, the close-failure tests prove them at runtime
		/** @psalm-suppress TypeDoesNotContainType, NoValue */
		if ($exception === null) {
			if ($closeError !== null) {
				// a failing close is a failed copy: the byte counters only
				// prove what the backend accepted, not what it kept
				$exception = $closeError;
				$result = false;
			}
		} elseif ($closeError !== null) {
			// the original failure stays the reported cause, the close
			// failure is logged instead of being dropped silently
			Server::get(LoggerInterface::class)->warning("Failed to close a stream while copying $source to $target: " . $closeError->getMessage());
		}
		$expected = false;
		if ($result) {
			try {
				$expected = $this->filesize($source);
			} catch (\Throwable $e) {
				// a size probe that fails after the bytes were transferred
				// is a failed copy like any other: the rollback below puts
				// the previous content back before the failure travels on
				$result = false;
				$exception = $e;
			}
		}
		if ($result) {
			// raw stat() can wrap sizes beyond 2^31 on 32-bit PHP: compare
			// only provably exact values, i.e. a float above PHP_INT_MAX
			// (LargeFileHelper) or any size a wrapped stat cannot lie
			// about (the copied count fits into int); a wrapped stat can
			// never represent a copied count beyond the int range, so such
			// a pair provably differs
			if ($expected !== false) {
				if ((float)$expected > (float)PHP_INT_MAX || $copied <= PHP_INT_MAX) {
					$result = ((float)$expected === $copied);
				} else {
					$result = false;
				}
			}
		}
		if ($exception === null && $result) {
			if ($backupPath !== null) {
				$this->removeSnapshot($backupPath);
			}
			$this->removeCachedFile($target);
			return true;
		}

		if ($backupPath !== null) {
			// the in-place write already truncated the target: put the old
			// bytes back before the failure travels on
			$restored = false;
			$restoreError = null;
			try {
				$restored = $this->restoreTarget($backupPath, $target, $snapshotBytes);
			} catch (\Throwable $e) {
				$restoreError = $e;
			}
			if ($restored) {
				$this->removeSnapshot($backupPath);
			} else {
				// double failure: the restore could not put the old bytes
				// back, so the snapshot is their only surviving copy; it
				// stays under a name nothing treats as a temporary part,
				// and the refusal is reported instead of silenced
				$message = "Failed to restore $target while copying $source to $target, the previous content was preserved in $backupPath";
				$previous = $exception ?? $restoreError;
				if ($previous !== null) {
					throw new \RuntimeException($message, 0, $previous);
				}
				Server::get(LoggerInterface::class)->error($message);
			}
		} elseif (!$targetExisted && $targetOwned) {
			// drop the partial file this call created
			$this->remove($target);
		}
		$this->removeCachedFile($target);
		if ($exception !== null) {
			throw $exception;
		}
		if ($openRefused) {
			// the open refused the handle after the snapshot was in
			// place: with the restore done, the old bytes are intact
			// either way
			Server::get(LoggerInterface::class)->warning("Failed to open $target for writing while copying $source to $target");
		} else {
			Server::get(LoggerInterface::class)->warning("Failed to write data while copying $source to $target");
		}
		return false;
	}

	/**
	 * Creates a sibling snapshot file of $target exclusively, so a name
	 * collision with a foreign file fails the copy instead of destroying
	 * the foreign file. The suffix stays off ".part": a snapshot kept by
	 * a failed restore is real data and must not be swept as a temporary
	 * upload part.
	 */
	private function claimExclusiveSibling(string $target): ?string {
		for ($i = 0; $i < 3; $i++) {
			$candidate = $target . '.' . bin2hex(random_bytes(6)) . '.snapshot';
			$claim = $this->openExclusiveCreate($candidate);
			if (is_resource($claim)) {
				fclose($claim);
				return $candidate;
			}
			if ($claim === null) {
				// the backend has the known broken 'x' emulation: reserve
				// the unguessable name with a plain create; nothing sweeps
				// this suffix and the name entropy bounds a collision
				try {
					$fh = @$this->fopen($candidate, 'w');
					if ($fh === false) {
						return null;
					}
					fclose($fh);
				} catch (\Throwable $e) {
					// the reservation failed with a transport error at write
					// end: the candidate was created by this call, so its
					// partial upload goes with it before the failure travels
					// on
					$this->unlink($candidate);
					$this->removeCachedFile($candidate);
					throw $e;
				}
				return $candidate;
			}
			// a file raced into the unguessable name, lose the race
		}
		return null;
	}

	/**
	 * Attempts the exclusive creation of $path and classifies the outcome,
	 * so a backend without working exclusive creation stays distinguishable
	 * from a taken name and from a real failure: a resource is the exclusive
	 * handle, false means the name is taken or otherwise unusable, null
	 * means the backend's fopen('x') failed with the known broken-emulation
	 * error (adapters that build the mode on a temporary file that exists
	 * already hand a false source to the stream wrapper, which refuses it),
	 * and any other error is a failed storage operation that travels on
	 * instead of unlocking a plain open. A returned handle counts as an
	 * exclusive create only because the backend honors the 'x' mode
	 * contract; a backend must not report success for a non-exclusive
	 * emulation.
	 *
	 * @return resource|false|null
	 */
	private function openExclusiveCreate(string $path) {
		try {
			$fh = @$this->fopen($path, 'x');
		} catch (\BadMethodCallException) {
			// the known signature of the broken 'x' emulation: only a temp
			// file was touched, the target name itself was not, so a
			// re-stat still tells a taken name from a free one and a file
			// that raced in between the exists check and this open refuses
			// the copy instead of being truncated by a plain open
			clearstatcache();
			if ($this->file_exists($path)) {
				return false;
			}
			return null;
		} catch (\Throwable $e) {
			// an access or I/O failure is no proof that the mode is
			// unsupported: a re-stat separates a raced-in name from a free
			// one, and a free name re-raises the failure rather than
			// falling back to a plain open that would mask it
			clearstatcache();
			if ($this->file_exists($path)) {
				return false;
			}
			throw $e;
		}
		if (is_resource($fh)) {
			return $fh;
		}
		return false;
	}

	/**
	 * A snapshot may back an in-place replace only when its byte count can
	 * be checked against a provably exact target size: a float above
	 * PHP_INT_MAX comes from the LargeFileHelper path, any size a wrapped
	 * stat cannot lie about is int range; a wrapped stat can never
	 * represent a real size beyond the int range, so such a pair provably
	 * differs. Without a usable size the round trip check of the restore
	 * is the only guard left.
	 */
	private function snapshotIsComplete(int|float|false $expectedTargetSize, float $snapshotBytes): bool {
		if ($expectedTargetSize === false) {
			return true;
		}
		if ((float)$expectedTargetSize > (float)PHP_INT_MAX || $snapshotBytes <= PHP_INT_MAX) {
			return (float)$expectedTargetSize === $snapshotBytes;
		}
		return false;
	}

	/**
	 * Streams the current bytes of $target into the snapshot file and
	 * returns their count, verifying the read ran to a real end of file.
	 *
	 * @return float|false
	 */
	private function snapshotTarget(string $target, string $backupPath): float|false {
		$targetStream = $this->fopen($target, 'r');
		if ($targetStream === false) {
			return false;
		}
		$backupStream = $this->fopen($backupPath, 'w');
		if ($backupStream === false) {
			fclose($targetStream);
			return false;
		}
		$copied = 0.0;
		$ok = true;
		try {
			for (;;) {
				$buf = fread($targetStream, 4 * 1024 * 1024);
				if ($buf === false) {
					$ok = false;
					break;
				}
				if ($buf === '') {
					if (!feof($targetStream)) {
						$ok = false;
					}
					break;
				}
				if (fwrite($backupStream, $buf) !== strlen($buf)) {
					$ok = false;
					break;
				}
				$copied += strlen($buf);
			}
			if ($ok) {
				// a buffered backend accepts the bytes at fwrite and can
				// lose them at flush time: an unchecked close would present
				// a snapshot the restore cannot actually read back
				$ok = $this->finishWrite($backupStream);
			}
		} finally {
			fclose($targetStream);
			if (is_resource($backupStream)) {
				@fclose($backupStream);
			}
		}
		if (!$ok) {
			return false;
		}
		return $copied;
	}

	/**
	 * Writes the snapshot back over $target and verifies the byte count.
	 */
	private function restoreTarget(string $backupPath, string $target, float $snapshotBytes): bool {
		$backupStream = $this->fopen($backupPath, 'r');
		if ($backupStream === false) {
			return false;
		}
		$targetStream = $this->fopen($target, 'w');
		if ($targetStream === false) {
			fclose($backupStream);
			return false;
		}
		$copied = 0.0;
		$ok = true;
		try {
			for (;;) {
				$buf = fread($backupStream, 4 * 1024 * 1024);
				if ($buf === false) {
					$ok = false;
					break;
				}
				if ($buf === '') {
					if (!feof($backupStream)) {
						$ok = false;
					}
					break;
				}
				if (fwrite($targetStream, $buf) !== strlen($buf)) {
					$ok = false;
					break;
				}
				$copied += strlen($buf);
			}
			if ($ok) {
				// a restore write that loses its bytes at flush time must
				// not be reported as the old content being back in place
				$ok = $this->finishWrite($targetStream);
			}
		} finally {
			fclose($backupStream);
			if (is_resource($targetStream)) {
				@fclose($targetStream);
			}
		}
		return $ok && $copied === $snapshotBytes;
	}

	/**
	 * Ends a write stream: the explicit flush is the checkable completion
	 * of a buffered write, fclose does not surface a failed flush and a
	 * backend can accept fwrite and lose the bytes at flush time.
	 *
	 * @param resource $stream closed here and set to null
	 */
	private function finishWrite(&$stream): bool {
		$ok = @fflush($stream) !== false;
		if (@fclose($stream) === false) {
			$ok = false;
		}
		$stream = null;
		return $ok;
	}

	private function removeSnapshot(string $backupPath): void {
		$this->unlink($backupPath);
		$this->removeCachedFile($backupPath);
	}

	#[\Override]
	public function getMimeType(string $path): string|false {
		if ($this->is_dir($path)) {
			return 'httpd/unix-directory';
		} elseif ($this->file_exists($path)) {
			return Server::get(IMimeTypeDetector::class)->detectPath($path);
		} else {
			return false;
		}
	}

	#[\Override]
	public function hash(string $type, string $path, bool $raw = false): string|false {
		$fh = $this->fopen($path, 'rb');
		if (!$fh) {
			return false;
		}
		$ctx = hash_init($type);
		hash_update_stream($ctx, $fh);
		fclose($fh);
		return hash_final($ctx, $raw);
	}

	#[\Override]
	public function getLocalFile(string $path): string|false {
		return $this->getCachedFile($path);
	}

	private function addLocalFolder(string $path, string $target): void {
		$dh = $this->opendir($path);
		if (is_resource($dh)) {
			while (($file = readdir($dh)) !== false) {
				if (!Filesystem::isIgnoredDir($file)) {
					if ($this->is_dir($path . '/' . $file)) {
						mkdir($target . '/' . $file);
						$this->addLocalFolder($path . '/' . $file, $target . '/' . $file);
					} else {
						$tmp = $this->toTmpFile($path . '/' . $file);
						rename($tmp, $target . '/' . $file);
					}
				}
			}
		}
	}

	protected function searchInDir(string $query, string $dir = ''): array {
		$files = [];
		$dh = $this->opendir($dir);
		if (is_resource($dh)) {
			while (($item = readdir($dh)) !== false) {
				if (Filesystem::isIgnoredDir($item)) {
					continue;
				}
				if (strstr(strtolower($item), strtolower($query)) !== false) {
					$files[] = $dir . '/' . $item;
				}
				if ($this->is_dir($dir . '/' . $item)) {
					$files = array_merge($files, $this->searchInDir($query, $dir . '/' . $item));
				}
			}
		}
		closedir($dh);
		return $files;
	}

	/**
	 * @inheritDoc
	 * Check if a file or folder has been updated since $time
	 *
	 * The method is only used to check if the cache needs to be updated. Storage backends that don't support checking
	 * the mtime should always return false here. As a result storage implementations that always return false expect
	 * exclusive access to the backend and will not pick up files that have been added in a way that circumvents
	 * Nextcloud filesystem.
	 */
	#[\Override]
	public function hasUpdated(string $path, int $time): bool {
		return $this->filemtime($path) > $time;
	}

	protected function getCacheDependencies(): CacheDependencies {
		if ($this->cacheDependencies === null) {
			$this->cacheDependencies = Server::get(CacheDependencies::class);
		}
		return $this->cacheDependencies;
	}

	#[\Override]
	public function getCache(string $path = '', ?IStorage $storage = null): ICache {
		if (!$storage) {
			$storage = $this;
		}
		/** @var self $storage */
		if (!isset($storage->cache)) {
			$storage->cache = new Cache($storage, $this->getCacheDependencies());
		}
		return $storage->cache;
	}

	#[\Override]
	public function getScanner(string $path = '', ?IStorage $storage = null): IScanner {
		if (!$storage) {
			$storage = $this;
		}
		if (!$storage->instanceOfStorage(self::class)) {
			throw new \InvalidArgumentException('Storage is not of the correct class');
		}
		if (!isset($storage->scanner)) {
			$storage->scanner = new Scanner($storage);
		}
		return $storage->scanner;
	}

	#[\Override]
	public function getWatcher(string $path = '', ?IStorage $storage = null): IWatcher {
		if (!$storage) {
			$storage = $this;
		}
		if (!isset($this->watcher)) {
			$this->watcher = new Watcher($storage);
			$globalPolicy = Server::get(IConfig::class)->getSystemValueInt('filesystem_check_changes', Watcher::CHECK_NEVER);
			$this->watcher->setPolicy((int)$this->getMountOption('filesystem_check_changes', $globalPolicy));
			$this->watcher->setCheckFilter($this->getMountOption('filesystem_check_filter'));
		}
		return $this->watcher;
	}

	#[\Override]
	public function getPropagator(?IStorage $storage = null): IPropagator {
		if (!$storage) {
			$storage = $this;
		}
		if (!$storage->instanceOfStorage(self::class)) {
			throw new \InvalidArgumentException('Storage is not of the correct class');
		}
		/** @var self $storage */
		if (!isset($storage->propagator)) {
			$config = Server::get(IConfig::class);
			$storage->propagator = new Propagator($storage, Server::get(IDBConnection::class), ['appdata_' . $config->getSystemValueString('instanceid')]);
		}
		return $storage->propagator;
	}

	#[\Override]
	public function getUpdater(?IStorage $storage = null): IUpdater {
		if (!$storage) {
			$storage = $this;
		}
		if (!$storage->instanceOfStorage(self::class)) {
			throw new \InvalidArgumentException('Storage is not of the correct class');
		}
		/** @var self $storage */
		if (!isset($storage->updater)) {
			$storage->updater = new Updater($storage);
		}
		return $storage->updater;
	}

	#[\Override]
	public function getStorageCache(?IStorage $storage = null): \OC\Files\Cache\Storage {
		/** @var Cache $cache */
		$cache = $this->getCache(storage: $storage);
		return $cache->getStorageCache();
	}

	#[\Override]
	public function getOwner(string $path): string|false {
		if ($this->owner === null) {
			$this->owner = \OC_User::getUser();
		}

		return $this->owner;
	}

	#[\Override]
	public function getETag(string $path): string|false {
		return uniqid();
	}

	/**
	 * clean a path, i.e. remove all redundant '.' and '..'
	 * making sure that it can't point to higher than '/'
	 *
	 * @param string $path The path to clean
	 * @return string cleaned path
	 */
	public function cleanPath(string $path): string {
		if (strlen($path) === 0 || $path[0] !== '/') {
			$path = '/' . $path;
		}

		$output = [];
		foreach (explode('/', $path) as $chunk) {
			if ($chunk === '..') {
				array_pop($output);
			} elseif ($chunk === '.') {
			} else {
				$output[] = $chunk;
			}
		}
		return implode('/', $output);
	}

	/**
	 * Test a storage for availability
	 */
	#[\Override]
	public function test(): bool {
		try {
			if ($this->stat('')) {
				return true;
			}
			Server::get(LoggerInterface::class)->info('External storage not available: stat() failed');
			return false;
		} catch (\Exception $e) {
			Server::get(LoggerInterface::class)->warning(
				'External storage not available: ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}
	}

	#[\Override]
	public function free_space(string $path): int|float|false {
		return FileInfo::SPACE_UNKNOWN;
	}

	#[\Override]
	public function isLocal(): bool {
		// the common implementation returns a temporary file by
		// default, which is not local
		return false;
	}

	/**
	 * Check if the storage is an instance of $class or is a wrapper for a storage that is an instance of $class
	 */
	#[\Override]
	public function instanceOfStorage(string $class): bool {
		if (ltrim($class, '\\') === 'OC\Files\Storage\Shared') {
			// FIXME Temporary fix to keep existing checks working
			$class = '\OCA\Files_Sharing\SharedStorage';
		}
		return is_a($this, $class);
	}

	#[Override]
	public function getDirectDownload(string $path): array|false {
		return false;
	}

	#[Override]
	public function getDirectDownloadById(string $fileId): array|false {
		return false;
	}

	#[\Override]
	public function verifyPath(string $path, string $fileName): void {
		$this->getFilenameValidator()
			->validateFilename($fileName);

		// verify also the path is valid
		if ($path && $path !== '/' && $path !== '.') {
			try {
				$this->verifyPath(dirname($path), basename($path));
			} catch (InvalidPathException $e) {
				// Ignore invalid file type exceptions on directories
				if ($e->getCode() !== FilenameValidator::INVALID_FILE_TYPE) {
					$l = Util::getL10N('lib');
					throw new InvalidPathException($l->t('Invalid parent path'), previous: $e);
				}
			}
		}
	}

	/**
	 * Get the filename validator
	 * (cached for performance)
	 */
	protected function getFilenameValidator(): IFilenameValidator {
		if ($this->filenameValidator === null) {
			$this->filenameValidator = Server::get(IFilenameValidator::class);
		}
		return $this->filenameValidator;
	}

	public function setMountOptions(array $options): void {
		$this->mountOptions = $options;
	}

	public function getMountOption(string $name, mixed $default = null): mixed {
		return $this->mountOptions[$name] ?? $default;
	}

	#[\Override]
	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath, bool $preserveMtime = false): bool {
		if ($sourceStorage === $this) {
			return $this->copy($sourceInternalPath, $targetInternalPath);
		}

		if ($sourceStorage->is_dir($sourceInternalPath)) {
			$dh = $sourceStorage->opendir($sourceInternalPath);
			$result = $this->mkdir($targetInternalPath);
			if (is_resource($dh)) {
				$result = true;
				while ($result && ($file = readdir($dh)) !== false) {
					if (!Filesystem::isIgnoredDir($file)) {
						$result &= $this->copyFromStorage($sourceStorage, $sourceInternalPath . '/' . $file, $targetInternalPath . '/' . $file);
					}
				}
			}
		} else {
			$source = $sourceStorage->fopen($sourceInternalPath, 'r');
			$result = false;
			if ($source) {
				try {
					$this->writeStream($targetInternalPath, $source);
					$result = true;
				} catch (NotPermittedException $e) {
					Server::get(LoggerInterface::class)->warning('Failed to copy stream to storage', ['exception' => $e]);
					throw new ForbiddenException($e->getMessage(), false, $e);
				} catch (\Exception $e) {
					Server::get(LoggerInterface::class)->warning('Failed to copy stream to storage', ['exception' => $e]);
				}
			}

			if ($result && $preserveMtime) {
				$mtime = $sourceStorage->filemtime($sourceInternalPath);
				$this->touch($targetInternalPath, is_int($mtime) ? $mtime : null);
			}

			if (!$result) {
				// delete partially written target file
				$this->unlink($targetInternalPath);
				// delete cache entry that was created by fopen
				$this->getCache()->remove($targetInternalPath);
			}
		}
		return (bool)$result;
	}

	/**
	 * Check if a storage is the same as the current one, including wrapped storages
	 */
	private function isSameStorage(IStorage $storage): bool {
		while ($storage->instanceOfStorage(Wrapper::class)) {
			/**
			 * @var Wrapper $storage
			 */
			$storage = $storage->getWrapperStorage();
		}

		return $storage === $this;
	}

	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		// check before resolving the jail, as that also drops any permission mask of the source
		if (!$sourceStorage->isDeletable($sourceInternalPath)) {
			return false;
		}

		if (
			!$sourceStorage->instanceOfStorage(Encryption::class)
			&& $this->isSameStorage($sourceStorage)
		) {
			// resolve any jailed paths
			while ($sourceStorage->instanceOfStorage(Jail::class)) {
				/**
				 * @var Jail $sourceStorage
				 */
				$sourceInternalPath = $sourceStorage->getUnjailedPath($sourceInternalPath);
				$sourceStorage = $sourceStorage->getUnjailedStorage();
			}

			return $this->rename($sourceInternalPath, $targetInternalPath);
		}

		$result = $this->copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath, true);
		if ($result) {
			// keeping the source cache entry preserves the file id when leaving an object
			// store, but between two object stores it would leave a dangling entry behind
			$preserveCacheOnDelete = $sourceStorage->instanceOfStorage(ObjectStoreStorage::class)
				&& !$this->instanceOfStorage(ObjectStoreStorage::class);
			if ($preserveCacheOnDelete) {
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
				if ($preserveCacheOnDelete) {
					/** @var ObjectStoreStorage $sourceStorage */
					$sourceStorage->setPreserveCacheOnDelete(false);
				}
			}
		}
		return $result;
	}

	#[\Override]
	public function getMetaData(string $path): ?array {
		if (Filesystem::isFileBlacklisted($path)) {
			throw new ForbiddenException('Invalid path: ' . $path, false);
		}

		$permissions = $this->getPermissions($path);
		if (!$permissions & Constants::PERMISSION_READ) {
			//can't read, nothing we can do
			return null;
		}

		$data = [];
		$data['mimetype'] = $this->getMimeType($path);
		$data['mtime'] = $this->filemtime($path);
		if ($data['mtime'] === false) {
			$data['mtime'] = time();
		}
		if ($data['mimetype'] === 'httpd/unix-directory') {
			$data['size'] = -1; //unknown
		} else {
			$data['size'] = $this->filesize($path);
		}
		$data['etag'] = $this->getETag($path);
		$data['storage_mtime'] = $data['mtime'];
		$data['permissions'] = $permissions;
		$data['name'] = basename($path);

		return $data;
	}

	#[\Override]
	public function acquireLock(string $path, int $type, ILockingProvider $provider): void {
		$logger = $this->getLockLogger();
		if ($logger) {
			$typeString = ($type === ILockingProvider::LOCK_SHARED) ? 'shared' : 'exclusive';
			$logger->info(
				sprintf(
					'acquire %s lock on "%s" on storage "%s"',
					$typeString,
					$path,
					$this->getId()
				),
				[
					'app' => 'locking',
				]
			);
		}
		try {
			$provider->acquireLock('files/' . md5($this->getId() . '::' . trim($path, '/')), $type, $this->getId() . '::' . $path);
		} catch (LockedException $e) {
			$e = new LockedException($e->getPath(), $e, $e->getExistingLock(), $path);
			if ($logger) {
				$logger->info($e->getMessage(), ['exception' => $e]);
			}
			throw $e;
		}
	}

	#[\Override]
	public function releaseLock(string $path, int $type, ILockingProvider $provider): void {
		$logger = $this->getLockLogger();
		if ($logger) {
			$typeString = ($type === ILockingProvider::LOCK_SHARED) ? 'shared' : 'exclusive';
			$logger->info(
				sprintf(
					'release %s lock on "%s" on storage "%s"',
					$typeString,
					$path,
					$this->getId()
				),
				[
					'app' => 'locking',
				]
			);
		}
		try {
			$provider->releaseLock('files/' . md5($this->getId() . '::' . trim($path, '/')), $type);
		} catch (LockedException $e) {
			$e = new LockedException($e->getPath(), $e, $e->getExistingLock(), $path);
			if ($logger) {
				$logger->info($e->getMessage(), ['exception' => $e]);
			}
			throw $e;
		}
	}

	#[\Override]
	public function changeLock(string $path, int $type, ILockingProvider $provider): void {
		$logger = $this->getLockLogger();
		if ($logger) {
			$typeString = ($type === ILockingProvider::LOCK_SHARED) ? 'shared' : 'exclusive';
			$logger->info(
				sprintf(
					'change lock on "%s" to %s on storage "%s"',
					$path,
					$typeString,
					$this->getId()
				),
				[
					'app' => 'locking',
				]
			);
		}
		try {
			$provider->changeLock('files/' . md5($this->getId() . '::' . trim($path, '/')), $type);
		} catch (LockedException $e) {
			$e = new LockedException($e->getPath(), $e, $e->getExistingLock(), $path);
			if ($logger) {
				$logger->info($e->getMessage(), ['exception' => $e]);
			}
			throw $e;
		}
	}

	private function getLockLogger(): ?LoggerInterface {
		if (is_null($this->shouldLogLocks)) {
			$this->shouldLogLocks = Server::get(IConfig::class)->getSystemValueBool('filelocking.debug', false);
			$this->logger = $this->shouldLogLocks ? Server::get(LoggerInterface::class) : null;
		}
		return $this->logger;
	}

	/**
	 * @return array{available: bool, last_checked: int}
	 */
	#[\Override]
	public function getAvailability(): array {
		return $this->getStorageCache()->getAvailability();
	}

	#[\Override]
	public function setAvailability(bool $isAvailable): void {
		$this->getStorageCache()->setAvailability($isAvailable);
	}

	#[\Override]
	public function setOwner(?string $user): void {
		$this->owner = $user;
	}

	#[\Override]
	public function needsPartFile(): bool {
		return true;
	}

	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int|float {
		$target = $this->fopen($path, 'w');
		if (!$target) {
			throw new GenericFileException("Failed to open $path for writing");
		}
		try {
			$count = stream_copy_to_stream($stream, $target);
			if ($count === false) {
				throw new GenericFileException('Failed to copy stream');
			}
		} finally {
			fclose($target);
			fclose($stream);
		}
		return $count;
	}

	#[\Override]
	public function getDirectoryContent(string $directory): \Traversable {
		$dh = $this->opendir($directory);

		if ($dh === false) {
			throw new StorageNotAvailableException('Directory listing failed');
		}

		if (is_resource($dh)) {
			$basePath = rtrim($directory, '/');
			while (($file = readdir($dh)) !== false) {
				if (!Filesystem::isIgnoredDir($file)) {
					$childPath = $basePath . '/' . trim($file, '/');
					$metadata = $this->getMetaData($childPath);
					if ($metadata !== null) {
						yield $metadata;
					}
				}
			}
		}
	}
}
