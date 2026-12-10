<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Controller;

use Icewind\Streams\CallbackWrapper;
use OC\Core\Controller\TaskProcessingApiController;
use OCP\AppFramework\Http\StreamResponse;
use OCP\Files\File;
use OCP\Files\IAppData;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TaskProcessingApiControllerTest extends TestCase {
	private const TASK_ID = 42;
	private const FILE_ID = 1337;

	private IManager&MockObject $taskProcessingManager;
	private IRootFolder&MockObject $rootFolder;
	private IMimeTypeDetector&MockObject $mimeTypeDetector;
	private TaskProcessingApiController $controller;

	/** Number of streams returned by File::fopen() that have been closed */
	private int $closedStreams = 0;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->mimeTypeDetector = $this->createMock(IMimeTypeDetector::class);
		$this->mimeTypeDetector->method('getSecureMimeType')
			->willReturnArgument(0);

		$task = new Task('core:audio2text', [], 'test', null);
		$this->taskProcessingManager->method('getUserTask')
			->with(self::TASK_ID, 'user')
			->willReturn($task);
		$this->taskProcessingManager->method('extractFileIdsFromTask')
			->with($task)
			->willReturn([self::FILE_ID]);

		$this->controller = new TaskProcessingApiController(
			'core',
			$this->createMock(IRequest::class),
			$this->taskProcessingManager,
			$this->createMock(IL10N::class),
			'user',
			$this->rootFolder,
			$this->createMock(IAppData::class),
			$this->mimeTypeDetector,
		);
	}

	/**
	 * Mock a file whose fopen() returns a stream wrapped in a user-space
	 * CallbackWrapper, like View does when file locking is enabled
	 */
	private function mockFile(string $content, string $mimeType): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('file');
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('fopen')
			->with('rb')
			->willReturnCallback(function () use ($content) {
				$source = fopen('php://memory', 'r+');
				fwrite($source, $content);
				rewind($source);
				return CallbackWrapper::wrap($source, null, null, function (): void {
					$this->closedStreams++;
				});
			});

		$this->rootFolder->method('getFirstNodeById')
			->with(self::FILE_ID)
			->willReturn($file);
	}

	private function getContentType(StreamResponse $response): string {
		return $response->getHeaders()['Content-Type'];
	}

	public function testDetectsMimeTypeFromWrappedStream(): void {
		$content = "\x89PNG\r\n\x1a\n" . str_repeat("\0", 16);
		$this->mockFile($content, 'application/octet-stream');

		$this->mimeTypeDetector->expects($this->once())
			->method('detectString')
			->with($content)
			->willReturn('image/png');

		$response = $this->controller->getFileContents(self::TASK_ID, self::FILE_ID);

		$this->assertInstanceOf(StreamResponse::class, $response);
		$this->assertSame('image/png', $this->getContentType($response));
		// The stream opened for the detection is closed right away, the one
		// served in the response is still open
		$this->assertSame(1, $this->closedStreams);
	}

	public function testOnlyReadsTheBeginningOfTheFile(): void {
		$this->mockFile(str_repeat('a', 20000), 'text/plain');

		$this->mimeTypeDetector->expects($this->once())
			->method('detectString')
			->with($this->callback(fn (string $head): bool => strlen($head) === 8192))
			->willReturn('text/plain');

		$response = $this->controller->getFileContents(self::TASK_ID, self::FILE_ID);

		$this->assertSame('text/plain', $this->getContentType($response));
	}

	public function testFallsBackToNodeMimeTypeWhenDetectionFails(): void {
		$this->mockFile('some opaque bytes', 'audio/ogg');

		$this->mimeTypeDetector->expects($this->once())
			->method('detectString')
			->willReturn('application/octet-stream');

		$response = $this->controller->getFileContents(self::TASK_ID, self::FILE_ID);

		$this->assertSame('audio/ogg', $this->getContentType($response));
		$this->assertSame(1, $this->closedStreams);
	}

	public function testEmptyFileUsesNodeMimeType(): void {
		$this->mockFile('', 'audio/wav');

		$this->mimeTypeDetector->expects($this->never())
			->method('detectString');

		$response = $this->controller->getFileContents(self::TASK_ID, self::FILE_ID);

		$this->assertSame('audio/wav', $this->getContentType($response));
		$this->assertSame(1, $this->closedStreams);
	}
}
