<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Sabre;

use OCA\Files_Versions\Sabre\VersionFile;
use OCA\Files_Versions\Versions\IVersion;
use OCA\Files_Versions\Versions\IVersionManager;
use OCP\Files\NotEnoughSpaceException;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Exception;
use Sabre\DAV\Exception\InsufficientStorage;
use Test\TestCase;

class VersionFileTest extends TestCase {
	private IVersion&MockObject $version;
	private IVersionManager&MockObject $versionManager;
	private VersionFile $versionFile;

	protected function setUp(): void {
		parent::setUp();

		$this->version = $this->createMock(IVersion::class);
		$this->versionManager = $this->createMock(IVersionManager::class);
		$this->versionFile = new VersionFile($this->version, $this->versionManager);
	}

	public function testRollBack(): void {
		$this->versionManager->expects($this->once())
			->method('rollback')
			->with($this->version)
			->willReturn(true);

		$this->versionFile->rollBack();
	}

	public function testRollBackWithoutResult(): void {
		$this->versionManager->method('rollback')
			->willReturn(null);

		$this->versionFile->rollBack();
		$this->addToAssertionCount(1);
	}

	public function testRollBackFailed(): void {
		$this->versionManager->method('rollback')
			->willReturn(false);

		$this->expectException(Exception::class);
		$this->versionFile->rollBack();
	}

	public function testRollBackNotEnoughSpace(): void {
		$this->versionManager->method('rollback')
			->willThrowException(new NotEnoughSpaceException());

		$this->expectException(InsufficientStorage::class);
		$this->versionFile->rollBack();
	}
}
