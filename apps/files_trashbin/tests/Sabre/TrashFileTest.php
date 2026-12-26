<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Tests\Sabre;

use OCA\Files_Trashbin\Sabre\TrashFile;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\Files\NotFoundException;
use Sabre\DAV\Exception\NotFound;
use Test\TestCase;

class TrashFileTest extends TestCase {
	public function testRestoreMissingItemIsNotFound(): void {
		$item = $this->createMock(ITrashItem::class);
		$trashManager = $this->createMock(ITrashManager::class);
		$trashManager->method('restoreItem')
			->with($item)
			->willThrowException(new NotFoundException('gone'));

		$this->expectException(NotFound::class);
		(new TrashFile($trashManager, $item))->restore();
	}
}
