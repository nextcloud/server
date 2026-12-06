<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\S3;
use OC\Files\Storage\Wrapper\Encryption;
use OC\Memcache\Redis;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\File;
use OCA\DAV\Upload\ChunkingV2Plugin;
use OCA\DAV\Upload\CleanupService;
use OCA\DAV\Upload\FutureFile;
use OCA\DAV\Upload\UploadFile;
use OCA\DAV\Upload\UploadFolder;
use OCP\Files\Cache\ICache as IFileCache;
use OCP\Files\Cache\IPropagator;
use OCP\Files\File as IFile;
use OCP\Files\Folder;
use OCP\Files\Storage\IChunkedFileWrite;
use OCP\Files\Storage\IStorage;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Exception\MethodNotAllowed;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Test\TestCase;

class ChunkingV2PluginTest extends TestCase {
	/** @var Server | MockObject */
	private $server;
	/** @var Tree | MockObject */
	private $tree;
	/** @var ChunkingV2Plugin */
	private $plugin;
	/** @var RequestInterface | MockObject */
	private $request;
	/** @var ResponseInterface | MockObject */
	private $response;

	protected function setUp(): void {
		parent::setUp();

		$this->server = $this->getMockBuilder('\Sabre\DAV\Server')
			->disableOriginalConstructor()
			->getMock();
		$this->tree = $this->getMockBuilder('\Sabre\DAV\Tree')
			->disableOriginalConstructor()
			->getMock();
		$this->server->tree = $this->tree;

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->createMock(ICache::class));

		$this->plugin = new ChunkingV2Plugin($cacheFactory);

		$this->request = $this->createMock(RequestInterface::class);
		$this->response = $this->createMock(ResponseInterface::class);
		$this->server->httpRequest = $this->request;
		$this->server->httpResponse = $this->response;

