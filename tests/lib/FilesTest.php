<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OCP\Files;
use OCP\ITempManager;
use OCP\Server;

class FilesTest extends TestCase {

	/**
	 * Tests recursive folder deletion with rmdirr()
	 */
	public function testRecursiveFolderDeletion(): void {
		$baseDir = Server::get(ITempManager::class)->getTemporaryFolder() . '/';
		mkdir($baseDir . 'a/b/c/d/e', 0777, true);
		mkdir($baseDir . 'a/b/c1/d/e', 0777, true);
		mkdir($baseDir . 'a/b/c2/d/e', 0777, true);
		mkdir($baseDir . 'a/b1/c1/d/e', 0777, true);
		mkdir($baseDir . 'a/b2/c1/d/e', 0777, true);
		mkdir($baseDir . 'a/b3/c1/d/e', 0777, true);
		mkdir($baseDir . 'a1/b', 0777, true);
		mkdir($baseDir . 'a1/c', 0777, true);
		file_put_contents($baseDir . 'a/test.txt', 'Hello file!');
		file_put_contents($baseDir . 'a/b1/c1/test one.txt', 'Hello file one!');
		file_put_contents($baseDir . 'a1/b/test two.txt', 'Hello file two!');
		Files::rmdirr($baseDir . 'a');

		$this->assertFalse(file_exists($baseDir . 'a'));
		$this->assertTrue(file_exists($baseDir . 'a1'));

		Files::rmdirr($baseDir);
		$this->assertFalse(file_exists($baseDir));
	}

	/**
	 * A folder with many entries must be removed completely
	 */
	public function testRecursiveFolderDeletionWithManyFiles(): void {
		$baseDir = Server::get(ITempManager::class)->getTemporaryFolder();
		mkdir($baseDir . '/app/js', 0777, true);
		mkdir($baseDir . '/app/l10n', 0777, true);
		for ($i = 0; $i < 600; $i++) {
			file_put_contents($baseDir . '/app/js/chunk-' . $i . '.mjs', 'x');
		}
		for ($i = 0; $i < 200; $i++) {
			file_put_contents($baseDir . '/app/l10n/lang-' . $i . '.json', '{}');
		}

		$this->assertTrue(Files::rmdirr($baseDir . '/app'));
		$this->assertFalse(file_exists($baseDir . '/app'));

		Files::rmdirr($baseDir);
	}

	/**
	 * With $deleteSelf = false only the contents are removed
	 */
	public function testRecursiveFolderDeletionKeepsFolder(): void {
		$baseDir = Server::get(ITempManager::class)->getTemporaryFolder();
		mkdir($baseDir . '/keep/sub', 0777, true);
		file_put_contents($baseDir . '/keep/file.txt', 'x');
		file_put_contents($baseDir . '/keep/sub/file.txt', 'x');

		$this->assertTrue(Files::rmdirr($baseDir . '/keep', false));
		$this->assertDirectoryExists($baseDir . '/keep');
		$this->assertSame(['.', '..'], scandir($baseDir . '/keep'));

		Files::rmdirr($baseDir);
	}

	/**
	 * Symlinks are removed, their targets are left untouched
	 */
	public function testRecursiveFolderDeletionDoesNotFollowSymlinks(): void {
		$baseDir = Server::get(ITempManager::class)->getTemporaryFolder();
		mkdir($baseDir . '/outside');
		file_put_contents($baseDir . '/outside/must-survive.txt', 'x');
		mkdir($baseDir . '/victim');
		symlink($baseDir . '/outside', $baseDir . '/victim/link');

		$this->assertTrue(Files::rmdirr($baseDir . '/victim'));
		$this->assertFalse(file_exists($baseDir . '/victim'));
		$this->assertFileExists($baseDir . '/outside/must-survive.txt');

		Files::rmdirr($baseDir);
	}

	/**
	 * A single file is deleted, a missing path is not an error
	 */
	public function testRecursiveDeletionOfFileAndMissingPath(): void {
		$baseDir = Server::get(ITempManager::class)->getTemporaryFolder();
		file_put_contents($baseDir . '/single.txt', 'x');

		$this->assertTrue(Files::rmdirr($baseDir . '/single.txt'));
		$this->assertFileDoesNotExist($baseDir . '/single.txt');
		$this->assertTrue(Files::rmdirr($baseDir . '/does-not-exist'));

		Files::rmdirr($baseDir);
	}
}
