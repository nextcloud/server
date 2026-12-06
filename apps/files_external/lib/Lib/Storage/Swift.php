<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Lib\Storage;

use GuzzleHttp\Psr7\Uri;
use Icewind\Streams\CallbackWrapper;
use Icewind\Streams\IteratorDirectory;
use OC\Files\Filesystem;
use OC\Files\ObjectStore\SwiftFactory;
use OC\Files\ObjectStore\SwiftPathObject;
use OC\Files\Storage\Common;
use OCP\Cache\CappedMemoryCache;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\StorageAuthException;
use OCP\Files\StorageBadConfigException;
use OCP\Files\StorageNotAvailableException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\ITempManager;
use OCP\Server;
use OpenStack\Common\Error\BadResponseError;
use OpenStack\ObjectStore\v1\Models\Container;
use OpenStack\ObjectStore\v1\Models\StorageObject;
use Psr\Log\LoggerInterface;

class Swift extends Common {
	/** @var SwiftFactory */
	private $connectionFactory;
	/**
	 * @var Container
	 */
	private $container;
	/**
	 * @var string
	 */
	private $bucket;
	/**
	 * Connection parameters
	 *
	 * @var array
	 */
	private $params;

	/** @var string */
	private $id;

	/** @var \OC\Files\ObjectStore\Swift */
	private $objectStore;

	/** @var IMimeTypeDetector */
	private $mimeDetector;

	/**
	 * Key value cache mapping path to data object. Maps path to
	 * \OpenCloud\OpenStack\ObjectStorage\Resource\DataObject for existing
	 * paths and path to false for not existing paths.
	 *
	 * @var ICache
	 */
	private $objectCache;

	private function normalizePath(string $path): string {
		$path = trim($path, '/');

		if ($path === '') {
			$path = '.';
		}

		return $path;
	}

	public const SUBCONTAINER_FILE = '.subcontainers';

	/**
	 * Fetches an object from the API.
	 * If the object is cached already or a
	 * failed "doesn't exist" response was cached,
	 * that one will be returned.
	 *
	 * @return StorageObject|false object
	 *                             or false if the object did not exist
	 * @throws StorageAuthException
	 * @throws StorageNotAvailableException
	 */
	private function fetchObject(string $path): StorageObject|false {
		$cached = $this->objectCache->get($path);
		if ($cached !== null) {
			// might be "false" if object did not exist from last check
			return $cached;
		}
		try {
			$object = $this->getContainer()->getObject($path);
			$object->retrieve();
			$this->objectCache->set($path, $object);
			return $object;
		} catch (BadResponseError $e) {
			if ($e->getResponse()->getStatusCode() !== 404) {
				$this->logFailure(__FUNCTION__, $e);
				throw new StorageNotAvailableException('Could not read Swift object metadata');
			}
			$this->objectCache->set($path, false);
			return false;
		}
	}

	/**
	 * Returns whether the given path exists.
	 *
	 * @return bool true if the object exist, false otherwise
	 * @throws StorageAuthException
	 * @throws StorageNotAvailableException
	 */
	private function doesObjectExist(string $path): bool {
		return $this->fetchObject($path) !== false;
	}

	public function __construct(array $parameters) {
		if ((empty($parameters['key']) && empty($parameters['password']))
			|| (empty($parameters['user']) && empty($parameters['userid'])) || empty($parameters['bucket'])
			|| empty($parameters['region'])
		) {
			throw new StorageBadConfigException('API Key or password, Login, Bucket and Region have to be configured.');
		}

		$user = $parameters['user'];
		$this->id = 'swift::' . $user . md5($parameters['bucket']);

		$bucketUrl = new Uri($parameters['bucket']);
		if ($bucketUrl->getHost()) {
			$parameters['bucket'] = basename($bucketUrl->getPath());
			$parameters['endpoint_url'] = (string)$bucketUrl->withPath(dirname($bucketUrl->getPath()));
		}

		if (empty($parameters['url'])) {
			$parameters['url'] = 'https://identity.api.rackspacecloud.com/v2.0/';
		}

		if (empty($parameters['service_name'])) {
			$parameters['service_name'] = 'cloudFiles';
		}

		$parameters['autocreate'] = true;

		if (isset($parameters['domain'])) {
			$parameters['user'] = [
				'name' => $parameters['user'],
				'password' => $parameters['password'],
				'domain' => [
					'name' => $parameters['domain'],
				]
			];
		}

		$this->params = $parameters;
		// FIXME: private class...
		$this->objectCache = new CappedMemoryCache();
		$this->connectionFactory = new SwiftFactory(
			Server::get(ICacheFactory::class)->createDistributed('swift/'),
			$this->params,
			Server::get(LoggerInterface::class),
			useFilePaths: true,
		);
		$this->objectStore = new \OC\Files\ObjectStore\Swift($this->params, $this->connectionFactory);
		$this->bucket = $parameters['bucket'];
		$this->mimeDetector = Server::get(IMimeTypeDetector::class);
	}

