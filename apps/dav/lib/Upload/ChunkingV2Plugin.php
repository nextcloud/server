<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload;

use Exception;
use InvalidArgumentException;
use OC\Files\Filesystem;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Wrapper\Encryption;
use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\View;
use OC\Memcache\Memcached;
use OC\Memcache\Redis;
use OC_Hook;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\File;
use OCP\AppFramework\Http;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\ObjectStore\IObjectStoreMultiPartUpload;
use OCP\Files\Storage\IChunkedFileWrite;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageInvalidException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Exception\MethodNotAllowed;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\DAV\ICollection;
use Sabre\DAV\INode;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\Uri;

class ChunkingV2Plugin extends ServerPlugin {
	/** @var Server */
	private $server;
	/** @var UploadFolder */
	private $uploadFolder;
	/** @var ICache */
	private $cache;

	private ?string $uploadId = null;
	private ?string $uploadPath = null;
	private ?int $uploadTargetId = null;
	/**
	 * Absolute view path of the file that receives the parts directly when the destination
	 * is on another object storage than the upload folder: either the existing destination
	 * file or a part file next to it. Null when the upload goes through the upload folder.
	 */
	private ?string $uploadDirectPath = null;
	/** Whether uploadDirectPath is a part file created for this upload, rather than an existing file */
	private bool $uploadCreatedPartFile = false;

	private const string TEMP_TARGET = '.target';

	public const CACHE_KEY = 'chunking-v2';
	public const UPLOAD_TARGET_PATH = 'upload-target-path';
	public const UPLOAD_TARGET_ID = 'upload-target-id';
	public const UPLOAD_DIRECT_PATH = 'upload-direct-path';
	public const UPLOAD_STORAGE_ID = 'upload-storage-id';
	public const UPLOAD_CREATED_PART_FILE = 'upload-created-part-file';
	public const UPLOAD_ID = 'upload-id';

	private const string DESTINATION_HEADER = 'Destination';

	/**
	 * Lifetime of the chunked upload session metadata in the distributed cache.
	 *
	 * The TTL is refreshed on every successful chunk upload (sliding
	 * expiration), so it acts as an inactivity timeout rather than a hard
	 * wall-clock limit. Without the refresh an upload whose total duration
	 * exceeds this value would fail with "Missing metadata for chunked upload"
	 * even while chunks are still actively being uploaded.
	 */
	private const UPLOAD_SESSION_TTL = 72 * 60 * 60;

