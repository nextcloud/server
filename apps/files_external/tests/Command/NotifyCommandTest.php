<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Tests\Command;

use OCA\Files_External\Command\Notify;
use OCA\Files_External\Lib\Auth\Password\Password;
use OCA\Files_External\Lib\Backend\SMB;
use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\GlobalStoragesService;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;

class NotifyCommandTest extends CommandTestCase {
	private IDBConnection&MockObject $connection;
	private LoggerInterface&MockObject $logger;
	private IUserManager&MockObject $userManager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->connection = $this->createMock(IDBConnection::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userManager = $this->createMock(IUserManager::class);
	}

	private function getInstance(GlobalStoragesService $globalService): Notify {
		return new Notify($this->connection, $this->logger, $globalService, $this->userManager);
	}

	public function testNotifySmbWithoutCredentialsPrintsAuthRequired(): void {
		$l10n = $this->createMock(IL10N::class);
		$mount = new StorageConfig(1);
		$mount->setMountPoint('/smb');
		$mount->setAuthMechanism(new Password($l10n));
		$mount->setBackend(new SMB($l10n, new Password($l10n)));
		$mount->setBackendOptions([
			'host' => 'example.com',
			'share' => 'share',
		]);

		$instance = $this->getInstance($this->getGlobalStorageService([$mount]));
		$input = $this->getInput($instance, ['mount_id' => 1]);
		$output = new BufferedOutput();

		$result = $this->invokePrivate($instance, 'execute', [$input, $output]);

		$this->assertSame(Command::FAILURE, $result);
		$this->assertStringContainsString('Username and/or password required', $output->fetch());
	}
}
