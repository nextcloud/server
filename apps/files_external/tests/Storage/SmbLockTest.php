<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Tests\Storage;

use Icewind\SMB\Exception\FileInUseException;
use Icewind\SMB\IShare;
use OCA\Files_External\Lib\Storage\SMB;
use OCP\Cache\CappedMemoryCache;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class SmbLockTest extends TestCase {
	public static function lockedOperations(): array {
		return [
			['read', 'fopen', ['Source', 'rb']],
			['rename', 'rename', ['Source', 'Destination']],
			['del', 'unlink', ['Source']],
			['rmdir', 'rmdir', ['Source']],
		];
	}

	#[DataProvider('lockedOperations')]
	public function testBackendSharingViolationIsLocked(string $backendOperation, string $storageOperation, array $args): void {
		$share = $this->createMock(IShare::class);
		$error = new FileInUseException('Source');
		$share->expects($this->once())->method($backendOperation)->willThrowException($error);
		$storage = $this->getMockBuilder(SMB::class)
			->disableOriginalConstructor()
			->onlyMethods(['file_exists', 'is_dir', 'remove'])
			->getMock();
		$storage->method('file_exists')->willReturn(true);
		$storage->method('is_dir')->willReturn(false);
		$storage->expects($this->never())->method('remove');
		(new \ReflectionProperty(SMB::class, 'caseSensitive'))->setValue($storage, false);
		self::invokePrivate($storage, 'share', [$share]);
		self::invokePrivate($storage, 'root', ['/']);
		self::invokePrivate($storage, 'statCache', [new CappedMemoryCache()]);
		try {
			$storage->{$storageOperation}(...$args);
			$this->fail('The SMB operation did not report the external lock.');
		} catch (LockedException $exception) {
			$this->assertSame($error, $exception->getPrevious());
		}
	}
}