	public function __construct(ICacheFactory $cacheFactory) {
		$this->cache = $cacheFactory->createDistributed(self::CACHE_KEY);
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function initialize(Server $server) {
		$server->on('beforeMethod:GET', $this->forbiddenMethod(...));
		$server->on('beforeMethod:COPY', $this->forbiddenMethod(...));
		$server->on('beforeMethod:PUT', [$this, 'beforePut']);
		$server->on('beforeMethod:DELETE', [$this, 'beforeDelete']);
		$server->on('beforeMove', [$this, 'beforeMove'], 90);
		$server->on('afterMethod:MKCOL', [$this, 'afterMkcol']);

		$this->server = $server;
	}

	/**
	 * @throws MethodNotAllowed
	 */
	public function forbiddenMethod(RequestInterface $request) {
		try {
			$sourceNode = $this->server->tree->getNodeForPath($request->getPath());

			$isIntermediateUpload = $sourceNode instanceof FutureFile
				|| $sourceNode instanceof UploadFile
				|| ($sourceNode instanceof UploadFolder && $request->getMethod() === 'COPY');
			if ($isIntermediateUpload) {
				if ($request->getMethod() === 'GET') {
					throw new MethodNotAllowed('Reading intermediate uploads is not allowed');
				} else {
					throw new MethodNotAllowed('Intermediate uploads must be finalized using MOVE');
				}
			}
		} catch (NotFound) {
			// The node could not be resolved (yet), e.g. because the targeted
			// collection is provided by another app and not registered on the
			// tree at this point. This is no intermediate upload, so let the
			// regular request handling deal with it (and report any 404).
		}

		return true;
	}

	/**
	 * @param string $path
	 * @param bool $createIfNotExists
	 * @return FutureFile|UploadFile|ICollection|INode
	 * @throws Forbidden if the file already exists, but is not updateable
	 */
	private function getUploadFile(string $path, bool $createIfNotExists = false) {
		try {
			$actualFile = $this->server->tree->getNodeForPath($path);
			if ($actualFile instanceof File) {
				$node = $actualFile->getNode();
				// check that the node has update permissions
				if (!$node->isUpdateable()) {
					throw new Forbidden();
				}
				// Only directly upload to the target file if it is on the same storage
				// There may be further potential to optimize here by also uploading
				// to other storages directly. This would require to also carefully pick
				// the storage/path used in getStorage()
				if ($this->uploadFolder->getStorage()->getId() === $node->getStorage()->getId()) {
					return $actualFile;
				}
			}
		} catch (NotFound) {
			// If there is no target file we upload to the upload folder first
		}

		// Use file in the upload directory that will be copied or moved afterwards
		if ($createIfNotExists) {
			$this->uploadFolder->createFile(self::TEMP_TARGET);
		}

		/** @var UploadFile $uploadFile */
		$uploadFile = $this->uploadFolder->getChild(self::TEMP_TARGET);
		return $uploadFile->getFile();
	}

	public function afterMkcol(RequestInterface $request, ResponseInterface $response): bool {
		try {
			$this->prepareUpload($request->getPath());
			$this->checkPrerequisites(false);
		} catch (BadRequest|StorageInvalidException|NotFound $e) {
			return true;
		}

		$this->uploadPath = $this->server->calculateUri($this->server->httpRequest->getHeader(self::DESTINATION_HEADER));
		$directTarget = $this->prepareDirectTarget($this->uploadPath);
		if ($directTarget !== null) {
			[$this->uploadDirectPath, $this->uploadTargetId, $this->uploadCreatedPartFile] = $directTarget;
		} else {
			$targetFile = $this->getUploadFile($this->uploadPath, true);
			$this->uploadTargetId = $targetFile->getId();
		}
		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);

		$this->uploadId = $storage->startChunkedWrite($storagePath);
		if ($this->uploadDirectPath !== null) {
			$this->uploadFolder->addDirectUploadJob($this->uploadDirectPath, $this->uploadTargetId, $this->uploadId, $this->uploadCreatedPartFile);
		}

		$this->storeUploadSession();

		$response->setStatus(Http::STATUS_CREATED);
		return true;
	}

	public function beforePut(RequestInterface $request, ResponseInterface $response): bool {
		try {
			$this->prepareUpload(dirname($request->getPath()));
			$this->checkPrerequisites();
		} catch (StorageInvalidException|BadRequest|NotFound $e) {
			return true;
		}

		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);

		$chunkName = basename($request->getPath());
		$partId = is_numeric($chunkName) ? (int)$chunkName : -1;
		if (!($partId >= 1 && $partId <= 10000)) {
			throw new BadRequest('Invalid chunk name, must be numeric between 1 and 10000');
		}

		if ($this->uploadDirectPath !== null) {
			$this->putDirectChunk($storage, $storagePath, (string)$partId, $request);
			$response->setStatus(201);
			return false;
		}

		$uploadFile = $this->getUploadFile($this->uploadPath);
		$tempTargetFile = null;

		$additionalSize = (int)$request->getHeader('Content-Length');
		if ($this->uploadFolder->childExists(self::TEMP_TARGET) && $this->uploadPath) {
			/** @var UploadFile $tempTargetFile */
			$tempTargetFile = $this->uploadFolder->getChild(self::TEMP_TARGET);
			[$destinationDir, $destinationName] = Uri\split($this->uploadPath);
			/** @var Directory $destinationParent */
			$destinationParent = $this->server->tree->getNodeForPath($destinationDir);
			$free = $destinationParent->getNode()->getFreeSpace();
			$newSize = $tempTargetFile->getSize() + $additionalSize;
			if ($free >= 0 && ($tempTargetFile->getSize() > $free || $newSize > $free)) {
				throw new InsufficientStorage("Insufficient space in $this->uploadPath");
			}
		}

