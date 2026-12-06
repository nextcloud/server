<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\TestCase;

class ObjectStoreMoveFailureTest extends TestCase {
	public function testAnUnremovedSourceDoesNotReplaceTheDestinationIndex(): void {
		$origin = $this->createMock(IStorage::class);
		$origin->method('isDeletable')->with('before.txt')->willReturn(true);
		$origin->method('getCache')->willReturn($this->createStub(ICache::class));
		$origin->method('fopen')->with('before.txt', 'r')->willReturn(fopen('php://memory', 'rb'));
		$origin->expects($this->once())->method('unlink')->with('before.txt')->willReturn(false);
		$entry = $this->fileEntry();

		$target = $this->storage('target');
		$target->expects($this->never())->method('getCache');

		$this->assertFalse($target->moveFromStorage($origin, 'before.txt', 'after.txt', $entry));
	}

	public function testRemovalExceptionsRestoreSourceCacheBehaviour(): void {
		$origin = $this->storage('origin', ['isDeletable', 'fopen', 'unlink', 'setPreserveCacheOnDelete']);
		$origin->method('isDeletable')->willReturn(true);
		$origin->method('getCache')->willReturn($this->createStub(ICache::class));
		$origin->method('fopen')->willReturn(fopen('php://memory', 'rb'));
		$origin->method('unlink')->willThrowException(new \RuntimeException('Storage unavailable'));
		$calls = [];
		$origin->expects($this->exactly(2))->method('setPreserveCacheOnDelete')
			->willReturnCallback(static function (bool $preserve) use (&$calls): void {
				$calls[] = $preserve;
			});

		$target = $this->storage('target');
		$target->expects($this->never())->method('getCache');
		try {
			$target->moveFromStorage($origin, 'before.txt', 'after.txt', $this->fileEntry());
			$this->fail('The storage exception must reach the caller');
		} catch (\RuntimeException $e) {
			$this->assertSame('Storage unavailable', $e->getMessage());
		}
		$this->assertSame([true, false], $calls);
	}

	private function fileEntry(): ICacheEntry {
		$entry = $this->createStub(ICacheEntry::class);
		$entry->method('getPath')->willReturn('before.txt');
		$entry->method('getId')->willReturn(40);
		$entry->method('getMimeType')->willReturn('text/plain');
		return $entry;
	}

	/**
	 * @return ObjectStoreStorage&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function storage(string $name, array $methods = []): ObjectStoreStorage {
		$storage = $this->createPartialMock(ObjectStoreStorage::class, ['getCache', ...$methods]);
		$store = $this->createStub(IObjectStore::class);
		$store->method('getStorageId')->willReturn($name);
		(new \ReflectionProperty(ObjectStoreStorage::class, 'objectStore'))->setValue($storage, $store);
		return $storage;
	}
}
