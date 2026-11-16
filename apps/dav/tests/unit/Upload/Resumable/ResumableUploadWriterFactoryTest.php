<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload\Resumable;

use OC\Files\Storage\Local;
use OCA\DAV\Upload\Resumable\PartFileWriter;
use OCA\DAV\Upload\Resumable\ResumableUpload;
use OCA\DAV\Upload\Resumable\ResumableUploadBackend;
use OCA\DAV\Upload\Resumable\ResumableUploadWriterFactory;
use OCP\Encryption\IManager;
use OCP\Files\GenericFileException;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class ResumableUploadWriterFactoryTest extends TestCase {
	/**
	 * @param array<string, ?IStorage> $storages Storage of the mount of each path
	 */
	private function getFactory(array $storages, bool $encryptionEnabled = false): ResumableUploadWriterFactory {
		$mountManager = $this->createMock(IMountManager::class);
		$mountManager
			->method('find')
			->willReturnCallback(function (string $path) use ($storages): ?IMountPoint {
				if (!array_key_exists($path, $storages)) {
					return null;
				}

				$mount = $this->createMock(IMountPoint::class);
				$mount->method('getStorage')->willReturn($storages[$path]);
				$mount->method('getInternalPath')->willReturnCallback(fn (string $path): string => 'internal' . $path);
				return $mount;
			});

		$encryptionManager = $this->createMock(IManager::class);
		$encryptionManager->method('isEnabled')->willReturn($encryptionEnabled);

		return new ResumableUploadWriterFactory($this->createMock(ISetupManager::class), $mountManager, $encryptionManager);
	}

	/**
	 * @param list<class-string> $classes
	 */
	private function getStorage(string $id, array $classes): IStorage&MockObject {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn($id);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => in_array($class, $classes, true));
		return $storage;
	}

	/**
	 * @return array<string, array{list<class-string>, bool, ?ResumableUploadBackend}>
	 */
	public static function dataGetBackend(): array {
		return [
			'local' => [[Local::class], false, ResumableUploadBackend::PartFile],
			'local with encryption' => [[Local::class], true, null],
			'other' => [[], false, null],
		];
	}

	/**
	 * @param list<class-string> $classes
	 */
	#[DataProvider('dataGetBackend')]
	public function testGetBackend(array $classes, bool $encryptionEnabled, ?ResumableUploadBackend $expected): void {
		$storage = $this->getStorage('storage', $classes);
		$factory = $this->getFactory(['/user/files/test.txt' => $storage, '/user/files/test.part' => $storage], $encryptionEnabled);

		$this->assertEquals($expected, $factory->getBackend('/user/files/test.txt', '/user/files/test.part'));
	}

	public function testGetBackendDifferentStorages(): void {
		$factory = $this->getFactory([
			'/user/files/test.txt' => $this->getStorage('target', [Local::class]),
			'/user/files/test.part' => $this->getStorage('part', [Local::class]),
		]);

		$this->assertNull($factory->getBackend('/user/files/test.txt', '/user/files/test.part'));
	}

	public function testGetBackendWithoutMount(): void {
		$this->assertNull($this->getFactory([])->getBackend('/user/files/test.txt', '/user/files/test.part'));
	}

	public function testGetPartPath(): void {
		$factory = $this->getFactory([]);

		$this->assertEquals('/user/files/dir/' . hash('xxh128', 'test.txt') . '.resumable-token.part', $factory->getPartPath('/user/files/dir/test.txt', 'token'));
	}

	public function testGet(): void {
		$storage = $this->getStorage('storage', [Local::class]);
		$storage->method('filesize')->willReturn(3);
		$upload = new ResumableUpload();
		$upload->partPath = '/user/files/test.part';
		$upload->backend = ResumableUploadBackend::PartFile;

		$writer = $this->getFactory(['/user/files/test.part' => $storage])->get($upload);
		$this->assertInstanceOf(PartFileWriter::class, $writer);
		$this->assertEquals([$storage, 'internal/user/files/test.part'], $writer->finalize());
	}

	public function testGetWithoutMount(): void {
		$upload = new ResumableUpload();
		$upload->partPath = '/user/files/test.part';
		$upload->backend = ResumableUploadBackend::PartFile;

		$this->expectException(GenericFileException::class);
		$this->getFactory([])->get($upload);
	}
}
