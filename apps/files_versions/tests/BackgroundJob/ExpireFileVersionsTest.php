<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\BackgroundJob;

use OCA\Files_Versions\BackgroundJob\ExpireFileVersions;
use OCA\Files_Versions\Service\ExpireVersionsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\StorageNotAvailableException;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ExpireFileVersionsTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private ExpireVersionsService&MockObject $expireVersionsService;
	private LoggerInterface&MockObject $logger;
	private ExpireFileVersions $job;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->expireVersionsService = $this->createMock(ExpireVersionsService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->job = new ExpireFileVersions(
			$this->createMock(ITimeFactory::class),
			$this->userManager,
			$this->expireVersionsService,
			$this->logger,
		);
	}

	public function testExpiresTheVersionsOfTheFile(): void {
		$this->userManager->method('userExists')->with('alice')->willReturn(true);
		$this->expireVersionsService->expects($this->once())
			->method('expire')
			->with('/folder/file.txt', 'alice');

		self::invokePrivate($this->job, 'run', [['uid' => 'alice', 'path' => '/folder/file.txt']]);
	}

	public function testSkipsDeletedUsers(): void {
		$this->userManager->method('userExists')->with('alice')->willReturn(false);
		$this->expireVersionsService->expects($this->never())->method('expire');

		self::invokePrivate($this->job, 'run', [['uid' => 'alice', 'path' => '/folder/file.txt']]);
	}

	public function testLogsUnavailableStorages(): void {
		$this->userManager->method('userExists')->willReturn(true);
		$this->expireVersionsService->method('expire')
			->willThrowException(new StorageNotAvailableException('no credentials'));
		$this->logger->expects($this->once())
			->method('warning')
			->with('no credentials', $this->callback(fn (array $context): bool => $context['uid'] === 'alice' && $context['path'] === '/file.txt'));

		self::invokePrivate($this->job, 'run', [['uid' => 'alice', 'path' => '/file.txt']]);
	}
}
