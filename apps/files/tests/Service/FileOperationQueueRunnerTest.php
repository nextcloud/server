<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\Service\FileOperationExecutor;
use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\FileOperationQueueRunner;
use OCA\Files\Service\PublicFileOperationExecutor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class FileOperationQueueRunnerTest extends TestCase {
	private const CLAIM = [
		'id' => 'batch-id',
		'claim_token' => 'token',
		'owner' => 'alice',
		'operation' => 'move',
	];

	public function testContinuesAfterOneConflictAndRecordsEachResult(): void {
		$entries = [
			['ordinal' => 0, 'payload' => ['source' => 'files/alice/a.txt']],
			['ordinal' => 1, 'payload' => ['source' => 'files/alice/b.txt']],
		];
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('claim')->with('batch-id')->willReturn(self::CLAIM);
		$queue->expects($this->exactly(3))->method('claimEntry')->with('batch-id', 'token')
			->willReturnOnConsecutiveCalls(...[...$entries, null]);
		$records = [];
		$queue->expects($this->exactly(2))->method('finishEntry')->willReturnCallback(
			static function (...$args) use (&$records): bool {
				$records[] = $args;
				return true;
			},
		);
		$queue->expects($this->once())->method('release')->with('batch-id', 'token');
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->exactly(2))->method('execute')->willReturnCallback(
			static function ($uid, $operation, $entry): array {
				self::assertSame('alice', $uid);
				self::assertSame('move', $operation);
				return $entry['source'] === 'files/alice/a.txt'
					? ['status' => 'conflict', 'error' => 'destination_exists']
					: ['status' => 'succeeded'];
			},
		);

		(new FileOperationQueueRunner($queue, $executor, new NullLogger(), $this->createStub(PublicFileOperationExecutor::class)))->process('batch-id');

		self::assertSame([
			['batch-id', 'token', 0, 'conflict', 'destination_exists', null],
			['batch-id', 'token', 1, 'succeeded', null, null],
		], $records);
	}

	public function testUnexpectedFailureIsNeverAutomaticallyReplayed(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->method('claim')->willReturn(self::CLAIM);
		$queue->method('claimEntry')->willReturnOnConsecutiveCalls(['ordinal' => 0, 'payload' => []], null);
		$queue->expects($this->once())->method('finishEntry')->with('batch-id', 'token', 0, 'uncertain', 'result_unknown')->willReturn(true);
		$queue->expects($this->once())->method('release')->with('batch-id', 'token');
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->once())->method('execute')->willThrowException(new RuntimeException('Lost result'));

		(new FileOperationQueueRunner($queue, $executor, new NullLogger(), $this->createStub(PublicFileOperationExecutor::class)))->process();
	}

	public function testGuestOperationsUseTheScopedExecutor(): void {
		$binding = ['shareId' => 'ocinternal:123', 'seal' => 'proof', 'expiresAt' => 100];
		$entry = ['source' => 'a.txt', 'fileId' => 12];
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->method('claim')->willReturn(self::CLAIM + ['public_context' => json_encode($binding, JSON_THROW_ON_ERROR)]);
		$queue->method('claimEntry')->willReturnOnConsecutiveCalls(['ordinal' => 0, 'payload' => $entry], null);
		$queue->expects(self::once())->method('finishEntry')->with('batch-id', 'token', 0, 'succeeded', null)->willReturn(true);
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects(self::never())->method('execute');
		$public = $this->createMock(PublicFileOperationExecutor::class);
		$public->expects(self::once())->method('execute')->with($binding, 'move', $entry)->willReturn(['status' => 'succeeded']);

		(new FileOperationQueueRunner($queue, $executor, new NullLogger(), $public))->process();
	}

	public function testContendedBatchDoesNotInvokeTheExecutor(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('claim')->with('contended')->willReturn(null);
		$queue->expects($this->never())->method('claimEntry');
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->never())->method('execute');

		(new FileOperationQueueRunner($queue, $executor, new NullLogger(), $this->createStub(PublicFileOperationExecutor::class)))->process('contended');
	}
}