	#[\Override]
	public function mkdir(string $path): bool {
		$path = $this->normalizePath($path);

		if ($this->is_dir($path)) {
			return false;
		}

		if ($path !== '.') {
			$path .= '/';
		}

		try {
			$this->getContainer()->createObject([
				'name' => $path,
				'content' => '',
				'headers' => ['content-type' => 'httpd/unix-directory']
			]);
			// invalidate so that the next access gets the real object
			// with all properties
			$this->objectCache->remove($path);
		} catch (BadResponseError $e) {
			$this->logFailure(__FUNCTION__, $e);
			return false;
		}

		return true;
	}

	#[\Override]
	public function file_exists(string $path): bool {
		$path = $this->normalizePath($path);

		if ($path !== '.' && $this->is_dir($path)) {
			$path .= '/';
		}

		return $this->doesObjectExist($path);
	}

	#[\Override]
	public function rmdir(string $path): bool {
		$path = $this->normalizePath($path);

		if (!$this->is_dir($path) || !$this->isDeletable($path)) {
			return false;
		}

		$dh = $this->opendir($path);
		if ($dh === false) {
			return false;
		}
		while (($file = readdir($dh)) !== false) {
			if (Filesystem::isIgnoredDir($file)) {
				continue;
			}

			if (!$this->unlink($path . '/' . $file)) {
				closedir($dh);
				return false;
			}
		}
		closedir($dh);

		try {
			$this->objectStore->deleteObject($path . '/');
			$this->objectCache->remove($path . '/');
		} catch (BadResponseError $e) {
			$this->logFailure(__FUNCTION__, $e);
			return false;
		}

		return true;
	}

	#[\Override]
	public function opendir(string $path) {
		$path = $this->normalizePath($path);

		if ($path === '.') {
			$path = '';
		} else {
			$path .= '/';
		}

		try {
			$files = [];
			$objects = $this->getContainer()->listObjects([
				'prefix' => $path,
				'delimiter' => '/'
			]);

			/** @var StorageObject $object */
			foreach ($objects as $object) {
				$file = basename($object->name);
				if ($object->name !== $path && $file !== '.') {
					$files[] = $file;
				}
			}

			return IteratorDirectory::wrap($files);
		} catch (\Exception $e) {
			$this->logFailure(__FUNCTION__, $e);
			return false;
		}
	}

	#[\Override]
	public function stat(string $path): array|false {
		$path = $this->normalizePath($path);
		if ($path === '.') {
			$path = '';
		} elseif ($this->is_dir($path)) {
			$path .= '/';
		}

		try {
			$object = $this->fetchObject($path);
			if (!$object) {
				return false;
			}
		} catch (BadResponseError $e) {
			$this->logFailure(__FUNCTION__, $e);
			return false;
		}

		$mtime = null;
		if (!empty($object->lastModified)) {
			$dateTime = \DateTime::createFromFormat(\DateTime::RFC1123, $object->lastModified);
			if ($dateTime !== false) {
				$mtime = $dateTime->getTimestamp();
			}
		}

		if (is_numeric($object->getMetadata()['timestamp'] ?? null)) {
			$mtime = (float)$object->getMetadata()['timestamp'];
		}

		return [
			'size' => (int)$object->contentLength,
			'mtime' => isset($mtime) ? (int)floor($mtime) : null,
			'atime' => time(),
		];
	}

