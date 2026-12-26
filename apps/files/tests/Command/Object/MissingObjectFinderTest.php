<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Command\Object;

use OC\Files\ObjectStore\HomeObjectStoreStorage;
use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OC\Files\Storage\Temporary;
use OCA\Files\Command\Object\MissingObjectFinder;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\Files\ObjectStore\IObjectStoreMetaData;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * Object store keeping its objects in memory, listed by name like S3
 */
class MemoryObjectStore implements IObjectStore, IObjectStoreMetaData {
	/** @var array<string, int> sizes by urn */
	public array $objects = [];

	#[\Override]
	public function getStorageId() {
		return 'memory';
	}

	#[\Override]
	public function readObject($urn) {
		throw new \Exception('not implemented');
	}

	#[\Override]
	public function writeObject($urn, $stream, ?string $mimetype = null) {
		$this->objects[$urn] = strlen(stream_get_contents($stream));
	}

	#[\Override]
	public function deleteObject($urn) {
		unset($this->objects[$urn]);
	}

	#[\Override]
	public function objectExists($urn) {
		return isset($this->objects[$urn]);
	}

	#[\Override]
	public function copyObject($from, $to) {
		$this->objects[$to] = $this->objects[$from];
	}

	#[\Override]
	public function preSignedUrl(string $urn, \DateTimeInterface $expiration, ?string $filename = null): ?string {
		return null;
	}

	#[\Override]
	public function getObjectMetaData(string $urn): array {
		return ['size' => $this->objects[$urn]];
	}

	#[\Override]
	public function listObjects(string $prefix = ''): \Iterator {
		$urns = array_filter(array_keys($this->objects), static fn (string $urn): bool => str_starts_with($urn, $prefix));
		sort($urns, SORT_STRING);
		foreach ($urns as $urn) {
			yield ['urn' => $urn, 'metadata' => ['size' => $this->objects[$urn]]];
		}
	}

	#[\Override]
	public function writeObjectWithMetaData(string $urn, $stream, array $metaData): void {
		$this->writeObject($urn, $stream);
	}
}

/**
 * Serves fixed file cache entries, to test ids with different numbers of digits
 */
class FixedEntriesFinder extends MissingObjectFinder {
	/**
	 * @param list<array{fileid: int, storage: int, path: string, size: int}> $entries in file id order
	 */
	public function __construct(
		private readonly array $entries,
	) {
	}

	#[\Override]
	protected function getEntries(int $digits, array $storages): \Generator {
		foreach ($this->entries as $entry) {
			if (strlen((string)$entry['fileid']) === $digits) {
				yield $entry;
			}
		}
	}

