<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Versions;

use OCA\DAV\Connector\Sabre\Exception\Forbidden;
use OCA\Files_Versions\Db\VersionEntity;
use OCA\Files_Versions\Db\VersionsMapper;
use OCA\Files_Versions\Sabre\Plugin;
use OCA\Files_Versions\Versions\LegacyVersionsBackend;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class LegacyVersionsBackendTest extends TestCase {
	private IRootFolder&MockObject $rootFolder;
	private IUserManager&MockObject $userManager;
	private VersionsMapper&MockObject $versionsMapper;
	private IMimeTypeLoader&MockObject $mimeTypeLoader;
	private IUserSession&MockObject $userSession;
	private LoggerInterface&MockObject $logger;
	private LegacyVersionsBackend $backend;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->versionsMapper = $this->createMock(VersionsMapper::class);
		$this->mimeTypeLoader = $this->createMock(IMimeTypeLoader::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->backend = new LegacyVersionsBackend(
			$this->rootFolder,
			$this->userManager,
			$this->versionsMapper,
			$this->mimeTypeLoader,
			$this->userSession,
			$this->logger,
		);
	}

	private function setupSharedFileScenario(
		int $filePermissions,
		int $parentPermissions,
		bool $fileVisibleToUser = true,
	): File&MockObject {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('owner');

		$recipient = $this->createMock(IUser::class);
		$recipient->method('getUID')->willReturn('recipient');
		$this->userSession->method('getUser')->willReturn($recipient);

		$parent = $this->createMock(Folder::class);
		$parent->method('getId')->willReturn(10);
		$parent->method('getOwner')->willReturn($owner);
		$parent->method('getPermissions')->willReturn($parentPermissions);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getOwner')->willReturn($owner);
		$file->method('getParent')->willReturn($parent);
		$file->method('getPermissions')->willReturn($filePermissions);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->willReturnMap([
			[42, $fileVisibleToUser ? [$file] : []],
			[10, [$parent]],
		]);

		$this->rootFolder->method('getUserFolder')->with('recipient')->willReturn($userFolder);

		return $file;
	}

	public function testSetAuthorMetadataAllowedOnReadCreateShare(): void {
		$file = $this->setupSharedFileScenario(
			Constants::PERMISSION_READ,
			Constants::PERMISSION_READ | Constants::PERMISSION_CREATE,
		);

		$versionEntity = new VersionEntity();
		$this->versionsMapper->expects($this->once())
			->method('findVersionForFileId')
			->with(42, 1700000000)
			->willReturn($versionEntity);
		$this->versionsMapper->expects($this->once())
			->method('update')
			->with($versionEntity);

		$this->backend->setMetadataValue($file, 1700000000, Plugin::AUTHOR, 'recipient');

		$this->assertSame('recipient', $versionEntity->getMetadataValue(Plugin::AUTHOR));
	}

	public function testSetAuthorMetadataAllowedOnCreateOnlyShareWhenFileNotReadable(): void {
		$file = $this->setupSharedFileScenario(
			0,
			Constants::PERMISSION_CREATE,
			false,
		);

		$versionEntity = new VersionEntity();
		$this->versionsMapper->expects($this->once())
			->method('findVersionForFileId')
			->with(42, 1700000000)
			->willReturn($versionEntity);
		$this->versionsMapper->expects($this->once())
			->method('update')
			->with($versionEntity);

		$this->backend->setMetadataValue($file, 1700000000, Plugin::AUTHOR, 'recipient');

		$this->assertSame('recipient', $versionEntity->getMetadataValue(Plugin::AUTHOR));
	}

	public function testSetLabelMetadataForbiddenOnReadCreateShare(): void {
		$file = $this->setupSharedFileScenario(
			Constants::PERMISSION_READ,
			Constants::PERMISSION_READ | Constants::PERMISSION_CREATE,
		);

		$this->versionsMapper->expects($this->never())->method('update');

		$this->expectException(Forbidden::class);
		$this->backend->setMetadataValue($file, 1700000000, Plugin::LABEL, 'v1');
	}

	public function testSetAuthorMetadataForbiddenOnReadOnlyShare(): void {
		$file = $this->setupSharedFileScenario(
			Constants::PERMISSION_READ,
			Constants::PERMISSION_READ,
		);

		$this->versionsMapper->expects($this->never())->method('update');

		$this->expectException(Forbidden::class);
		$this->backend->setMetadataValue($file, 1700000000, Plugin::AUTHOR, 'recipient');
	}

	public function testSetLabelMetadataThrowsNotFoundWhenFileNotAccessible(): void {
		$file = $this->setupSharedFileScenario(
			0,
			Constants::PERMISSION_CREATE,
			false,
		);

		$this->versionsMapper->expects($this->never())->method('update');

		$this->expectException(NotFoundException::class);
		$this->backend->setMetadataValue($file, 1700000000, Plugin::LABEL, 'v1');
	}
}
