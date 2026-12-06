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
use OC\Files\View;
use OC\Memcache\Memcached;
use OC\Memcache\Redis;
use OC_Hook;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\File;
use OCP\AppFramework\Http;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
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

	private const string TEMP_TARGET = '.target';

	public const CACHE_KEY = 'chunking-v2';
	public const UPLOAD_TARGET_PATH = 'upload-target-path';
	public const UPLOAD_TARGET_ID = 'upload-target-id';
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
		$targetFile = $this->getUploadFile($this->uploadPath, true);
		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);

		$this->uploadId = $storage->startChunkedWrite($storagePath);
		$this->uploadTargetId = $targetFile->getId();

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

		$tempTargetFile = null;
		$tempSize = 0;
		$newSize = 0;

		$additionalSize = (int)$request->getHeader('Content-Length');
		if ($this->uploadFolder->childExists(self::TEMP_TARGET) && $this->uploadPath) {
			/** @var UploadFile $tempTargetFile */
			$tempTargetFile = $this->uploadFolder->getChild(self::TEMP_TARGET);
			[$destinationDir] = Uri\split($this->uploadPath);
			/** @var Directory $destinationParent */
			$destinationParent = $this->server->tree->getNodeForPath($destinationDir);
			$free = $destinationParent->getNode()->getFreeSpace();
			$tempSize = $tempTargetFile->getSize();
			$newSize = $tempSize + $additionalSize;
			if ($free >= 0 && ($tempSize > $free || $newSize > $free)) {
				// An existing part is replaced on retry. Query authoritative sizes only if the estimate fails.
				$otherPartsSize = $this->getMultipartSize($storage, $tempTargetFile->getId(), $partId);
				if ($otherPartsSize === null || $otherPartsSize + $additionalSize > $free) {
					throw new InsufficientStorage("Insufficient space in $this->uploadPath");
				}
				$newSize = $otherPartsSize + $additionalSize;
			}
		}

		$stream = $request->getBodyAsStream();
		$storage->putChunkedWritePart($storagePath, $this->uploadId, (string)$partId, $stream, $additionalSize);

		// Refresh the session metadata TTL on every successful chunk
		$this->storeUploadSession();

		if ($tempTargetFile) {
			$storage->getCache()->update($tempTargetFile->getId(), ['size' => $newSize]);
			$storage->getPropagator()->propagateChange($tempTargetFile->getInternalPath(), time(), (int)($newSize - $tempSize));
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
		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);

		$targetFile = $this->getUploadFile($this->uploadPath);

		[$destinationDir, $destinationName] = Uri\split($destination);
		/** @var Directory $destinationParent */
		$destinationParent = $this->server->tree->getNodeForPath($destinationDir);
		$destinationExists = $destinationParent->childExists($destinationName);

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

		$size = $this->getMultipartSize($storage, $targetFile->getId());
		if ($size !== null) {
			$free = $destinationParent->getNode()->getFreeSpace();
			if ($free >= 0 && ($size > $free)) {
				throw new InsufficientStorage("Insufficient space in $this->uploadPath");
			}
		}

		$destinationInView = $destinationParent->getFileInfo()->getPath() . '/' . $destinationName;
		$this->completeChunkedWrite($destinationInView);

		$rootView = new View();
		$rootView->putFileInfo($destinationInView, $updateFileInfo);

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

	private function getMultipartSize(IStorage $storage, ?int $fileId, ?int $excludedPart = null): int|float|null {
		if ($fileId === null || !$storage->instanceOfStorage(ObjectStoreStorage::class)) {
			return null;
		}
		/** @var ObjectStoreStorage $storage */
		$objectStore = $storage->getObjectStore();
		if (!$objectStore instanceof IObjectStoreMultiPartUpload) {
			return null;
		}
		$size = 0;
		foreach ($objectStore->getMultipartUploads($storage->getURN($fileId), $this->uploadId) as $part) {
			if ((int)$part['PartNumber'] !== $excludedPart) {
				$size += $part['Size'];
			}
		}
		return $size;
	}

	public function beforeDelete(RequestInterface $request, ResponseInterface $response) {
		try {
			$folder = $this->server->tree->getNodeForPath(rtrim($request->getPath(), '/'));
			if (!$folder instanceof UploadFolder) {
				return true;
			}
			$key = $folder->getChunkingCacheKey();
			if ($key === null) {
				return true;
			}
			$session = $this->cache->get($key);
			if (!isset($session[self::UPLOAD_ID], $session[self::UPLOAD_TARGET_ID])) {
				return true;
			}
			$storage = $this->checkChunkingStorage($folder);
		} catch (StorageInvalidException|BadRequest|NotFound $e) {
			return true;
		}

		$path = $storage->getCache()->getPathById($session[self::UPLOAD_TARGET_ID]);
		if ($path !== null) {
			$storage->cancelChunkedWrite($path, $session[self::UPLOAD_ID]);
		}
		$this->cache->remove($key);
		return true;
	}

	/**
	 * @throws BadRequest
	 * @throws PreconditionFailed
	 * @throws StorageInvalidException
	 */
	private function checkPrerequisites(bool $checkUploadMetadata = true): void {
		if (!$this->uploadFolder instanceof UploadFolder || empty($this->server->httpRequest->getHeader(self::DESTINATION_HEADER))) {
			throw new BadRequest('Skipping chunked file writing as the destination header was not passed');
		}
		if ($this->server->httpRequest->getHeader(ChunkingPlugin::CREATE_ONLY) === '1') {
			if ($this->uploadId !== null) {
				throw new \Sabre\DAV\Exception\Conflict('The upload workspace was initialized for multipart writing');
			}
			// Optimized multipart may write directly into the final object. Use isolated chunks for create-only transfers.
			throw new BadRequest('Use the stream assembly handler for this upload');
		}
		$this->checkChunkingStorage($this->uploadFolder);

		if ($checkUploadMetadata && ($this->uploadId === null || $this->uploadPath === null)) {
			throw new PreconditionFailed('Missing metadata for chunked upload. The distributed cache does not hold the information of previous requests.');
		}
	}

	/** @return IChunkedFileWrite */
	private function checkChunkingStorage(UploadFolder $folder): IStorage {
		$distributedCacheConfig = \OCP\Server::get(IConfig::class)->getSystemValue('memcache.distributed', null);

		if ($distributedCacheConfig === null || (!$this->cache instanceof Redis && !$this->cache instanceof Memcached)) {
			throw new BadRequest('Skipping chunking v2 since no proper distributed cache is available');
		}
		$storage = $folder->getStorage();
		if (!$storage->instanceOfStorage(IChunkedFileWrite::class)) {
			throw new StorageInvalidException('Storage does not support chunked file writing');
		}
		if ($storage->instanceOfStorage(Encryption::class)) {
			throw new StorageInvalidException('Chunked file writing is not supported with server-side encryption');
		}
		if ($storage->instanceOfStorage(ObjectStoreStorage::class) && !$storage->getObjectStore() instanceof IObjectStoreMultiPartUpload) {
			throw new StorageInvalidException('Storage does not support multi part uploads');
		}

		/** @var IChunkedFileWrite $storage */
		return $storage;
	}

	/**
	 * @return array [IStorage, string]
	 */
	private function getUploadStorage(string $targetPath): array {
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
		$uploadMetadata = $this->uploadFolder instanceof UploadFolder ? $this->uploadFolder->getChunkingSession($this->cache) : null;
		$this->uploadId = $uploadMetadata[self::UPLOAD_ID] ?? null;
		$this->uploadPath = $uploadMetadata[self::UPLOAD_TARGET_PATH] ?? null;
		$this->uploadTargetId = $uploadMetadata[self::UPLOAD_TARGET_ID] ?? null;
	}

	/**
	 * Persist the chunked upload session metadata in the distributed cache and
	 * (re)set its TTL to provide a sliding expiration based on activity rather than a fixed lifetime.
	 */
	private function storeUploadSession(): void {
		$key = $this->uploadFolder->getChunkingCacheKey();
		if ($key === null || $this->uploadId === null || $this->uploadPath === null || $this->uploadTargetId === null) {
			return;
		}

		$this->cache->set($key, [
			self::UPLOAD_ID => $this->uploadId,
			self::UPLOAD_TARGET_PATH => $this->uploadPath,
			self::UPLOAD_TARGET_ID => $this->uploadTargetId,
		], self::UPLOAD_SESSION_TTL);
	}

	private function completeChunkedWrite(string $targetAbsolutePath): void {
		$uploadFile = $this->getUploadFile($this->uploadPath)->getNode();
		[$storage, $storagePath] = $this->getUploadStorage($this->uploadPath);

		$rootFolder = \OCP\Server::get(IRootFolder::class);
		$exists = $rootFolder->nodeExists($targetAbsolutePath);

		$uploadFile->lock(ILockingProvider::LOCK_SHARED);
		$this->emitPreHooks($targetAbsolutePath, $exists);
		try {
			$uploadFile->changeLock(ILockingProvider::LOCK_EXCLUSIVE);
			$storage->completeChunkedWrite($storagePath, $this->uploadId);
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
