<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\Local;
use OC\Files\Storage\Temporary;
use OCP\Files;
use OCP\Files\Storage\IStorage;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
class PreserveMtimeMoveTest extends \Test\TestCase {
	private const MTIME = 1_500_000_000;

	private string $tmpDir;
	private IStorage $source;
	/** @var string[] */
	private array $extraDirs = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->tmpDir = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->source = new \OC\Files\Storage\CommonTest(['datadir' => $this->tmpDir . '/source']);
		mkdir($this->tmpDir . '/source');

		$this->source->mkdir('folder');
		$this->source->mkdir('folder/sub');
		$this->source->file_put_contents('folder/a.txt', 'a');
		$this->source->file_put_contents('folder/sub/b.txt', 'b');
		$this->source->file_put_contents('single.txt', 'single');
		foreach (['folder/a.txt', 'folder/sub/b.txt', 'folder/sub', 'folder', 'single.txt'] as $path) {
			$this->source->touch($path, self::MTIME);
		}
		$this->source->getScanner()->scan('');
	}

	#[\Override]
	protected function tearDown(): void {
		Files::rmdirr($this->tmpDir);
		foreach ($this->extraDirs as $dir) {
			Files::rmdirr($dir);
		}
		parent::tearDown();
	}

	public static function targetProvider(): array {
		return [
			'Common' => ['common'],
			'Local' => ['local'],
			'ObjectStore' => ['objectstore'],
		];
	}

	private function createTarget(string $type): IStorage {
		mkdir($this->tmpDir . '/target');
		return match ($type) {
			'common' => new \OC\Files\Storage\CommonTest(['datadir' => $this->tmpDir . '/target']),
			'local' => new Local(['datadir' => $this->tmpDir . '/target']),
			'objectstore' => new \Test\Files\ObjectStore\ObjectStoreStorageOverwrite(['objectstore' => new \OC\Files\ObjectStore\StorageObjectStore(new Temporary())]),
		};
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('targetProvider')]
	public function testMoveFolderPreservesNestedMtimes(string $type): void {
		$target = $this->createTarget($type);

		$this->assertTrue($target->moveFromStorage($this->source, 'folder', 'moved'));

		foreach (['moved/a.txt', 'moved/sub', 'moved/sub/b.txt', 'moved'] as $path) {
			$this->assertSame(self::MTIME, $target->filemtime($path), $path);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('targetProvider')]
	public function testMoveFilePreservesMtime(string $type): void {
		$target = $this->createTarget($type);

		$this->assertTrue($target->moveFromStorage($this->source, 'single.txt', 'moved.txt'));

		$this->assertSame(self::MTIME, $target->filemtime('moved.txt'));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('targetProvider')]
	public function testCopyFromStorageWithPreserveMtimeKeepsMtimes(string $type): void {
		$target = $this->createTarget($type);

		$this->assertTrue($target->copyFromStorage($this->source, 'folder', 'copied', true));
		$this->assertTrue($target->copyFromStorage($this->source, 'single.txt', 'copied.txt', true));

		foreach (['copied/a.txt', 'copied/sub', 'copied/sub/b.txt', 'copied.txt'] as $path) {
			$this->assertSame(self::MTIME, $target->filemtime($path), $path);
		}
	}

	/**
	 * A Local external storage on another file system cannot be reached with rename(),
	 * so the move falls back to copy and delete
	 */
	public function testMoveToLocalStorageOnOtherFilesystemPreservesMtimes(): void {
		$sourceDir = sys_get_temp_dir() . '/nc67479-' . bin2hex(random_bytes(6));
		mkdir($sourceDir);
		$this->extraDirs[] = $sourceDir;
		if (stat($sourceDir)['dev'] === stat($this->tmpDir)['dev']) {
			$this->markTestSkipped('Temporary directory and temp manager directory are on the same file system');
		}

		$source = new Local(['datadir' => $sourceDir]);
		$source->mkdir('folder');
		$source->mkdir('folder/sub');
		$source->file_put_contents('folder/a.txt', 'a');
		$source->file_put_contents('folder/sub/b.txt', 'b');
		$source->file_put_contents('single.txt', 'single');
		foreach (['folder/a.txt', 'folder/sub/b.txt', 'folder/sub', 'folder', 'single.txt'] as $path) {
			$source->touch($path, self::MTIME);
		}
		$target = $this->createTarget('local');

		$this->assertTrue($target->moveFromStorage($source, 'folder', 'moved'));
		$this->assertTrue($target->moveFromStorage($source, 'single.txt', 'moved.txt'));

		$this->assertFalse($source->file_exists('folder'));
		$this->assertFalse($source->file_exists('single.txt'));
		foreach (['moved/a.txt', 'moved/sub', 'moved/sub/b.txt', 'moved', 'moved.txt'] as $path) {
			$this->assertSame(self::MTIME, $target->filemtime($path), $path);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('targetProvider')]
	public function testCopyFromStorageWithoutPreserveMtimeUsesCurrentTime(string $type): void {
		$target = $this->createTarget($type);
		$before = time();

		$this->assertTrue($target->copyFromStorage($this->source, 'folder', 'copied'));

		foreach (['copied/a.txt', 'copied/sub/b.txt'] as $path) {
			$this->assertGreaterThanOrEqual($before, $target->filemtime($path), $path);
		}
	}
}