		$stream = $request->getBodyAsStream();
		$storage->putChunkedWritePart($storagePath, $this->uploadId, (string)$partId, $stream, $additionalSize);

		// Refresh the session metadata TTL on every successful chunk
		$this->storeUploadSession();

		if ($tempTargetFile) {
			$storage->getCache()->update($uploadFile->getId(), ['size' => $uploadFile->getSize() + $additionalSize]);
			$storage->getPropagator()->propagateChange($tempTargetFile->getInternalPath(), time(), $additionalSize);
		}

		$response->setStatus(201);
		return false;
	}

	public function beforeMove($sourcePath, $destination): bool {
		try {
			$this->prepareUpload(dirname($sourcePath));
			$this->checkPrerequisites();
		} catch (StorageInvalidException|BadRequest|NotFound|PreconditionFailed $e) {
			return true;
		}
		[$destinationDir, $destinationName] = Uri\split($destination);
		/** @var Directory $destinationParent */
		$destinationParent = $this->server->tree->getNodeForPath($destinationDir);
		$destinationExists = $destinationParent->childExists($destinationName);

		if ($this->uploadDirectPath !== null) {
			// The parts already went to the file picked for this destination at MKCOL
			if ($destination !== $this->uploadPath) {
				throw new BadRequest('The destination must be the one given when the upload was created');
			}
			if (!$this->uploadCreatedPartFile) {
				$existing = $destinationExists ? $destinationParent->getChild($destinationName) : null;
				if (!$existing instanceof File || $existing->getId() !== $this->uploadTargetId) {
					throw new PreconditionFailed('The destination changed during the upload');
				}
				if (!$existing->getNode()->isUpdateable()) {
					throw new Forbidden();
				}
			}
		}

		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);

		$targetFileId = $this->uploadDirectPath !== null
			? $this->uploadTargetId
			: $this->getUploadFile($this->uploadPath)->getId();

		// allow sync clients to send the modification and creation time along in a header
		$updateFileInfo = [];
		if ($this->server->httpRequest->getHeader('X-OC-MTime') !== null) {
			$updateFileInfo['mtime'] = $this->sanitizeMtime($this->server->httpRequest->getHeader('X-OC-MTime'));
			$this->server->httpResponse->setHeader('X-OC-MTime', 'accepted');
		}
		if ($this->server->httpRequest->getHeader('X-OC-CTime') !== null) {
			$updateFileInfo['creation_time'] = $this->sanitizeMtime($this->server->httpRequest->getHeader('X-OC-CTime'));
			$this->server->httpResponse->setHeader('X-OC-CTime', 'accepted');
		}
		$updateFileInfo['mimetype'] = \OCP\Server::get(IMimeTypeDetector::class)->detectPath($destinationName);

		if ($storage->instanceOfStorage(ObjectStoreStorage::class) && $storage->getObjectStore() instanceof IObjectStoreMultiPartUpload) {
			/** @var ObjectStoreStorage $storage */
			/** @var IObjectStoreMultiPartUpload $objectStore */
			$objectStore = $storage->getObjectStore();
			$parts = $objectStore->getMultipartUploads($storage->getURN($targetFileId), $this->uploadId);
			$size = 0;
			foreach ($parts as $part) {
				$size += $part['Size'];
			}
			$free = $destinationParent->getNode()->getFreeSpace();
			if ($free >= 0 && ($size > $free)) {
				throw new InsufficientStorage("Insufficient space in $this->uploadPath");
			}
		}

		$destinationInView = $destinationParent->getFileInfo()->getPath() . '/' . $destinationName;
		$this->completeChunkedWrite($destinationInView);

		$rootView = new View();
		$rootView->putFileInfo($destinationInView, $updateFileInfo);
		// drop cached nodes of the destination folder so later lookups read the updated etag and size
		$this->server->tree->markDirty($destinationDir);

		$sourceNode = $this->server->tree->getNodeForPath($sourcePath);
		if ($sourceNode instanceof FutureFile) {
			$this->uploadFolder->delete();
		}

		$this->server->emit('afterMove', [$sourcePath, $destination]);
		$this->server->emit('afterUnbind', [$sourcePath]);
		$this->server->emit('afterBind', [$destination]);

		$response = $this->server->httpResponse;
		$response->setHeader('Content-Type', 'application/xml; charset=utf-8');
		$response->setHeader('Content-Length', '0');
		$response->setStatus($destinationExists ? Http::STATUS_NO_CONTENT : Http::STATUS_CREATED);
		return false;
	}

	public function beforeDelete(RequestInterface $request, ResponseInterface $response) {
		try {
			// Clients cancel by deleting the upload folder itself, without a Destination header
			$path = $request->getPath();
			$isUploadFolder = $this->server->tree->getNodeForPath($path) instanceof UploadFolder;
			$this->prepareUpload($isUploadFolder ? $path : dirname($path));
			$this->checkPrerequisites(true, false);
		} catch (StorageInvalidException|BadRequest|NotFound $e) {
			return true;
		}

		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);
		$storage->cancelChunkedWrite($storagePath, $this->uploadId);
		if ($this->uploadDirectPath !== null && $this->uploadCreatedPartFile) {
			// The placeholder next to the destination only existed for this upload
			$storage->unlink($storagePath);
		}
		return true;
	}

	/**
	 * @throws BadRequest
	 * @throws PreconditionFailed
	 * @throws StorageInvalidException
	 */
	private function checkPrerequisites(bool $checkUploadMetadata = true, bool $requireDestination = true): void {
		$distributedCacheConfig = \OCP\Server::get(IConfig::class)->getSystemValue('memcache.distributed', null);

		if ($distributedCacheConfig === null || (!$this->cache instanceof Redis && !$this->cache instanceof Memcached)) {
			throw new BadRequest('Skipping chunking v2 since no proper distributed cache is available');
		}
		if (!$this->uploadFolder instanceof UploadFolder || ($requireDestination && empty($this->server->httpRequest->getHeader(self::DESTINATION_HEADER)))) {
			throw new BadRequest('Skipping chunked file writing as the destination header was not passed');
		}
		if (!$this->uploadFolder->getStorage()->instanceOfStorage(IChunkedFileWrite::class)) {
			throw new StorageInvalidException('Storage does not support chunked file writing');
		}
		if ($this->uploadFolder->getStorage()->instanceOfStorage(Encryption::class)) {
			throw new StorageInvalidException('Chunked file writing is not supported with server-side encryption');
		}
		if ($this->uploadFolder->getStorage()->instanceOfStorage(ObjectStoreStorage::class) && !$this->uploadFolder->getStorage()->getObjectStore() instanceof IObjectStoreMultiPartUpload) {
			throw new StorageInvalidException('Storage does not support multi part uploads');
		}

		if ($checkUploadMetadata) {
			if ($this->uploadId === null || $this->uploadPath === null) {
				throw new PreconditionFailed('Missing metadata for chunked upload. The distributed cache does not hold the information of previous requests.');
			}
		}
	}

	/**
	 * @return array [IStorage, string]
	 */
	private function getUploadStorage(string $targetPath): array {
		if ($this->uploadDirectPath !== null) {
			return $this->getDirectLocation();
		}
		$storage = $this->uploadFolder->getStorage();
		$targetFile = $this->getUploadFile($targetPath);
		return [$storage, $targetFile->getInternalPath()];
	}

	protected function sanitizeMtime(string $mtimeFromRequest): int {
		if (!is_numeric($mtimeFromRequest)) {
			throw new InvalidArgumentException('X-OC-MTime header must be an integer (unix timestamp).');
		}

		return (int)$mtimeFromRequest;
	}

	/**
	 * @throws NotFound
	 */
	public function prepareUpload($path): void {
		$this->uploadFolder = $this->server->tree->getNodeForPath($path);
		$uploadMetadata = $this->cache->get($this->uploadFolder->getName());
		// The key is only the folder name, so ignore a session another user stored under the same name
		if (isset($uploadMetadata[self::UPLOAD_STORAGE_ID]) && $uploadMetadata[self::UPLOAD_STORAGE_ID] !== $this->uploadFolder->getStorage()->getId()) {
			$uploadMetadata = null;
		}
		$this->uploadId = $uploadMetadata[self::UPLOAD_ID] ?? null;
		$this->uploadPath = $uploadMetadata[self::UPLOAD_TARGET_PATH] ?? null;
		$this->uploadTargetId = $uploadMetadata[self::UPLOAD_TARGET_ID] ?? null;
		$this->uploadDirectPath = $uploadMetadata[self::UPLOAD_DIRECT_PATH] ?? null;
		$this->uploadCreatedPartFile = $uploadMetadata[self::UPLOAD_CREATED_PART_FILE] ?? false;
	}

	/**
	 * Persist the chunked upload session metadata in the distributed cache and
	 * (re)set its TTL to provide a sliding expiration based on activity rather than a fixed lifetime.
	 */
	private function storeUploadSession(): void {
		if ($this->uploadId === null || $this->uploadPath === null || $this->uploadTargetId === null) {
			return;
		}

		$this->cache->set($this->uploadFolder->getName(), [
			self::UPLOAD_ID => $this->uploadId,
			self::UPLOAD_TARGET_PATH => $this->uploadPath,
			self::UPLOAD_TARGET_ID => $this->uploadTargetId,
			self::UPLOAD_DIRECT_PATH => $this->uploadDirectPath,
			self::UPLOAD_STORAGE_ID => $this->uploadFolder->getStorage()->getId(),
			self::UPLOAD_CREATED_PART_FILE => $this->uploadCreatedPartFile,
		], self::UPLOAD_SESSION_TTL);
	}

	/**
	 * Pick the file that receives the parts directly when the destination is on another
	 * object storage than the upload folder (a share or team folder in another bucket).
	 *
	 * Assembling in the upload folder and moving afterwards would make the move copy the
	 * whole file through PHP, as object stores can only move metadata within one bucket.
	 *
	 * @return array{string, int, bool}|null absolute view path and file id of the receiving file,
	 *                                       and whether it is a part file created for this upload,
	 *                                       or null to keep using the upload folder
	 * @throws Forbidden if the destination exists but is not updateable
	 */
	private function prepareDirectTarget(string $destinationPath): ?array {
		[$destinationDir, $destinationName] = Uri\split($destinationPath);
		try {
			$parent = $this->server->tree->getNodeForPath($destinationDir);
		} catch (NotFound) {
			return null;
		}
		if (!$parent instanceof Directory) {
			return null;
		}
		$parentNode = $parent->getNode();
		if ($parentNode->getStorage()->getId() === $this->uploadFolder->getStorage()->getId()) {
			// Same storage: the existing code already uploads in place or moves only metadata
			return null;
		}

		if ($parent->childExists($destinationName)) {
			$existing = $parent->getChild($destinationName);
			if (!$existing instanceof File) {
				return null;
			}
			$node = $existing->getNode();
			if (!$node->isUpdateable()) {
				throw new Forbidden();
			}
			$location = $this->getObjectStoreLocation($node->getStorage(), $node->getId());
			if ($location === null || $this->isUploadBucket($location[0])) {
				return null;
			}
			return [$node->getPath(), $node->getId(), false];
		}

		if (!$parentNode->isCreatable()) {
			return null;
		}
		$location = $this->getObjectStoreLocation($parentNode->getStorage(), $parentNode->getId());
		if ($location === null || $this->isUploadBucket($location[0])) {
			return null;
		}
		[$objectStoreStorage, $parentInternalPath] = $location;

		// No hooks fire for a part file until it is renamed to its final name in
		// completeDirectChunkedWrite(); it does show in listings while the upload runs
		$partName = $destinationName . '.ocTransferId' . $this->uploadFolder->getName() . '.part';
		$partInternalPath = ltrim($parentInternalPath . '/' . $partName, '/');
		if (!$objectStoreStorage->touch($partInternalPath)) {
			return null;
		}
		$partId = $objectStoreStorage->getCache()->getId($partInternalPath);
		if ($partId < 0) {
			return null;
		}
		return [$parentNode->getPath() . '/' . $partName, $partId, true];
	}

	/**
	 * Within one bucket a move only changes metadata, so the upload folder is still the better place.
	 */
	private function isUploadBucket(ObjectStoreStorage $storage): bool {
		$uploadStorage = self::unwrapObjectStore($this->uploadFolder->getStorage());
		return $storage->getObjectStore()->getStorageId() === $uploadStorage->getObjectStore()->getStorageId();
	}

	/**
	 * @internal for UploadFolder; the caller checks instanceOfStorage(ObjectStoreStorage::class) first
	 */
	public static function unwrapObjectStore(IStorage $storage): ObjectStoreStorage {
		/** @var ObjectStoreStorage */
		return $storage instanceof Wrapper ? $storage->getInstanceOfStorage(ObjectStoreStorage::class) : $storage;
	}

	/**
	 * The object store storage below any share jail or other wrapper, and the path of a file in it.
	 *
	 * @return array{ObjectStoreStorage, string}|null null when the storage cannot take multipart uploads
	 */
	private function getObjectStoreLocation(IStorage $storage, int $fileId): ?array {
		if (!$storage->instanceOfStorage(ObjectStoreStorage::class) || $storage->instanceOfStorage(Encryption::class)) {
			return null;
		}
		$objectStoreStorage = self::unwrapObjectStore($storage);
		if (!$objectStoreStorage->getObjectStore() instanceof IObjectStoreMultiPartUpload) {
			return null;
		}
		$path = $objectStoreStorage->getCache()->getPathById($fileId);
		return $path === null ? null : [$objectStoreStorage, $path];
	}

	/**
	 * @return array{ObjectStoreStorage, string}
	 * @throws NotFound if the receiving file is gone
	 */
	private function getDirectLocation(): array {
		try {
			$node = \OCP\Server::get(IRootFolder::class)->get($this->uploadDirectPath);
		} catch (NotFoundException) {
			$node = null;
		}
		$location = ($node !== null && $node->getId() === $this->uploadTargetId)
			? $this->getObjectStoreLocation($node->getStorage(), $this->uploadTargetId)
			: null;
		if ($location === null) {
			throw new NotFound('The file receiving this upload does not exist anymore');
		}
		return $location;
	}

	/**
	 * @throws InsufficientStorage
	 */
	private function putDirectChunk(ObjectStoreStorage $storage, string $storagePath, string $partId, RequestInterface $request): void {
		$additionalSize = (int)$request->getHeader('Content-Length');
		/** @var IObjectStoreMultiPartUpload $objectStore */
		$objectStore = $storage->getObjectStore();
		$currentSize = array_sum(array_column($objectStore->getMultipartUploads($storage->getURN($this->uploadTargetId), $this->uploadId), 'Size'));

		[$destinationDir] = Uri\split($this->uploadPath);
		/** @var Directory $destinationParent */
		$destinationParent = $this->server->tree->getNodeForPath($destinationDir);
		$free = $destinationParent->getNode()->getFreeSpace();
		if ($free >= 0 && $currentSize + $additionalSize > $free) {
			throw new InsufficientStorage("Insufficient space in $this->uploadPath");
		}

		$storage->putChunkedWritePart($storagePath, $this->uploadId, $partId, $request->getBodyAsStream(), $additionalSize);
		$this->uploadFolder->markActive();
		$this->storeUploadSession();
	}

	private function completeDirectChunkedWrite(string $targetAbsolutePath): void {
		[$storage, $storagePath] = $this->getDirectLocation();
		$view = new View();
		$isPartFile = $this->uploadCreatedPartFile;
		$exists = \OCP\Server::get(IRootFolder::class)->nodeExists($targetAbsolutePath);

		$view->lockFile($this->uploadDirectPath, ILockingProvider::LOCK_SHARED);
		if (!$isPartFile) {
			$this->emitPreHooks($targetAbsolutePath, $exists);
		}
		try {
			$view->changeLock($this->uploadDirectPath, ILockingProvider::LOCK_EXCLUSIVE);
			$oldSize = (int)($storage->getCache()->get($storagePath)['size'] ?? 0);
			$newSize = $storage->completeChunkedWrite($storagePath, $this->uploadId);
			// completeChunkedWrite() only updates the file's own cache entry
			$storage->getPropagator()->propagateChange($storagePath, time(), $newSize - $oldSize);
			$view->changeLock($this->uploadDirectPath, ILockingProvider::LOCK_SHARED);
		} catch (Exception $e) {
			$view->unlockFile($this->uploadDirectPath, ILockingProvider::LOCK_EXCLUSIVE);
			throw $e;
		}
		$view->unlockFile($this->uploadDirectPath, ILockingProvider::LOCK_SHARED);

		if (!$isPartFile) {
			$this->emitPostHooks($targetAbsolutePath, $exists);
			return;
		}
		// Part file and destination share a storage, so this only moves metadata. View emits the
		// create/write hooks itself when a part file becomes a regular file.
		// If the destination was created meanwhile it is replaced, like a plain PUT would.
		if (!$view->rename($this->uploadDirectPath, $targetAbsolutePath)) {
			throw new Exception('Could not move the uploaded file to ' . $targetAbsolutePath);
		}
	}

	private function completeChunkedWrite(string $targetAbsolutePath): void {
		if ($this->uploadDirectPath !== null) {
			$this->completeDirectChunkedWrite($targetAbsolutePath);
			return;
		}
		$uploadFile = $this->getUploadFile($this->uploadPath)->getNode();
		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);

		$rootFolder = \OCP\Server::get(IRootFolder::class);
		$exists = $rootFolder->nodeExists($targetAbsolutePath);

		$uploadFile->lock(ILockingProvider::LOCK_SHARED);
		$this->emitPreHooks($targetAbsolutePath, $exists);
		try {
			$uploadFile->changeLock(ILockingProvider::LOCK_EXCLUSIVE);
			$previousSize = $uploadFile->getSize();
			$size = $storage->completeChunkedWrite($storagePath, $this->uploadId);
			$storage->getUpdater()->update($storagePath, null, $size - $previousSize);
			$uploadFile->changeLock(ILockingProvider::LOCK_SHARED);
		} catch (Exception $e) {
			$uploadFile->unlock(ILockingProvider::LOCK_EXCLUSIVE);
			throw $e;
		}

		// If the file was not uploaded to the user storage directly we need to copy/move it
		try {
			$uploadFileAbsolutePath = $uploadFile->getFileInfo()->getPath();
			if ($uploadFileAbsolutePath !== $targetAbsolutePath) {
				$uploadFile = $rootFolder->get($uploadFile->getFileInfo()->getPath());
				if ($exists) {
					$uploadFile->copy($targetAbsolutePath);
				} else {
					$uploadFile->move($targetAbsolutePath);
				}
			}
			$this->emitPostHooks($targetAbsolutePath, $exists);
		} catch (Exception $e) {
			$uploadFile->unlock(ILockingProvider::LOCK_SHARED);
			throw $e;
		}
	}

	private function emitPreHooks(string $target, bool $exists): void {
		$hookPath = $this->getHookPath($target);
		if (!$exists) {
			OC_Hook::emit(Filesystem::CLASSNAME, Filesystem::signal_create, [
				Filesystem::signal_param_path => $hookPath,
			]);
		}
		OC_Hook::emit(Filesystem::CLASSNAME, Filesystem::signal_write, [
			Filesystem::signal_param_path => $hookPath,
		]);
	}

	private function emitPostHooks(string $target, bool $exists): void {
		$hookPath = $this->getHookPath($target);
		if (!$exists) {
			OC_Hook::emit(Filesystem::CLASSNAME, Filesystem::signal_post_create, [
				Filesystem::signal_param_path => $hookPath,
			]);
		}
		OC_Hook::emit(Filesystem::CLASSNAME, Filesystem::signal_post_write, [
			Filesystem::signal_param_path => $hookPath,
		]);
	}

	private function getHookPath(string $path): ?string {
		if (!Filesystem::getView()) {
			return $path;
		}
		return Filesystem::getView()->getRelativePath($path);
	}
}
