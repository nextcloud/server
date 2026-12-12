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
use OC\Files\Storage\Wrapper\Jail;
use OC\Memcache\Redis;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\File;
use OCA\DAV\Upload\ChunkingV2Plugin;
use OCA\DAV\Upload\FutureFile;
use OCA\DAV\Upload\UploadFile;
use OCA\DAV\Upload\UploadFolder;
use OCP\Files\Cache\IPropagator;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IChunkedFileWrite;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Exception\MethodNotAllowed;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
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

	public function testBeforePutOnExistingTargetKeepsItsSize(): void {
		$storage = $this->createChunkedWriteStorage();
		$storage->expects($this->once())
			->method('putChunkedWritePart')
			->with('files/dir/f.bin', 'upload-token', '1', $this->anything(), 5242880);
		$storage->expects($this->never())->method('getCache');
		$storage->expects($this->never())->method('getPropagator');

		$uploadFolder = $this->createUploadFolder($storage);
		$uploadFolder->method('childExists')->with('.target')->willReturn(false);
		$this->mockTree($uploadFolder, $this->createExistingTarget($storage));
		$this->mockRequest('uploads/admin/upload-id/1', ['Content-Length' => '5242880']);

		$this->response->expects($this->once())->method('setStatus')->with(201);

		$this->assertFalse($this->createPlugin()->beforePut($this->request, $this->response));
	}

	public function testBeforePutOnTempTargetUpdatesSizeAndPropagates(): void {
		$cache = $this->createMock(\OCP\Files\Cache\ICache::class);
		$cache->expects($this->once())
			->method('update')
			->with(43, ['size' => 5242880 + 1048576]);
		$propagator = $this->createMock(IPropagator::class);
		$propagator->expects($this->once())
			->method('propagateChange')
			->with('uploads/upload-id/.target', $this->anything(), 1048576);

		$storage = $this->createChunkedWriteStorage();
		$storage->expects($this->once())
			->method('putChunkedWritePart')
			->with('uploads/upload-id/.target', 'upload-token', '2', $this->anything(), 1048576);
		$storage->method('getCache')->willReturn($cache);
		$storage->method('getPropagator')->willReturn($propagator);

		$tempTargetFile = $this->createMock(File::class);
		$tempTargetFile->method('getId')->willReturn(43);
		$tempTargetFile->method('getSize')->willReturn(5242880);
		$tempTargetFile->method('getInternalPath')->willReturn('uploads/upload-id/.target');
		$tempTarget = $this->createMock(UploadFile::class);
		$tempTarget->method('getFile')->willReturn($tempTargetFile);
		$tempTarget->method('getSize')->willReturn(5242880);
		$tempTarget->method('getInternalPath')->willReturn('uploads/upload-id/.target');

		$uploadFolder = $this->createUploadFolder($storage);
		$uploadFolder->method('childExists')->with('.target')->willReturn(true);
		$uploadFolder->method('getChild')->with('.target')->willReturn($tempTarget);
		$this->mockTree($uploadFolder, null, $this->createDestinationParent());
		$this->mockRequest('uploads/admin/upload-id/2', ['Content-Length' => '1048576']);

		$this->response->expects($this->once())->method('setStatus')->with(201);

		$this->assertFalse($this->createPlugin()->beforePut($this->request, $this->response));
	}

	public function testAfterMkcolIntoAnotherBucketUploadsNextToTheDestination(): void {
		$partPath = 'files/dir/f.bin.ocTransferIdupload-id.part';
		$inner = $this->createDestinationStorage('bucket-b', ['files/dir' => 7, $partPath => 99]);
		$inner->expects($this->once())->method('touch')->with($partPath)->willReturn(true);
		$inner->expects($this->once())->method('startChunkedWrite')->with($partPath)->willReturn('upload-token');
		$this->mockRootFolder('/owner/files/dir/f.bin.ocTransferIdupload-id.part', 99, $inner);

		$uploadStorage = $this->createChunkedWriteStorage();
		$uploadStorage->expects($this->never())->method('startChunkedWrite');
		$uploadFolder = $this->createUploadFolder($uploadStorage);
		$uploadFolder->expects($this->once())
			->method('addDirectUploadJob')
			->with('/owner/files/dir/f.bin.ocTransferIdupload-id.part', 99, 'upload-token', true);
		$this->mockTree($uploadFolder, null, $this->createSharedParent($inner, 7));
		$this->mockRequest('uploads/admin/upload-id', []);

		$cache = $this->createMock(Redis::class);
		$cache->expects($this->once())->method('set')->with('upload-id', [
			ChunkingV2Plugin::UPLOAD_ID => 'upload-token',
			ChunkingV2Plugin::UPLOAD_TARGET_PATH => 'files/admin/dir/f.bin',
			ChunkingV2Plugin::UPLOAD_TARGET_ID => 99,
			ChunkingV2Plugin::UPLOAD_DIRECT_PATH => '/owner/files/dir/f.bin.ocTransferIdupload-id.part',
			ChunkingV2Plugin::UPLOAD_STORAGE_ID => 'object::user:admin',
			ChunkingV2Plugin::UPLOAD_CREATED_PART_FILE => true,
		], $this->anything());

		$this->response->expects($this->once())->method('setStatus')->with(201);

		$this->assertTrue($this->createPluginWithCache($cache)->afterMkcol($this->request, $this->response));
	}

	public function testAfterMkcolIntoAnotherStorageOfTheSameBucketKeepsTheUploadFolder(): void {
		$inner = $this->createDestinationStorage('bucket-a', ['files/dir' => 7]);
		$inner->expects($this->never())->method('touch');
		$inner->expects($this->never())->method('startChunkedWrite');

		$uploadStorage = $this->createChunkedWriteStorage();
		$uploadStorage->expects($this->once())
			->method('startChunkedWrite')
			->with('uploads/upload-id/.target')
			->willReturn('upload-token');
		$tempTargetFile = $this->createMock(File::class);
		$tempTargetFile->method('getId')->willReturn(43);
		$tempTargetFile->method('getInternalPath')->willReturn('uploads/upload-id/.target');
		$tempTarget = $this->createMock(UploadFile::class);
		$tempTarget->method('getFile')->willReturn($tempTargetFile);
		$uploadFolder = $this->createUploadFolder($uploadStorage);
		$uploadFolder->method('getChild')->with('.target')->willReturn($tempTarget);
		$this->mockTree($uploadFolder, null, $this->createSharedParent($inner, 7));
		$this->mockRequest('uploads/admin/upload-id', []);

		$this->assertTrue($this->createPluginWithCache($this->createMock(Redis::class))->afterMkcol($this->request, $this->response));
	}

	public function testBeforePutIntoAnotherBucketChecksQuotaAgainstTheUploadedParts(): void {
		$this->expectException(InsufficientStorage::class);

		$partPath = 'files/dir/f.bin.ocTransferIdupload-id.part';
		$inner = $this->createDestinationStorage('bucket-b', [$partPath => 99], [['Size' => 6]]);
		$inner->expects($this->never())->method('putChunkedWritePart');
		$this->mockRootFolder('/owner/files/dir/' . basename($partPath), 99, $inner);

		$this->mockTree($this->createUploadFolder($this->createChunkedWriteStorage()), null, $this->createDestinationParent(10));
		$this->mockRequest('uploads/admin/upload-id/2', ['Content-Length' => '5']);

		$this->createDirectPlugin('/owner/files/dir/' . basename($partPath), 99)->beforePut($this->request, $this->response);
	}

	public function testBeforePutIntoAnotherBucketWritesThePartThere(): void {
		$partPath = 'files/dir/f.bin.ocTransferIdupload-id.part';
		$inner = $this->createDestinationStorage('bucket-b', [$partPath => 99], [['Size' => 6]]);
		$inner->expects($this->once())
			->method('putChunkedWritePart')
			->with($partPath, 'upload-token', '2', $this->anything(), 5);
		$this->mockRootFolder('/owner/files/dir/' . basename($partPath), 99, $inner);

		$uploadFolder = $this->createUploadFolder($this->createChunkedWriteStorage());
		$uploadFolder->expects($this->once())->method('markActive');
		$this->mockTree($uploadFolder, null, $this->createDestinationParent(11));
		$this->mockRequest('uploads/admin/upload-id/2', ['Content-Length' => '5']);
		$this->response->expects($this->once())->method('setStatus')->with(201);

		$this->assertFalse($this->createDirectPlugin('/owner/files/dir/' . basename($partPath), 99)->beforePut($this->request, $this->response));
	}

	public function testUploadSessionOfAnotherUserIsIgnored(): void {
		$this->expectException(PreconditionFailed::class);

		$uploadStorage = $this->createChunkedWriteStorage();
		$uploadStorage->expects($this->never())->method('putChunkedWritePart');
		$this->mockTree($this->createUploadFolder($uploadStorage), null, $this->createDestinationParent());
		$this->mockRequest('uploads/admin/upload-id/1', ['Content-Length' => '5']);

		$this->createDirectPlugin('/other/files/f.bin', 42, 'object::user:other')->beforePut($this->request, $this->response);
	}

	public function testBeforeMoveIntoAnotherBucketRejectsAnotherDestination(): void {
		$this->expectException(BadRequest::class);

		$this->mockTree($this->createUploadFolder($this->createChunkedWriteStorage()), null, $this->createDestinationParent());
		$this->mockRequest('uploads/admin/upload-id/.file', []);

		$this->createDirectPlugin('/owner/files/dir/f.bin', 42)->beforeMove('uploads/admin/upload-id/.file', 'files/admin/dir/other.bin');
	}

	public function testBeforeMoveIntoAnotherBucketRejectsAReplacedDestination(): void {
		$this->expectException(PreconditionFailed::class);

		$replaced = $this->createMock(File::class);
		$replaced->method('getId')->willReturn(50);
		$parent = $this->createDestinationParent();
		$parent->method('childExists')->with('f.bin')->willReturn(true);
		$parent->method('getChild')->with('f.bin')->willReturn($replaced);
		$this->mockTree($this->createUploadFolder($this->createChunkedWriteStorage()), null, $parent);
		$this->mockRequest('uploads/admin/upload-id/.file', []);

		$this->createDirectPlugin('/owner/files/dir/f.bin', 42)->beforeMove('uploads/admin/upload-id/.file', 'files/admin/dir/f.bin');
	}

	public function testBeforeDeleteKeepsAnExistingFileNamedPart(): void {
		$inner = $this->createDestinationStorage('bucket-b', ['files/dir/f.part' => 42]);
		$inner->expects($this->once())->method('cancelChunkedWrite')->with('files/dir/f.part', 'upload-token');
		$inner->expects($this->never())->method('unlink');
		$this->mockRootFolder('/owner/files/dir/f.part', 42, $inner);

		$uploadFolder = $this->createUploadFolder($this->createChunkedWriteStorage());
		$this->tree->method('getNodeForPath')->with('uploads/admin/upload-id')->willReturn($uploadFolder);
		$this->request->method('getPath')->willReturn('uploads/admin/upload-id');

		$this->assertTrue($this->createDirectPlugin('/owner/files/dir/f.part', 42)->beforeDelete($this->request, $this->response));
	}

	private function createDirectPlugin(string $directPath, int $targetId, string $storageId = 'object::user:admin'): ChunkingV2Plugin {
		$cache = $this->createMock(Redis::class);
		$cache->method('get')->with('upload-id')->willReturn([
			ChunkingV2Plugin::UPLOAD_ID => 'upload-token',
			ChunkingV2Plugin::UPLOAD_TARGET_PATH => 'files/admin/dir/f.bin',
			ChunkingV2Plugin::UPLOAD_TARGET_ID => $targetId,
			ChunkingV2Plugin::UPLOAD_DIRECT_PATH => $directPath,
			ChunkingV2Plugin::UPLOAD_STORAGE_ID => $storageId,
		]);
		return $this->createPluginWithCache($cache);
	}

	private function createPluginWithCache(Redis $cache): ChunkingV2Plugin {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->willReturnCallback(static fn (string $key, mixed $default = '') => $key === 'memcache.distributed' ? Redis::class : $default);
		$this->overwriteService(IConfig::class, $config);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$plugin = new ChunkingV2Plugin($cacheFactory);
		$plugin->initialize($this->server);
		return $plugin;
	}

	/**
	 * The object store storage of a share owner or team folder, in bucket $bucket.
	 *
	 * @param array<string, int> $paths internal path => file id
	 */
	private function createDestinationStorage(string $bucket, array $paths, array $parts = []): ObjectStoreStorage&MockObject {
		$objectStore = $this->createMock(S3::class);
		$objectStore->method('getStorageId')->willReturn($bucket);
		$objectStore->method('getMultipartUploads')->willReturn($parts);

		$cache = $this->createMock(\OCP\Files\Cache\ICache::class);
		$cache->method('getPathById')->willReturnCallback(static fn (int $id): ?string => array_flip($paths)[$id] ?? null);
		$cache->method('getId')->willReturnCallback(static fn (string $path): int => $paths[$path] ?? -1);
		$cache->expects($this->never())->method('update');

		$storage = $this->createMock(ObjectStoreStorage::class);
		$storage->method('getId')->willReturn('object::user:owner');
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ObjectStoreStorage::class);
		$storage->method('getObjectStore')->willReturn($objectStore);
		$storage->method('getCache')->willReturn($cache);
		return $storage;
	}

	/** A shared folder: its jail resolves to $inner */
	private function createSharedParent(ObjectStoreStorage $inner, int $id): Directory&MockObject {
		$shareStorage = $this->createMock(Jail::class);
		$shareStorage->method('getId')->willReturn('shared::dir');
		$shareStorage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ObjectStoreStorage::class);
		$shareStorage->method('getInstanceOfStorage')->willReturn($inner);

		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($shareStorage);
		$folder->method('getId')->willReturn($id);
		$folder->method('getPath')->willReturn('/owner/files/dir');
		$folder->method('isCreatable')->willReturn(true);

		$parent = $this->createMock(Directory::class);
		$parent->method('getNode')->willReturn($folder);
		$parent->method('childExists')->with('f.bin')->willReturn(false);
		return $parent;
	}

	private function mockRootFolder(string $path, int $id, ObjectStoreStorage $storage): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn($id);
		$node->method('getStorage')->willReturn($storage);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('get')->with($path)->willReturn($node);
		$this->overwriteService(IRootFolder::class, $rootFolder);
	}

	private function createPlugin(): ChunkingV2Plugin {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->willReturnCallback(static fn (string $key, mixed $default = '') => $key === 'memcache.distributed' ? Redis::class : $default);
		$this->overwriteService(IConfig::class, $config);

		$cache = $this->createMock(Redis::class);
		$cache->method('get')->with('upload-id')->willReturn([
			ChunkingV2Plugin::UPLOAD_ID => 'upload-token',
			ChunkingV2Plugin::UPLOAD_TARGET_PATH => 'files/admin/dir/f.bin',
			ChunkingV2Plugin::UPLOAD_TARGET_ID => 42,
		]);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$plugin = new ChunkingV2Plugin($cacheFactory);
		$plugin->initialize($this->server);
		return $plugin;
	}

	private function createChunkedWriteStorage(): ObjectStoreStorage&MockObject {
		$storage = $this->createMock(ObjectStoreStorage::class);
		$storage->method('getId')->willReturn('object::user:admin');
		$storage->method('instanceOfStorage')
			->willReturnCallback(static fn (string $class): bool => in_array($class, [IChunkedFileWrite::class, ObjectStoreStorage::class], true));
		$objectStore = $this->createMock(S3::class);
		$objectStore->method('getStorageId')->willReturn('bucket-a');
		$storage->method('getObjectStore')->willReturn($objectStore);
		return $storage;
	}

	private function createUploadFolder(ObjectStoreStorage $storage): UploadFolder&MockObject {
		$uploadFolder = $this->createMock(UploadFolder::class);
		$uploadFolder->method('getName')->willReturn('upload-id');
		$uploadFolder->method('getStorage')->willReturn($storage);
		return $uploadFolder;
	}

	private function createExistingTarget(ObjectStoreStorage $storage): File&MockObject {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('isUpdateable')->willReturn(true);
		$node->method('getStorage')->willReturn($storage);

		$target = $this->createMock(File::class);
		$target->method('getNode')->willReturn($node);
		$target->method('getInternalPath')->willReturn('files/dir/f.bin');
		return $target;
	}

	private function createDestinationParent(int|float $free = FileInfo::SPACE_UNLIMITED): Directory&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('getFreeSpace')->willReturn($free);

		$parent = $this->createMock(Directory::class);
		$parent->method('getNode')->willReturn($folder);
		return $parent;
	}

	private function mockTree(UploadFolder $uploadFolder, ?File $target, ?Directory $destinationParent = null): void {
		$this->tree->method('getNodeForPath')
			->willReturnCallback(static fn (string $path) => match ($path) {
				'uploads/admin/upload-id' => $uploadFolder,
				'files/admin/dir/f.bin' => $target ?? throw new NotFound(),
				'files/admin/dir' => $destinationParent ?? throw new NotFound(),
				default => throw new NotFound(),
			});
	}

	private function mockRequest(string $path, array $headers): void {
		$headers['Destination'] = 'http://localhost/remote.php/dav/files/admin/dir/f.bin';
		$this->request->method('getPath')->willReturn($path);
		$this->request->method('getHeader')
			->willReturnCallback(static fn (string $name): ?string => $headers[$name] ?? null);
		$this->request->method('getBodyAsStream')->willReturn(fopen('php://memory', 'r'));
		$this->server->method('calculateUri')->willReturn('files/admin/dir/f.bin');
	}
}
