<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\FilesMetadata;

use OC\Core\Command\FilesMetadata\Get;
use OC\FilesMetadata\Model\FilesMetadata;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class GetTest extends TestCase {
	private IRootFolder&MockObject $rootFolder;
	private IFilesMetadataManager&MockObject $metadataManager;
	private CommandTester $commandTester;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->metadataManager = $this->createMock(IFilesMetadataManager::class);
		$this->commandTester = new CommandTester(new Get($this->rootFolder, $this->metadataManager));
	}

	private function mockUserFolder(?File $node): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($node);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);
	}

	public function testGetWithoutUserId(): void {
		$metadata = new FilesMetadata(42);
		$metadata->setString('camera', 'from file id');
		$this->metadataManager->method('getMetadata')->with(42)->willReturn($metadata);

		$this->assertSame(0, $this->commandTester->execute(['fileId' => '42', '--as-array' => true]));
		$this->assertSame(['camera' => 'from file id'], json_decode($this->commandTester->getDisplay(), true));
	}

	public static function dataGetWithUserId(): array {
		return [
			'stored' => [[], 'stored'],
			'refreshed' => [['--refresh' => true], 'refreshed'],
		];
	}

	#[DataProvider('dataGetWithUserId')]
	public function testGetWithUserId(array $options, string $expected): void {
		$node = $this->createMock(File::class);
		$this->mockUserFolder($node);
		$stored = new FilesMetadata(42);
		$stored->setString('camera', 'stored');
		$this->metadataManager->method('getMetadataForNode')->with($node)->willReturn($stored);
		$refreshed = new FilesMetadata(42);
		$refreshed->setString('camera', 'refreshed');
		$this->metadataManager->method('refreshMetadata')->with($node)->willReturn($refreshed);

		$this->assertSame(0, $this->commandTester->execute(['fileId' => '42', 'userId' => 'alice', '--as-array' => true, ...$options]));
		$this->assertSame(['camera' => $expected], json_decode($this->commandTester->getDisplay(), true));
	}

	#[TestWith([[]], 'stored')]
	#[TestWith([['--refresh' => true]], 'refreshed')]
	public function testFileNotFoundForUser(array $options): void {
		$this->mockUserFolder(null);

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('File 42 not found for user alice');

		$this->commandTester->execute(['fileId' => '42', 'userId' => 'alice', ...$options]);
	}

	public function testRefreshWithoutUserIdKeepsMetadata(): void {
		$this->metadataManager->expects($this->never())->method('deleteMetadata');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('The user id is required to refresh metadata');

		$this->commandTester->execute(['fileId' => '42', '--reset' => true, '--refresh' => true]);
	}
}
