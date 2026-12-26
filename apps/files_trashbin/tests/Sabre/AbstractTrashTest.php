<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Amir Zalaghi
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Tests\Sabre;

use OCA\Files_Trashbin\Sabre\TrashFile;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\Files\NotPermittedException;
use Sabre\DAV\Exception\Forbidden;
use Test\TestCase;

class AbstractTrashTest extends TestCase {
	public function testRestoreReportsForbiddenWhenBackendDeniesAccess(): void {
		$denied = new NotPermittedException();
		$manager = $this->createStub(ITrashManager::class);
		$manager->method('restoreItem')->willThrowException($denied);
		$file = new TrashFile($manager, $this->createStub(ITrashItem::class));

		try {
			$file->restore();
			$this->fail('A denied restore must not succeed');
		} catch (Forbidden $e) {
			$this->assertSame(403, $e->getHTTPCode());
			$this->assertSame($denied, $e->getPrevious());
		}
	}

	public function testRestorePropagatesOtherBackendErrors(): void {
		$manager = $this->createStub(ITrashManager::class);
		$manager->method('restoreItem')->willThrowException(new \RuntimeException());
		$file = new TrashFile($manager, $this->createStub(ITrashItem::class));

		$this->expectException(\RuntimeException::class);
		$file->restore();
	}
}