	#[\Override]
	public function filetype(string $path) {
		$path = $this->normalizePath($path);

		if ($path !== '.' && $this->doesObjectExist($path)) {
			return 'file';
		}

		if ($path !== '.') {
			$path .= '/';
		}

		if ($this->doesObjectExist($path)) {
			return 'dir';
		}
	}

	#[\Override]
	public function unlink(string $path): bool {
		$path = $this->normalizePath($path);

		if ($this->is_dir($path)) {
			return $this->rmdir($path);
		}

		try {
			$this->objectStore->deleteObject($path);
			$this->objectCache->remove($path);
			$this->objectCache->remove($path . '/');
		} catch (BadResponseError $e) {
			if ($e->getResponse()->getStatusCode() !== 404) {
				$this->logFailure(__FUNCTION__, $e);
				throw new StorageNotAvailableException('Could not delete Swift object');
			}
		}

		return true;
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		$path = $this->normalizePath($path);

		switch ($mode) {
			case 'a':
			case 'ab':
			case 'a+':
				return false;
			case 'r':
			case 'rb':
				try {
					return $this->objectStore->readObject($path);
				} catch (BadResponseError $e) {
					$this->logFailure(__FUNCTION__, $e);
					return false;
				}
			case 'w':
			case 'wb':
			case 'r+':
			case 'w+':
			case 'wb+':
			case 'x':
			case 'x+':
			case 'c':
			case 'c+':
				if (strrpos($path, '.') !== false) {
					$ext = substr($path, strrpos($path, '.'));
				} else {
					$ext = '';
				}
				$tmpFile = Server::get(ITempManager::class)->getTemporaryFile($ext);
				// Fetch existing file if required
				if ($mode[0] !== 'w' && $this->file_exists($path)) {
					if ($mode[0] === 'x') {
						// File cannot already exist
						return false;
					}
					$source = $this->fopen($path, 'r');
					file_put_contents($tmpFile, $source);
				}
				$handle = fopen($tmpFile, $mode);
				return CallbackWrapper::wrap($handle, null, null, function () use ($path, $tmpFile): void {
					$this->writeBack($tmpFile, $path);
				});
		}
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		$path = $this->normalizePath($path);
		if (is_null($mtime)) {
			$mtime = time();
		}
		$metadata = ['timestamp' => (string)$mtime];
		if ($this->file_exists($path)) {
			if ($this->is_dir($path) && $path !== '.') {
				$path .= '/';
			}

			$object = $this->fetchObject($path);
			if ($object->mergeMetadata($metadata)) {
				// invalidate target object to force repopulation on fetch
				$this->objectCache->remove($path);
			}
			return true;
		} else {
			$mimeType = $this->mimeDetector->detectPath($path);
			$this->getContainer()->createObject([
				'name' => $path,
				'content' => '',
				'headers' => ['content-type' => 'httpd/unix-directory']
			]);
			// invalidate target object to force repopulation on fetch
			$this->objectCache->remove($path);
			return true;
		}
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		return $this->transfer($source, $target, false);
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		return $this->transfer($source, $target, true);
	}

	/** @return array<string, string> Object names and their content ETags, including directory markers. */
	private function snapshot(string $path, string $type): array {
		if ($type === 'file') {
			$object = $this->getContainer()->getObject($path);
			$object->retrieve();
			return [$path => trim($object->hash, '"')];
		}
		$prefix = $path . '/';
		$objects = [];
		foreach ($this->getContainer()->listObjects(['prefix' => $prefix]) as $object) {
			if (!str_starts_with($object->name, $prefix) || empty($object->hash)) {
				throw new StorageNotAvailableException('Incomplete Swift directory listing');
			}
			// A dynamic manifest is listed with the hash of its empty body.
			if ($object->hash === md5('') && !str_ends_with($object->name, '/')) {
				$object->retrieve();
			}
			$objects[$object->name] = trim($object->hash, '"');
		}
		if (!isset($objects[$prefix])) {
			throw new StorageNotAvailableException('Missing Swift directory marker');
		}
		return $objects;
	}

	private function logFailure(string $operation, \Exception $error): void {
		// SDK exceptions include the HTTP request, including authentication headers.
		Server::get(LoggerInterface::class)->error('Swift {operation} failed ({error}, HTTP {status})', [
			'app' => 'files_external',
			'operation' => $operation,
			'error' => $error::class,
			'status' => $error instanceof BadResponseError ? $error->getResponse()->getStatusCode() : null,
		]);
	}

