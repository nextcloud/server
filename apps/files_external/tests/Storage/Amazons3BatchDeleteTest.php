<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Tests\Storage;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use OCA\Files_External\Lib\Storage\AmazonS3;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Tests the handling of per-key errors in a DeleteObjects response, without a live S3 backend.
 */
#[\PHPUnit\Framework\Attributes\Group('S3')]
class Amazons3BatchDeleteTest extends TestCase {
	private MockHandler $handler;
	/** @var list<string> */
	private array $commands = [];
	private LoggerInterface&MockObject $logger;
	private AmazonS3&MockObject $storage;

	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->overwriteService(LoggerInterface::class, $this->logger);

		$this->handler = new MockHandler([], function (): void {
		}, function (): void {
		});
		$client = new S3Client([
			'region' => 'us-east-1',
			'version' => 'latest',
			'credentials' => false,
			'handler' => function (CommandInterface $command, $request) {
				$this->commands[] = $command->getName();
				return ($this->handler)($command, $request);
			},
		]);

		$this->storage = $this->getMockBuilder(AmazonS3::class)
			->setConstructorArgs([['bucket' => 'test-bucket']])
			->onlyMethods(['getConnection', 'file_exists'])
			->getMock();
		$this->storage->method('getConnection')->willReturn($client);
		$this->storage->method('file_exists')->willReturn(true);
	}

	protected function tearDown(): void {
		$this->restoreService(LoggerInterface::class);
		parent::tearDown();
	}

	private function listing(): Result {
		return new Result([
			'IsTruncated' => false,
			'Contents' => [
				['Key' => 'folder/a.txt'],
				['Key' => 'folder/b.txt'],
			],
		]);
	}

	public function testRmdirFailsWhenStorageRefusesAKey(): void {
		$this->handler->append(
			$this->listing(),
			new Result([
				'Errors' => [
					['Key' => 'folder/b.txt', 'Code' => 'AccessDenied', 'Message' => 'Access Denied'],
				],
			]),
		);

		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('folder/b.txt'));

		$this->assertFalse($this->storage->rmdir('folder'));
		// the folder marker is kept when its contents could not be deleted
		$this->assertSame(['ListObjectsV2', 'DeleteObjects'], $this->commands);
	}

	public function testRmdirSucceedsWithoutErrors(): void {
		$this->handler->append(
			$this->listing(),
			new Result([]),
			new Result([]),
		);

		$this->logger->expects($this->never())->method('error');

		$this->assertTrue($this->storage->rmdir('folder'));
		$this->assertSame(['ListObjectsV2', 'DeleteObjects', 'DeleteObject'], $this->commands);
	}
}
