<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Tests\Storage;

use OCA\Files_External\Lib\Storage\SFTP;
use phpseclib3\Net\SFTP as SFTPClient;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class SFTPPublishTest extends TestCase {
	private SFTPClient&MockObject $client;
	private SFTP $storage;

	protected function setUp(): void {
		parent::setUp();
		// phpseclib defines the SFTP type constants on the first construction.
		new SFTPClient('localhost');
		$this->client = $this->createMock(SFTPClient::class);
		$this->storage = $this->getMockBuilder(SFTP::class)
			->setConstructorArgs([['host' => 'localhost', 'user' => 'test', 'password' => 'test', 'root' => '/files']])
			->onlyMethods(['getConnection'])->getMock();
		$this->storage->expects(self::atLeastOnce())->method('getConnection')->willReturn($this->client);
	}

	public function testShortReadDoesNotPublishPartialCopy(): void {
		$this->client->method('mkdir')->willReturn(true);
		$this->client->method('lstat')->willReturn(['type' => NET_SFTP_TYPE_REGULAR, 'size' => 17]);
		$this->client->method('get')->willReturn('partial');
		$this->client->expects(self::never())->method('put');
		$this->client->expects(self::never())->method('rename');
		$this->client->expects(self::never())->method('posix_rename');
		$this->client->expects(self::once())->method('delete')->with(self::stringStartsWith('/files/.nc-fileop-'))->willReturn(true);
		self::assertFalse($this->storage->copy('source', 'existing'));
	}

	public function testAtomicRenameFailureLeavesBothFilesAlone(): void {
		$this->client->method('lstat')->willReturn(['type' => NET_SFTP_TYPE_REGULAR]);
		$this->client->method('getSupportedExtensions')->willReturn(['posix-rename@openssh.com' => '1']);
		$this->client->expects(self::once())->method('posix_rename')->with('/files/source', '/files/existing')->willReturn(false);
		$this->client->expects(self::never())->method('delete');
		$this->client->expects(self::never())->method('rename');
		self::assertFalse($this->storage->rename('source', 'existing'));
	}

	public function testFolderRollbackUsesOnlyAnEmptyDestination(): void {
		$target = '/files/existing';
		$backup = null;
		$targetPresent = true;
		$restored = false;
		$this->client->method('getSupportedExtensions')->willReturn([]);
		$this->client->method('mkdir')->willReturn(true);
		$this->client->method('lstat')->willReturnCallback(static function ($path) use ($target, &$targetPresent) {
			return $path === $target && !$targetPresent ? false : ['type' => NET_SFTP_TYPE_DIRECTORY];
		});
		$this->client->method('rename')->willReturnCallback(static function ($from, $to) use ($target, &$targetPresent, &$backup, &$restored) {
			if ($from === $target) {
				$backup = $to;
				$targetPresent = false;
				return true;
			}
			if ($from === $backup && !$targetPresent && $to === $target) {
				$restored = $targetPresent = true;
				return true;
			}
			// Publish failed after successfully moving the old destination aside.
			return false;
		});
		$this->client->expects(self::never())->method('delete');
		$this->client->expects(self::once())->method('rmdir')->willReturn(true);
		self::assertFalse($this->storage->rename('source', 'existing'));
		self::assertTrue($restored);
	}

	public function testOverlappingPathsLeaveStorageUntouched(): void {
		$this->client->expects(self::never())->method('mkdir');
		$this->client->expects(self::never())->method('rename');
		self::assertFalse($this->storage->copy('tree', 'tree/inside'));
		self::assertFalse($this->storage->rename('tree/inside', 'tree'));
	}
}
