<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\Info;

use OC\Core\Command\Info\FileUtils;
use OC\Files\Cache\Scanner;
use OCP\Files\IRootFolder;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group(name: 'DB')]
class FileUtilsTest extends TestCase {
	public static function nonPositiveIdProvider(): array {
		return [['0'], ['-1']];
	}

	#[DataProvider('nonPositiveIdProvider')]
	public function testGetNodeRejectsNonPositiveId(string $id): void {
		// Cache::get(0) looks up the path "0" instead of a file id
		$storage = Server::get(IRootFolder::class)->getMount('')->getStorage();
		$storage->mkdir('0');
		$storage->getScanner()->scan('', Scanner::SCAN_SHALLOW);
		$storage->getCache()->put('0', ['mimetype' => 'httpd/unix-directory', 'size' => 0, 'mtime' => 1, 'etag' => 'etag']);
		$this->assertNotFalse($storage->getCache()->get(0));

		try {
			$this->assertNull(Server::get(FileUtils::class)->getNode($id));
		} finally {
			$storage->rmdir('0');
			$storage->getCache()->remove('0');
		}
	}
}