	#[\Override]
	protected function getMaxFileId(): int {
		return max(array_column($this->entries, 'fileid'));
	}
}

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class MissingObjectFinderTest extends TestCase {
	private MemoryObjectStore $objectStore;
	private PrimaryObjectStoreConfig&MockObject $objectStoreConfig;
	private MissingObjectFinder $finder;
	/** @var list<ObjectStoreStorage> */
	private array $storages = [];

	protected function setUp(): void {
		parent::setUp();
		$this->objectStore = new MemoryObjectStore();
		$this->objectStoreConfig = $this->createMock(PrimaryObjectStoreConfig::class);
		$this->finder = new MissingObjectFinder(
			Server::get(IDBConnection::class),
			Server::get(IMimeTypeLoader::class),
			$this->objectStoreConfig,
		);
	}

	protected function tearDown(): void {
		foreach ($this->storages as $storage) {
			$storage->getCache()->clear();
		}
		Server::get(IConfig::class)->deleteAppFromAllUsers('homeobjectstore');
		parent::tearDown();
	}

	private function createStorage(?string $user = null): ObjectStoreStorage {
		if ($user === null) {
			$storage = new ObjectStoreStorage(['objectstore' => $this->objectStore, 'storageid' => $this->getUniqueID('missing')]);
		} else {
			$iUser = $this->createMock(IUser::class);
			$iUser->method('getUID')->willReturn($user);
			$storage = new HomeObjectStoreStorage(['objectstore' => $this->objectStore, 'user' => $iUser]);
		}
		$storage->getCache()->put('', ['size' => 0, 'mtime' => 0, 'mimetype' => 'httpd/unix-directory']);
		$this->storages[] = $storage;
		return $storage;
	}

	/**
	 * @param array<int, string> $storages
	 * @return list<array{fileid: int, storage: string, path: string, size: int, object_size: ?int}>
	 */
	private function find(array $storages, bool $sizeMismatch = false): array {
		return iterator_to_array($this->finder->find($this->objectStore, $storages, $sizeMismatch), false);
	}

	private static function storageIds(ObjectStoreStorage ...$storages): array {
		$ids = [];
		foreach ($storages as $storage) {
			$ids[$storage->getCache()->getNumericStorageId()] = $storage->getId();
		}
		return $ids;
	}

	public function testMergesIdsInListingOrder(): void {
		$entries = array_map(static fn (int $fileId): array => ['fileid' => $fileId, 'storage' => 1, 'path' => "file$fileId", 'size' => 1], [1, 2, 9, 10, 11, 99, 100, 101, 1000]);
		$this->finder = new FixedEntriesFinder($entries);
		foreach ([1, 10, 11, 100, 1000] as $fileId) {
			$this->objectStore->objects['urn:oid:' . $fileId] = 1;
		}

		$missing = array_column($this->find([1 => 'object::store:memory']), 'fileid');

		sort($missing);
		$this->assertSame([2, 9, 99, 101], $missing);
	}

	public function testRejectsUnsortedListing(): void {
		$this->finder = new FixedEntriesFinder([['fileid' => 1, 'storage' => 1, 'path' => 'file', 'size' => 1]]);
		$objectStore = $this->createMockForIntersectionOfInterfaces([IObjectStore::class, IObjectStoreMetaData::class]);
		$objectStore->method('listObjects')->willReturn(new \ArrayIterator([
			['urn' => 'urn:oid:20', 'metadata' => null],
			['urn' => 'urn:oid:10', 'metadata' => null],
		]));

		$this->expectException(\UnexpectedValueException::class);
		iterator_to_array($this->finder->find($objectStore, [1 => 'object::store:memory'], false));
	}

	public function testFindsEntriesWithoutObject(): void {
		$storage = $this->createStorage();
		$storage->file_put_contents('kept.txt', 'foo');
		$missingId = $storage->getCache()->put('missing.txt', ['size' => 3, 'mtime' => 0, 'mimetype' => 'text/plain']);
		$storage->mkdir('folder');
		$otherStorage = $this->createStorage();
		$otherStorage->getCache()->put('other.txt', ['size' => 3, 'mtime' => 0, 'mimetype' => 'text/plain']);

		$missing = $this->find(self::storageIds($storage));

		$this->assertSame([[
			'fileid' => $missingId,
			'storage' => $storage->getId(),
			'path' => 'missing.txt',
			'size' => 3,
			'object_size' => null,
		]], $missing);
	}

	public function testChecksCandidatesAgain(): void {
		$storage = $this->createStorage();
		$fileId = $storage->getCache()->put('late.txt', ['size' => 3, 'mtime' => 0, 'mimetype' => 'text/plain']);
		$objectStore = $this->createMockForIntersectionOfInterfaces([IObjectStore::class, IObjectStoreMetaData::class]);
		$objectStore->method('listObjects')->willReturn(new \ArrayIterator([]));
		$objectStore->method('objectExists')->with('urn:oid:' . $fileId)->willReturn(true);

		$this->assertSame([], iterator_to_array($this->finder->find($objectStore, self::storageIds($storage), false), false));
	}

	public function testSizeMismatch(): void {
		$storage = $this->createStorage();
		$storage->file_put_contents('same.txt', 'foo');
		$storage->file_put_contents('changed.txt', 'foo');
		$changedId = $storage->getCache()->getId('changed.txt');
		$storage->getCache()->update($changedId, ['size' => 10]);

		$this->assertSame([], $this->find(self::storageIds($storage)));
		$this->assertSame([[
			'fileid' => $changedId,
			'storage' => $storage->getId(),
			'path' => 'changed.txt',
			'size' => 10,
			'object_size' => 3,
		]], $this->find(self::storageIds($storage), sizeMismatch: true));
	}

	public function testStoragesOfBucket(): void {
		$root = $this->createStorage();
		$alice = $this->createStorage('missing-alice');
		$bob = $this->createStorage('missing-bob');
		$config = Server::get(IConfig::class);
		$config->setUserValue('missing-alice', 'homeobjectstore', 'bucket', 'nc1');
		$config->setUserValue('missing-bob', 'homeobjectstore', 'bucket', 'nc2');
		$this->objectStoreConfig->method('getObjectStoreConfigForRoot')
			->willReturn(['class' => MemoryObjectStore::class, 'arguments' => ['multibucket' => true, 'bucket' => 'nc0']]);
		$ours = self::storageIds($root, $alice, $bob);

		$this->assertSame(self::storageIds($root), array_intersect_key($this->finder->getStorages('nc0'), $ours));
		$this->assertSame(self::storageIds($alice), array_intersect_key($this->finder->getStorages('nc1'), $ours));
		$this->assertSame($ours, array_intersect_key($this->finder->getStorages(null), $ours));
	}
}
