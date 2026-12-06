<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Tests\Storage;

use Icewind\SMB\Exception\AlreadyExistsException;
use Icewind\SMB\Exception\ConnectException;
use Icewind\SMB\Exception\InvalidArgumentException;
use Icewind\SMB\IFileInfo;
use Icewind\SMB\IShare;
use OCA\Files_External\Lib\Storage\SMB;
use OCP\Cache\CappedMemoryCache;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Test\TestCase;

class SmbRenameTest extends TestCase {
	private function storage(IShare $share, bool $caseSensitive): SMB {
		$storage = $this->getMockBuilder(SMB::class)
			->disableOriginalConstructor()
			->onlyMethods(['remove'])
			->getMock();
		$storage->expects($this->never())->method('remove');
		(new \ReflectionProperty(SMB::class, 'caseSensitive'))->setValue($storage, $caseSensitive);
		self::invokePrivate($storage, 'share', [$share]);
		self::invokePrivate($storage, 'root', ['/']);
		self::invokePrivate($storage, 'logger', [new NullLogger()]);
		self::invokePrivate($storage, 'statCache', [new CappedMemoryCache()]);
		return $storage;
	}

	public function testCaseOnlyRenameUsesOneRename(): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('dir')->willReturn([]);
		$share->expects($this->once())->method('rename')->with('/Name', '/name')->willReturn(true);
		$this->assertTrue($this->storage($share, false)->rename('Name', 'name'));
	}

	public function testExistingExactSpellingIsPreserved(): void {
		$share = $this->createMock(IShare::class);
		$sibling = $this->createStub(IFileInfo::class);
		$sibling->method('getName')->willReturn('name');
		$share->expects($this->once())->method('dir')->willReturn([$sibling]);
		$share->expects($this->never())->method('rename');
		$this->assertFalse($this->storage($share, false)->rename('Name', 'name'));
	}

	public function testRejectedCaseOnlyRenameDoesNotUnlinkEitherName(): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('rename')->willThrowException(new AlreadyExistsException('name'));
		$this->assertFalse($this->storage($share, true)->rename('Name', 'name'));
	}

	public static function ambiguousRenames(): array {
		return [
			'Greek final sigma alias' => ['σ', 'ς', new AlreadyExistsException('ς')],
			'alias of parent' => ['PARENT/σ', 'parent/ς', new InvalidArgumentException('parent/ς')],
			'server rejected replacement of a different name' => ['source', 'target', new AlreadyExistsException('target')],
			'server rejected arguments' => ['source', 'target', new InvalidArgumentException('target')],
			'transport lost the response' => ['source', 'target', new ConnectException('disconnected')],
		];
	}

	#[DataProvider('ambiguousRenames')]
	public function testFailedRenameNeverDeletesOrRetries(string $source, string $target, \Exception $failure): void {
		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('rename')->willThrowException($failure);
		$this->assertFalse($this->storage($share, true)->rename($source, $target));
	}
}
