<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Tests\Trash;

use OC\Files\Storage\Local;
use OCA\Files_Trashbin\Storage;
use OCA\Files_Trashbin\Trash\BackendNotFoundException;
use OCA\Files_Trashbin\Trash\ITrashBackend;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\TrashManager;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TrashManagerTest extends TestCase {

	private TrashManager $manager;
	private IStorage&MockObject $storage;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = new TrashManager();
		$this->storage = $this->createMock(IStorage::class);
		$this->storage->method('instanceOfStorage')
			->with(IStorage::class)
			->willReturn(true);
	}

	private function registerBackend(ITrashBackend $backend): void {
		$this->manager->registerBackend(IStorage::class, $backend);
	}

	public function testMoveToTrashWithoutBackend(): void {
		$this->assertFalse($this->manager->moveToTrash($this->storage, 'files/test.txt'));
	}

	public function testMoveToTrashUsesBackend(): void {
		$backend = $this->createMock(ITrashBackend::class);
		$backend->expects($this->once())
			->method('moveToTrash')
			->with($this->storage, 'files/test.txt')
			->willReturn(true);
		$this->registerBackend($backend);

		$this->assertTrue($this->manager->moveToTrash($this->storage, 'files/test.txt'));
	}

	/**
	 * The backend must not see the delete it performs itself, but the pause has
	 * to be released again afterwards so following deletes still get trashed.
	 */
	public function testMoveToTrashPausesOnlyDuringTheMove(): void {
		$backend = $this->createMock(ITrashBackend::class);
		$backend->expects($this->exactly(2))
			->method('moveToTrash')
			->willReturnCallback(function (): bool {
				$this->assertFalse(
					$this->manager->moveToTrash($this->storage, 'files/nested.txt'),
					'Trash has to be paused while the backend moves a file',
				);
				return true;
			});
		$this->registerBackend($backend);

		$this->assertTrue($this->manager->moveToTrash($this->storage, 'files/first.txt'));
		$this->assertTrue($this->manager->moveToTrash($this->storage, 'files/second.txt'));
	}

	public function testMoveToTrashReleasesPauseOnException(): void {
		$backend = $this->createMock(ITrashBackend::class);
		$backend->method('moveToTrash')
			->willThrowException(new NotFoundException('test not found while trying to get owner'));
		$this->registerBackend($backend);

		$this->expectException(NotFoundException::class);
		try {
			$this->manager->moveToTrash($this->storage, 'files/test.txt');
		} finally {
			$this->assertFalse($this->invokePrivate($this->manager, 'trashPaused'));
		}
	}

	public function testGetBackendForStorageUsesTheMostSpecificType(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnCallback(fn (string $class): bool => in_array($class, [IStorage::class, Storage::class], true));
		$specific = $this->createMock(ITrashBackend::class);
		$this->manager->registerBackend(Storage::class, $specific);
		$this->manager->registerBackend(IStorage::class, $this->createMock(ITrashBackend::class));
		$this->manager->registerBackend(Local::class, $this->createMock(ITrashBackend::class));

		$this->assertSame($specific, $this->manager->getBackendForStorage($storage));
	}

	public function testGetBackendForStorageWithoutMatchingBackend(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturn(false);
		$this->manager->registerBackend(Local::class, $this->createMock(ITrashBackend::class));

		$this->expectException(BackendNotFoundException::class);
		$this->manager->getBackendForStorage($storage);
	}

	public function testListTrashRootListsAllBackendsNewestFirst(): void {
		$user = $this->createMock(IUser::class);
		$items = [];
		foreach ([10, 30, 20] as $deletedTime) {
			$items[$deletedTime] = $this->createMock(ITrashItem::class);
			$items[$deletedTime]->method('getDeletedTime')->willReturn($deletedTime);
		}
		$first = $this->createMock(ITrashBackend::class);
		$first->method('listTrashRoot')->with($user)->willReturn([$items[10], $items[30]]);
		$second = $this->createMock(ITrashBackend::class);
		$second->method('listTrashRoot')->with($user)->willReturn([$items[20]]);
		$this->manager->registerBackend(IStorage::class, $first);
		$this->manager->registerBackend(Storage::class, $second);

		$this->assertSame([$items[30], $items[20], $items[10]], $this->manager->listTrashRoot($user));
	}
}
