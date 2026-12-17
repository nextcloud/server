<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\BackgroundJob;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OC\Files\ObjectStore\StorageObjectStore;
use OC\Files\Storage\Temporary;
use OCA\Files\BackgroundJob\CleanupStalePartFiles;
use OCA\Files\ConfigLexicon;
use OCA\Files\Service\ObjectStoreStorageResolver;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class CleanupStalePartFilesWithSmallBatch extends CleanupStalePartFiles {
	public const BATCH_SIZE = 1;
}

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class CleanupStalePartFilesTest extends TestCase {
	private const NOW = 1_800_000_000;
	private const OLD = self::NOW - 2 * CleanupStalePartFiles::DEFAULT_AGE;
	private const RECENT = self::NOW - 3600;

	private IAppConfig $appConfig;
	private ObjectStoreResolverStub $resolver;
	private StorageObjectStore $objectStore;
	private ObjectStoreStorage $storage;
	private Temporary $localStorage;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = Server::get(IAppConfig::class);
		$this->appConfig->deleteKey('files', ConfigLexicon::STALE_PART_FILES_LAST_FILEID);

		$this->objectStore = new StorageObjectStore(new Temporary());
		$this->storage = new ObjectStoreStorage([
			'objectstore' => $this->objectStore,
			'storageid' => 'stale-part-test-' . $this->getUniqueID(),
		]);
		$this->addFolder($this->storage, '');
		$this->addFolder($this->storage, 'files');
		$this->localStorage = new Temporary();
		$this->addFolder($this->localStorage, '');

		$this->resolver = new ObjectStoreResolverStub($this->storage);
	}

	protected function tearDown(): void {
		$this->storage->getCache()->clear();
		$this->localStorage->getCache()->clear();
		$this->appConfig->deleteKey('files', ConfigLexicon::STALE_PART_FILES_LAST_FILEID);
		parent::tearDown();
	}

	private function addFolder(\OC\Files\Storage\Storage $storage, string $path): void {
		$storage->getCache()->put($path, ['size' => 0, 'mtime' => self::OLD, 'storage_mtime' => self::OLD, 'mimetype' => 'httpd/unix-directory']);
	}

	private function addFile(\OC\Files\Storage\Storage $storage, string $path, int $mtime, bool $withObject = false): int {
		$fileId = $storage->getCache()->put($path, ['size' => 42, 'mtime' => $mtime, 'storage_mtime' => $mtime, 'mimetype' => 'text/plain']);
		if ($withObject && $storage instanceof ObjectStoreStorage) {
			$this->objectStore->writeObject($storage->getURN($fileId), fopen('data://text/plain,hello', 'r'));
		}
		return $fileId;
	}

	/**
	 * @param class-string<CleanupStalePartFiles> $class
	 */
	private function runJob(string $class = CleanupStalePartFiles::class): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueInt')
			->with('objectstore.stale_part_files_age', CleanupStalePartFiles::DEFAULT_AGE)
			->willReturn(CleanupStalePartFiles::DEFAULT_AGE);

		/** @var PrimaryObjectStoreConfig&MockObject $objectStoreConfig */
		$objectStoreConfig = $this->createMock(PrimaryObjectStoreConfig::class);
		$objectStoreConfig->method('hasObjectStore')->willReturn(true);

		$job = new $class(
			$time,
			Server::get(IDBConnection::class),
			$config,
			$this->appConfig,
			Server::get(IMimeTypeLoader::class),
			$objectStoreConfig,
			$this->resolver,
			Server::get(LoggerInterface::class),
		);
		self::invokePrivate($job, 'run', [null]);
	}

	private function getCursor(): int {
		return $this->appConfig->getValueInt('files', ConfigLexicon::STALE_PART_FILES_LAST_FILEID, lazy: true);
	}

	public function testRemovesOldPartFileWithoutObject(): void {
		$this->addFile($this->storage, 'files/upload.txt.part', self::OLD);

		$this->runJob();

		$this->assertFalse($this->storage->getCache()->inCache('files/upload.txt.part'));
		$this->assertSame(0, $this->getCursor());
	}

	public function testKeepsOldPartFileWithObject(): void {
		$this->addFile($this->storage, 'files/upload.txt.part', self::OLD, withObject: true);

		$this->runJob();

		$this->assertTrue($this->storage->getCache()->inCache('files/upload.txt.part'));
	}

	public function testKeepsRecentPartFile(): void {
		$this->addFile($this->storage, 'files/upload.txt.part', self::RECENT);

		$this->runJob();

		$this->assertTrue($this->storage->getCache()->inCache('files/upload.txt.part'));
	}

	public function testKeepsOtherFiles(): void {
		$this->addFile($this->storage, 'files/upload.txt', self::OLD);
		$this->addFile($this->storage, 'files/upload_part', self::OLD);
		$this->addFolder($this->storage, 'files/folder.part');

		$this->runJob();

		$this->assertTrue($this->storage->getCache()->inCache('files/upload.txt'));
		$this->assertTrue($this->storage->getCache()->inCache('files/upload_part'));
		$this->assertTrue($this->storage->getCache()->inCache('files/folder.part'));
	}

	public function testIgnoresOtherStorages(): void {
		$this->addFile($this->localStorage, 'upload.txt.part', self::OLD);

		$this->runJob();

		$this->assertTrue($this->localStorage->getCache()->inCache('upload.txt.part'));
		$this->assertNotContains($this->localStorage->getId(), $this->resolver->requested);
	}

	public function testStoreErrorLeavesEverythingAndRetries(): void {
		$first = $this->addFile($this->storage, 'files/first.txt.part', self::OLD);
		$this->addFile($this->storage, 'files/second.txt.part', self::OLD);
		$this->appConfig->setValueInt('files', ConfigLexicon::STALE_PART_FILES_LAST_FILEID, $first - 1, lazy: true);

		$failingStore = $this->createMock(IObjectStore::class);
		$failingStore->method('getStorageId')->willReturn('failing');
		$failingStore->method('objectExists')->willThrowException(new \Exception('store unreachable'));
		$this->resolver->storage = new ObjectStoreStorage([
			'objectstore' => $failingStore,
			'storageid' => substr($this->storage->getId(), strlen('object::store:')),
		]);

		$this->runJob();

		$this->assertTrue($this->storage->getCache()->inCache('files/first.txt.part'));
		$this->assertTrue($this->storage->getCache()->inCache('files/second.txt.part'));
		$this->assertSame($first - 1, $this->getCursor());
	}

	public function testResumesFromLastFileId(): void {
		$first = $this->addFile($this->storage, 'files/first.txt.part', self::OLD);
		$second = $this->addFile($this->storage, 'files/second.txt.part', self::OLD);
		$this->appConfig->setValueInt('files', ConfigLexicon::STALE_PART_FILES_LAST_FILEID, $first - 1, lazy: true);

		$this->runJob(CleanupStalePartFilesWithSmallBatch::class);

		$this->assertFalse($this->storage->getCache()->inCache('files/first.txt.part'));
		$this->assertTrue($this->storage->getCache()->inCache('files/second.txt.part'));
		$this->assertSame($first, $this->getCursor());

		$this->runJob(CleanupStalePartFilesWithSmallBatch::class);

		$this->assertFalse($this->storage->getCache()->inCache('files/second.txt.part'));
		$this->assertSame($second, $this->getCursor());
	}
}

class ObjectStoreResolverStub extends ObjectStoreStorageResolver {
	/** @var list<string> */
	public array $requested = [];

	public function __construct(
		public ObjectStoreStorage $storage,
	) {
	}

	#[\Override]
	public function getStorage(string $storageId): ?ObjectStoreStorage {
		$this->requested[] = $storageId;
		return $storageId === $this->storage->getId() ? $this->storage : null;
	}
}
