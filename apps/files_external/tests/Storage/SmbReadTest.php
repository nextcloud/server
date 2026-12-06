<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Tests\Storage;

use Icewind\SMB\Exception\ForbiddenException;
use Icewind\SMB\Exception\NotFoundException;
use Icewind\SMB\IFileInfo;
use Icewind\SMB\IShare;
use OCA\Files_External\Lib\Storage\SMB;
use OCP\Files\Cache\ICache;
use Psr\Log\NullLogger;
use Test\TestCase;

class SmbReadTest extends TestCase {
	private function storage(IShare $share, bool $cached, bool $exists = false): SMB {
		$storage = $this->getMockBuilder(SMB::class)
			->disableOriginalConstructor()
			->onlyMethods(['file_exists', 'getCache', 'getId'])
			->getMock();
		$storage->expects($this->once())->method('file_exists')->with('Name')->willReturn($exists);
		$cache = $this->createMock(ICache::class);
		$cache->expects($this->once())->method('inCache')->with('Name')->willReturn($cached);
		$storage->method('getCache')->willReturn($cache);
		self::invokePrivate($storage, 'share', [$share]);
		self::invokePrivate($storage, 'root', ['/']);
		self::invokePrivate($storage, 'logger', [new NullLogger()]);
		return $storage;
	}

	public function testStaleCachedReadReportsConfirmedMissing(): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('stat')->with('/Name')->willThrowException(new NotFoundException('Name'));
		$this->expectException(\OCP\Files\NotFoundException::class);
		$this->storage($share, true)->fopen('Name', 'rb');
	}

	public function testExistingAliasIsNotReportedMissing(): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('stat')->with('/Name')->willReturn($this->createStub(IFileInfo::class));
		$this->assertFalse($this->storage($share, true)->fopen('Name', 'r'));
	}

	public function testFileRemovedAfterExistenceCheckIsReportedMissing(): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('read')->with('/Name')->willThrowException(new NotFoundException('Name'));
		$this->expectException(\OCP\Files\NotFoundException::class);
		$this->storage($share, true, true)->fopen('Name', 'rb');
	}

	public function testForbiddenStatIsNotReportedMissing(): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('stat')->with('/Name')->willThrowException(new ForbiddenException('Name'));
		$this->assertFalse($this->storage($share, true)->fopen('Name', 'r'));
	}

	public function testUncachedMissingFileKeepsStandardResponse(): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->never())->method('stat');
		$this->assertFalse($this->storage($share, false)->fopen('Name', 'r'));
	}
}
