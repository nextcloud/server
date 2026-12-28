<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Trashbin\Tests\Trash;

use OCA\Files_Trashbin\Db\TrashMetadataMapper;
use OCA\Files_Trashbin\Trash\TrashListing;
use OCP\Federation\ICloudIdManager;
use OCP\Files\FileInfo;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\IUserManager;

class TrashListingTest extends \Test\TestCase {
	private function makeFileInfo(int $mtime): FileInfo {
		$file = $this->createStub(FileInfo::class);
		$file->method('getMtime')->willReturn($mtime);
		return $file;
	}

	public function testSortOldestFirstPreservesOrderForEqualTimestamps(): void {
		$listing = new TrashListing(
			$this->createStub(IRootFolder::class),
			$this->createStub(TrashMetadataMapper::class),
			$this->createStub(IMimeTypeDetector::class),
			$this->createStub(IUserManager::class),
			$this->createStub(ICloudIdManager::class),
		);
		$firstTie = $this->makeFileInfo(100);
		$secondTie = $this->makeFileInfo(100);
		$newest = $this->makeFileInfo(200);
		$oldest = $this->makeFileInfo(50);
		$this->assertSame(
			[$oldest, $firstTie, $secondTie, $newest],
			$listing->sortOldestFirst([$firstTie, $secondTie, $newest, $oldest]),
		);
	}
}