		$this->plugin->initialize($this->server);
	}

	/**
	 * The handler only blocks reading intermediate uploads. A path it cannot
	 * resolve (e.g. an app-provided collection such as `versions`/`trashbin`
	 * that is registered later in the request lifecycle) must not abort the
	 * request: beforeGet has to swallow the NotFound and let normal handling
	 * (and any real 404) take over. This is the regression guard for the
	 * "version/trashbin downloads return 404" bug.
	 */
	public function testBeforeGetIgnoresUnresolvablePath(): void {
		$this->request->method('getPath')->willReturn('versions/admin/versions/74/1782831952');
		$this->tree->expects($this->once())
			->method('getNodeForPath')
			->with('versions/admin/versions/74/1782831952')
			->willThrowException(new NotFound("File not found: versions in 'root'"));

		$this->assertTrue($this->plugin->forbiddenMethod($this->request));
	}

	public function testBeforeGetBlocksFutureFile(): void {
		$this->expectException(MethodNotAllowed::class);

		$this->request->method('getPath')->willReturn('uploads/admin/web-file-upload-id/1');
		$this->tree->method('getNodeForPath')->willReturn($this->createMock(FutureFile::class));

		$this->plugin->forbiddenMethod($this->request);
	}

	public function testBeforeGetBlocksUploadFile(): void {
		$this->expectException(MethodNotAllowed::class);

		$this->request->method('getPath')->willReturn('uploads/admin/web-file-upload-id/.target');
		$this->tree->method('getNodeForPath')->willReturn($this->createMock(UploadFile::class));

		$this->plugin->forbiddenMethod($this->request);
	}

	public function testBeforeCopyBlocksUploadFolder(): void {
		$this->expectException(MethodNotAllowed::class);

		$this->request->method('getMethod')->willReturn('COPY');
		$this->request->method('getPath')->willReturn('uploads/admin/web-file-upload-id');
		$this->tree->method('getNodeForPath')->willReturn($this->createMock(UploadFolder::class));

		$this->plugin->forbiddenMethod($this->request);
	}

	public function testBeforeGetAllowsUploadFolder(): void {
		$this->request->method('getMethod')->willReturn('GET');
		$this->request->method('getPath')->willReturn('uploads/admin/web-file-upload-id');
		$this->tree->method('getNodeForPath')->willReturn($this->createMock(UploadFolder::class));

		$this->assertTrue($this->plugin->forbiddenMethod($this->request));
	}

	public function testBeforeGetAllowsRegularNode(): void {
		$this->request->method('getPath')->willReturn('files/admin/foo.txt');
		$this->tree->method('getNodeForPath')->willReturn($this->createMock(Directory::class));

		$this->assertTrue($this->plugin->forbiddenMethod($this->request));
	}

	public static function dataCancelStoredUpload(): array {
		return [
			'original file still exists' => ['files/renamed.txt'],
			'original file is gone' => [null],
		];
	}

	#[DataProvider('dataCancelStoredUpload')]
	public function testBeforeDeleteAbortsTheStoredUploadWithoutDestination(?string $storagePath): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->with('memcache.distributed')->willReturn(Redis::class);
		$this->overwriteService(IConfig::class, $config);

		$cache = $this->createMock(Redis::class);
		$cache->expects($this->once())->method('get')->with('folder-id/123')->willReturn([
			ChunkingV2Plugin::UPLOAD_ID => 'upload-token',
			ChunkingV2Plugin::UPLOAD_TARGET_PATH => 'files/admin/original.txt',
			ChunkingV2Plugin::UPLOAD_TARGET_ID => 42,
		]);
		$cache->expects($this->once())->method('remove')->with('folder-id/123');
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$plugin = new ChunkingV2Plugin($cacheFactory);
		$plugin->initialize($this->server);

		$fileCache = $this->createMock(IFileCache::class);
		$fileCache->expects($this->once())->method('getPathById')->with(42)->willReturn($storagePath);
		$storage = $this->createMock(IChunkedFileWrite::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			static fn (string $class): bool => $class === IChunkedFileWrite::class,
		);
		$storage->method('getCache')->willReturn($fileCache);
		$storage->expects($storagePath === null ? $this->never() : $this->once())
			->method('cancelChunkedWrite')->with($storagePath, 'upload-token');

		$uploadFolder = $this->createMock(UploadFolder::class);
		$uploadFolder->method('getName')->willReturn('session-id');
		$uploadFolder->method('getChunkingCacheKey')->willReturn('folder-id/123');
		$uploadFolder->method('getStorage')->willReturn($storage);
		$this->request->method('getPath')->willReturn('uploads/admin/session-id/');
		$this->request->expects($this->never())->method('getHeader');
		$this->tree->expects($this->once())->method('getNodeForPath')->with('uploads/admin/session-id')
			->willReturn($uploadFolder);

		$this->assertTrue($plugin->beforeDelete($this->request, $this->response));
	}

	public function testBeforeDeleteAllowsLegacyUploadWithoutMultipartSession(): void {
		$uploadFolder = $this->createMock(UploadFolder::class);
		$uploadFolder->method('getName')->willReturn('session-id');
		$uploadFolder->method('getChunkingCacheKey')->willReturn('folder-id/123');
		$uploadFolder->expects($this->never())->method('getStorage');
		$this->request->method('getPath')->willReturn('uploads/admin/session-id');
		$this->tree->expects($this->once())->method('getNodeForPath')->with('uploads/admin/session-id')
			->willReturn($uploadFolder);

		$this->assertTrue($this->plugin->beforeDelete($this->request, $this->response));
	}

	public function testBeforeDeletePreservesTheUploadTreeAccessCheck(): void {
		$this->request->method('getPath')->willReturn('uploads/another-user/session-id');
		$this->tree->method('getNodeForPath')->with('uploads/another-user/session-id')
			->willThrowException(new Forbidden());

		$this->expectException(Forbidden::class);
		$this->plugin->beforeDelete($this->request, $this->response);
	}

	public function testFolderCanReadAnExistingLegacySession(): void {
		$node = $this->createMock(Directory::class);
		$node->method('getId')->willReturn(123);
		$node->method('getName')->willReturn('session-id');
		$folder = new UploadFolder($node, $this->createMock(CleanupService::class), $this->createMock(IStorage::class), 'admin');
		$legacySession = [
			ChunkingV2Plugin::UPLOAD_ID => 'old-token',
			ChunkingV2Plugin::UPLOAD_TARGET_PATH => 'files/admin/target.txt',
			ChunkingV2Plugin::UPLOAD_TARGET_ID => 42,
		];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnMap([['folder-id/123', null], ['session-id', $legacySession]]);

		$this->assertSame($legacySession, $folder->getChunkingSession($cache));
	}

	public static function dataPutChunk(): array {
		return [
			'new part fits cached quota' => [30, 30, 60, false],
			'same-size retry near quota' => [100, 40, 100, true],
			'smaller replacement' => [100, 20, 80, true],
			'larger replacement within quota' => [100, 45, 105, true],
			'larger replacement still exceeds quota' => [100, 70, false, true],
			'overwrite preserves current destination metadata' => [null, 30, null, false],
		];
	}

	#[DataProvider(methodName: 'dataPutChunk')]
	public function testBeforePutChecksReplacementSizeAndOnlyAccountsForTemporaryFiles(?int $cachedSize, int $length, int|false|null $targetSize, bool $listParts): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->with('memcache.distributed')->willReturn(Redis::class);
		$this->overwriteService(IConfig::class, $config);

		$session = [
			ChunkingV2Plugin::UPLOAD_ID => 'upload-token',
			ChunkingV2Plugin::UPLOAD_TARGET_PATH => 'files/admin/target.txt',
			ChunkingV2Plugin::UPLOAD_TARGET_ID => 42,
		];
		$cache = $this->createMock(Redis::class);
		$cache->expects($targetSize === false ? $this->never() : $this->once())
			->method('set')->with('folder-id/123', $session, 72 * 60 * 60);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$plugin = new ChunkingV2Plugin($cacheFactory);
		$plugin->initialize($this->server);

		$fileCache = $this->createMock(IFileCache::class);
		$fileCache->expects(is_int($targetSize) ? $this->once() : $this->never())
			->method('update')->with(42, ['size' => $targetSize]);
		$propagator = $this->createMock(IPropagator::class);
		$propagator->expects(is_int($targetSize) ? $this->once() : $this->never())
			->method('propagateChange')->with('uploads/session-id/.target', $this->isInt(), (int)$targetSize - $cachedSize);
		$objectStore = $this->createMock(S3::class);
		$objectStore->expects($listParts ? $this->once() : $this->never())
			->method('getMultipartUploads')->with('urn:oid:42', 'upload-token')->willReturn([
				['PartNumber' => 1, 'Size' => 40],
				['PartNumber' => 2, 'Size' => 60],
			]);

		$storage = $this->createMock(ObjectStoreStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			static fn (string $class): bool => in_array($class, [IChunkedFileWrite::class, ObjectStoreStorage::class], true),
		);
		$storage->method('getObjectStore')->willReturn($objectStore);
		$storage->method('getURN')->with(42)->willReturn('urn:oid:42');
		$storage->method('getCache')->willReturn($fileCache);
		$storage->method('getPropagator')->willReturn($propagator);
		$storage->method('getId')->willReturn('object::bucket');
		$path = $cachedSize === null ? 'files/target.txt' : 'uploads/session-id/.target';
		$stream = fopen('php://memory', 'r+');
		$storage->expects($targetSize === false ? $this->never() : $this->once())
			->method('putChunkedWritePart')->with($path, 'upload-token', '1', $stream, $length);

		$file = $this->createMock(IFile::class);
		$file->method('isUpdateable')->willReturn(true);
		$file->method('getStorage')->willReturn($storage);
		$davFile = $this->createMock(File::class);
		$davFile->method('getId')->willReturn(42);
		$davFile->method('getInternalPath')->willReturn($path);
		$davFile->method('getNode')->willReturn($file);
		$tempTarget = $this->createMock(UploadFile::class);
		$tempTarget->method('getId')->willReturn(42);
		$tempTarget->method('getFile')->willReturn($davFile);
		$tempTarget->method('getInternalPath')->willReturn($path);
		$tempTarget->method('getSize')->willReturn($cachedSize ?? 0);

		$uploadFolder = $this->createMock(UploadFolder::class);
		$uploadFolder->method('getChunkingCacheKey')->willReturn('folder-id/123');
		$uploadFolder->method('getChunkingSession')->willReturn($session);
		$uploadFolder->method('getStorage')->willReturn($storage);
		$uploadFolder->method('childExists')->with('.target')->willReturn($cachedSize !== null);
		$uploadFolder->method('getChild')->with('.target')->willReturn($tempTarget);
		$parent = $this->createMock(Folder::class);
		$parent->method('getFreeSpace')->willReturn(110);
		$davParent = $this->createMock(Directory::class);
		$davParent->method('getNode')->willReturn($parent);
		$this->tree->method('getNodeForPath')
			->willReturnCallback(static fn (string $path) => match ($path) {
				'uploads/admin/session-id' => $uploadFolder,
				'files/admin' => $davParent,
				'files/admin/target.txt' => $cachedSize === null ? $davFile : throw new NotFound(),
				default => throw new NotFound(),
			});
		$this->request->method('getPath')->willReturn('uploads/admin/session-id/1');
		$this->request->method('getHeader')->willReturnMap([
			['Destination', 'http://localhost/remote.php/dav/files/admin/target.txt'],
			['Content-Length', (string)$length],
		]);
		$this->request->method('getBodyAsStream')->willReturn($stream);

		try {
			if ($targetSize === false) {
				$this->expectException(InsufficientStorage::class);
			}
			$this->assertFalse($plugin->beforePut($this->request, $this->response));
		} finally {
			fclose($stream);
		}
	}

	public static function dataAfterMkcolChunkedWrite(): array {
		return [
			'without encryption' => ['encrypted' => false],
			'with server-side encryption' => ['encrypted' => true],
		];
	}

	#[DataProvider(methodName: 'dataAfterMkcolChunkedWrite')]
	public function testAfterMkcolStartsChunkedWriteOnlyWithoutEncryption(bool $encrypted): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->willReturnCallback(static fn (string $key, mixed $default = '') => $key === 'memcache.distributed' ? Redis::class : $default);
		$this->overwriteService(IConfig::class, $config);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->createMock(Redis::class));
		$plugin = new ChunkingV2Plugin($cacheFactory);
		$plugin->initialize($this->server);

		$storage = $this->createMock(ObjectStoreStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnCallback(static fn (string $class): bool => match ($class) {
				IChunkedFileWrite::class, ObjectStoreStorage::class => true,
				Encryption::class => $encrypted,
				default => false,
			});
		$storage->method('getObjectStore')->willReturn($this->createMock(S3::class));
		$storage->expects($encrypted ? $this->never() : $this->once())
			->method('startChunkedWrite')
			->with('uploads/web-file-upload-id/.target')
			->willReturn('upload-token');

		$targetFile = $this->createMock(File::class);
		$targetFile->method('getId')->willReturn(42);
		$targetFile->method('getInternalPath')->willReturn('uploads/web-file-upload-id/.target');
		$tempTarget = $this->createMock(UploadFile::class);
		$tempTarget->method('getFile')->willReturn($targetFile);

		$uploadFolder = $this->createMock(UploadFolder::class);
		$uploadFolder->method('getName')->willReturn('web-file-upload-id');
		$uploadFolder->method('getStorage')->willReturn($storage);
		$uploadFolder->method('getChild')->with('.target')->willReturn($tempTarget);

		$this->tree->method('getNodeForPath')
			->willReturnCallback(static function (string $path) use ($uploadFolder) {
				if ($path === 'uploads/admin/web-file-upload-id') {
					return $uploadFolder;
				}
				throw new NotFound();
			});
		$this->request->method('getPath')->willReturn('uploads/admin/web-file-upload-id');
		$this->request->method('getHeader')
			->with('Destination')
			->willReturn('http://localhost/remote.php/dav/files/admin/target.txt');
		$this->server->method('calculateUri')->willReturn('files/admin/target.txt');

		$this->response->expects($encrypted ? $this->never() : $this->once())
			->method('setStatus')
			->with(201);

		$this->assertTrue($plugin->afterMkcol($this->request, $this->response));
	}
}
