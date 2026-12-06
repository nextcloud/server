<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Listener;

use OCA\Files_Versions\Listener\VersionStorageMoveListener;
use OCA\Files_Versions\Versions\IVersionBackend;
use OCA\Files_Versions\Versions\IVersionManager;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\File;
use OCP\Files\IStorage;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class VersionStorageMoveListenerTest extends TestCase {
	private IVersionManager&MockObject $versionManager;
	private IUserSession&MockObject $userSession;
	private LoggerInterface&MockObject $logger;
	private VersionStorageMoveListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->versionManager = $this->createMock(IVersionManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->listener = new VersionStorageMoveListener(
			$this->versionManager,
			$this->userSession,
			$this->logger,
		);
	}

	public function testHandleLogsWarningWhenTargetNotInMovedNodes(): void {
		$user = $this->createMock(IUser::class);

		$sourceStorage = $this->createMock(IStorage::class);
		$targetStorage = $this->createMock(IStorage::class);

		$sourceBackend = $this->createMock(IVersionBackend::class);
		$targetBackend = $this->createMock(IVersionBackend::class);

		$this->versionManager->method('getBackendForStorage')
			->willReturnMap([
				[$sourceStorage, $sourceBackend],
				[$targetStorage, $targetBackend],
			]);

		$this->userSession->method('getUser')->willReturn($user);

		$source = $this->createMock(File::class);
		$source->method('getId')->willReturn(1);
		$source->method('getStorage')->willReturn($sourceStorage);

		$target = $this->createMock(File::class);
		$target->method('getId')->willReturn(2);
		$target->method('getStorage')->willReturn($targetStorage);
		$target->method('getPath')->willReturn('/target.txt');

		$event = new NodeRenamedEvent($source, $target);

		$this->logger->expects($this->once())
			->method('warning')
			->with(
				'Failed to retrieve source file during version move/copy.',
				$this->anything(),
			);

		$this->listener->handle($event);
	}
}
