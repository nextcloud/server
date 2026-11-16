<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload\Resumable;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\Storage\Local;
use OCA\DAV\Upload\Resumable\MultipartWriter;
use OCA\DAV\Upload\Resumable\PartFileWriter;
use OCA\DAV\Upload\Resumable\ResumableUpload;
use OCA\DAV\Upload\Resumable\ResumableUploadBackend;
use OCA\DAV\Upload\Resumable\ResumableUploadWriterFactory;
use OCP\Encryption\IManager;
use OCP\Files\GenericFileException;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\Files\ObjectStore\IObjectStoreMultiPartUpload;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class ResumableUploadWriterFactoryTest extends TestCase {
	private const string PART_FILE = '/user/files/dir/xxh128.resumable-token.part';

	/**
	 * @param callable(string): ?IStorage $getStorage Storage of the mount of a path
	 */
	private function getFactory(callable $getStorage, bool $encryptionEnabled = false): ResumableUploadWriterFactory {
		$mountManager = $this->createMock(IMountManager::class);
		$mountManager
			->method('find')
			->willReturnCallback(function (string $path) use ($getStorage): ?IMountPoint {
				$storage = $getStorage($path);
				if ($storage === null) {
					return null;
				}

				$mount = $this->createMock(IMountPoint::class);
				$mount->method('getStorage')->willReturn($storage);
				$mount->method('getInternalPath')->willReturnCallback(fn (string $path): string => 'internal' . $path);
				return $mount;
			});

		$encryptionManager = $this->createMock(IManager::class);
		$encryptionManager->method('isEnabled')->willReturn($encryptionEnabled);

		return new ResumableUploadWriterFactory($this->createMock(ISetupManager::class), $mountManager, $encryptionManager, $this->createMock(IMimeTypeDetector::class));
	}

	/**
	 * @param list<class-string> $classes
	 */
	private function getStorage(string $id, array $classes, bool $updatable = true): IStorage&MockObject {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn($id);
		$storage->method('isUpdatable')->willReturn($updatable);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => in_array($class, $classes, true));
		return $storage;
	}

	private function getObjectStoreStorage(string $objectStoreId, bool $multipart = true, bool $targetExists = false): ObjectStoreStorage&MockObject {
		$objectStore = $multipart
			? $this->createMockForIntersectionOfInterfaces([IObjectStore::class, IObjectStoreMultiPartUpload::class])
			: $this->createMock(IObjectStore::class);
		$objectStore->method('getStorageId')->willReturn($objectStoreId);

		$storage = $this->createMock(ObjectStoreStorage::class);
		$storage->method('getObjectStore')->willReturn($objectStore);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => $class === ObjectStoreStorage::class);
		$storage->method('is_file')->willReturn($targetExists);
		return $storage;
	}

	private function getUpload(): ResumableUpload {
		$upload = new ResumableUpload();
		$upload->userId = 'user';
		$upload->token = 'token';
		$upload->targetPath = '/user/files/dir/test.txt';
		return $upload;
	}

	public function testConfigureLocal(): void {
		$storage = $this->getStorage('storage', [Local::class]);
		$upload = $this->getUpload();

		$this->assertTrue($this->getFactory(fn (): IStorage => $storage)->configure($upload));
		$this->assertEquals(ResumableUploadBackend::PartFile, $upload->backend);
		$this->assertEquals('/user/files/dir/' . hash('xxh128', 'test.txt') . '.resumable-token.part', $upload->partPath);
	}

	public function testConfigureLocalPartOnOtherStorage(): void {
		$target = $this->getStorage('target', [Local::class]);
		$part = $this->getStorage('part', [Local::class]);

		$this->assertFalse($this->getFactory(fn (string $path): IStorage => str_ends_with($path, '.part') ? $part : $target)->configure($this->getUpload()));
	}

	public function testConfigureLocalCreateOnlyFolder(): void {
		$storage = $this->getStorage('storage', [Local::class], false);

		$this->assertFalse($this->getFactory(fn (): IStorage => $storage)->configure($this->getUpload()));
	}

	public function testConfigureEncryptionEnabled(): void {
		$storage = $this->getStorage('storage', [Local::class]);

		$this->assertFalse($this->getFactory(fn (): IStorage => $storage, true)->configure($this->getUpload()));
	}

	public function testConfigureUnsupportedStorage(): void {
		$storage = $this->getStorage('storage', []);

		$this->assertFalse($this->getFactory(fn (): IStorage => $storage)->configure($this->getUpload()));
	}

	public function testConfigureWithoutMount(): void {
		$this->assertFalse($this->getFactory(fn (): ?IStorage => null)->configure($this->getUpload()));
	}

	public function testConfigureObjectStoreExistingTarget(): void {
		$storage = $this->getObjectStoreStorage('bucket', targetExists: true);
		$upload = $this->getUpload();

		$this->assertTrue($this->getFactory(fn (): IStorage => $storage)->configure($upload));
		$this->assertEquals(ResumableUploadBackend::Multipart, $upload->backend);
		$this->assertEquals($upload->targetPath, $upload->partPath);
	}

	public function testConfigureObjectStoreNewTarget(): void {
		$storage = $this->getObjectStoreStorage('bucket');
		$home = $this->getObjectStoreStorage('bucket');
		$upload = $this->getUpload();

		$this->assertTrue($this->getFactory(fn (string $path): IStorage => str_starts_with($path, '/user/uploads/') ? $home : $storage)->configure($upload));
		$this->assertEquals(ResumableUploadBackend::Multipart, $upload->backend);
		$this->assertEquals('/user/uploads/resumable-token.part', $upload->partPath);
	}

	public function testConfigureObjectStoreNewTargetInOtherObjectStore(): void {
		$storage = $this->getObjectStoreStorage('bucket');
		$home = $this->getObjectStoreStorage('other-bucket');

		$this->assertFalse($this->getFactory(fn (string $path): IStorage => str_starts_with($path, '/user/uploads/') ? $home : $storage)->configure($this->getUpload()));
	}

	public function testConfigureObjectStoreWithoutMultipart(): void {
		$storage = $this->getObjectStoreStorage('bucket', false);

		$this->assertFalse($this->getFactory(fn (): IStorage => $storage)->configure($this->getUpload()));
	}

	public function testGetPartFileWriter(): void {
		$storage = $this->getStorage('storage', [Local::class]);
		$upload = $this->getUpload();
		$upload->partPath = self::PART_FILE;
		$upload->backend = ResumableUploadBackend::PartFile;

		$writer = $this->getFactory(fn (): IStorage => $storage)->get($upload);
		$this->assertInstanceOf(PartFileWriter::class, $writer);
		$this->assertEquals([$storage, 'internal' . self::PART_FILE], $writer->getPartFile());
	}

	public function testGetMultipartWriter(): void {
		$storage = $this->getObjectStoreStorage('bucket');
		$upload = $this->getUpload();
		$upload->partPath = '/user/uploads/resumable-token.part';
		$upload->backend = ResumableUploadBackend::Multipart;

		$writer = $this->getFactory(fn (): IStorage => $storage)->get($upload);
		$this->assertInstanceOf(MultipartWriter::class, $writer);
		$this->assertEquals([$storage, 'internal/user/uploads/resumable-token.part'], $writer->getPartFile());
	}

	public function testGetWithoutMount(): void {
		$upload = $this->getUpload();
		$upload->partPath = self::PART_FILE;
		$upload->backend = ResumableUploadBackend::PartFile;

		$this->expectException(GenericFileException::class);
		$this->getFactory(fn (): ?IStorage => null)->get($upload);
	}
}