	private function forgetObject(string $path): void {
		$this->objectCache->remove(rtrim($path, '/'));
		$this->objectCache->remove(rtrim($path, '/') . '/');
	}

	private function transfer(string $source, string $target, bool $move): bool {
		$source = $this->normalizePath($source);
		$target = $this->normalizePath($target);
		$type = $this->filetype($source);
		if ($source === $target) {
			return (bool)$type;
		}
		if (!$type || $source === '.' || $target === '.' || str_starts_with($target . '/', $source . '/') || str_starts_with($source . '/', $target . '/')) {
			return false;
		}
		try {
			$sources = $this->snapshot($source, $type);
			$targetType = $this->filetype($target);
			if ($targetType && ($type !== $targetType
				|| ($targetType === 'dir' && count($this->snapshot($target, $targetType)) > 1))) {
				// Swift cannot atomically replace a populated tree. A partial overwrite
				// would destroy existing destination data if a later request failed.
				return false;
			}
			foreach ($sources as $name => $hash) {
				$name = (string)$name;
				$destination = $target . substr($name, strlen($source));
				$object = $this->getContainer()->getObject($name);
				$manifestHash = $object->getManifestCopyETag();
				if ($manifestHash !== $hash) {
					$object->retrieve();
					if (trim($object->hash, '"') !== $hash) {
						return false;
					}
				}
				$object->copy([
					'destination' => rawurlencode($this->bucket) . '/' . SwiftPathObject::encodePath($destination),
					'requestOptions' => [
						'headers' => ['If-Match' => '"' . $manifestHash . '"'],
						'query' => ['multipart-manifest' => 'get'],
					],
				]);
				$this->forgetObject($destination);
				$copy = $this->getContainer()->getObject($destination);
				$copy->retrieve();
				if (trim($copy->hash, '"') !== $hash) {
					return false;
				}
			}
			if ($move && $sources !== $this->snapshot($source, $type)) {
				return false;
			}
			// A second recursive delete would also remove new objects written directly to Swift.
			$remove = $move ? $sources : [];
			krsort($remove, SORT_STRING);
			foreach ($remove as $name => $hash) {
				$name = (string)$name;
				$object = $this->getContainer()->getObject($name);
				$object->retrieve();
				if (trim($object->hash, '"') !== $hash) {
					return false;
				}
				$object->delete();
				$this->forgetObject($name);
			}
			return true;
		} catch (BadResponseError $e) {
			$this->logFailure(__FUNCTION__, $e);
			return false;
		}
	}

	#[\Override]
	public function getId(): string {
		return $this->id;
	}

	/**
	 * Returns the initialized object store container.
	 *
	 * @return Container
	 * @throws StorageAuthException
	 * @throws StorageNotAvailableException
	 */
	public function getContainer(): Container {
		if (is_null($this->container)) {
			$this->container = $this->connectionFactory->getContainer();

			if (!$this->file_exists('.')) {
				$this->mkdir('.');
			}
		}
		return $this->container;
	}

	public function writeBack(string $tmpFile, string $path): void {
		$fileData = fopen($tmpFile, 'r');
		$this->objectStore->writeObject($path, $fileData, $this->mimeDetector->detectPath($path));
		// invalidate target object to force repopulation on fetch
		$this->objectCache->remove($path);
		unlink($tmpFile);
	}

	#[\Override]
	public function hasUpdated(string $path, int $time): bool {
		if ($this->is_file($path)) {
			return parent::hasUpdated($path, $time);
		}
		$path = $this->normalizePath($path);
		$dh = $this->opendir($path);
		$content = [];
		while (($file = readdir($dh)) !== false) {
			$content[] = $file;
		}
		if ($path === '.') {
			$path = '';
		}
		$cachedContent = $this->getCache()->getFolderContents($path);
		$cachedNames = array_map(function ($content) {
			return $content['name'];
		}, $cachedContent);
		sort($cachedNames);
		sort($content);
		return $cachedNames !== $content;
	}

	/**
	 * check if curl is installed
	 */
	public static function checkDependencies(): bool {
		return true;
	}
}
