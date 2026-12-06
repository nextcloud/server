<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\BackgroundJob\FileOperationWakeJob;
use OCA\Files\Controller\FileOperationBatchController;
use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\FileOperationExecutor;
use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\FileOperationRequiresClientSession;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lockdown\ILockdownManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class FileOperationBatchControllerTest extends TestCase {
	private const SOURCE = 'files/owner/a.txt';

	private function controller(
		FileOperationQueue $queue,
		FileOperationExecutor $executor,
		IJobList $jobs,
		bool $enabled,
		bool $filesystemAllowed = true,
		?IRequest $request = null,
	): FileOperationBatchController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('owner');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$settings = $this->createStub(FileOperationExecutionSettings::class);
		$settings->method('isServerMode')->willReturn($enabled);
		$lockdown = $this->createStub(ILockdownManager::class);
		$lockdown->method('canAccessFilesystem')->willReturn($filesystemAllowed);
		return new FileOperationBatchController('files', $request ?? $this->createStub(IRequest::class), $session, $settings, $queue, $jobs, $executor, $lockdown, new NullLogger());
	}

	public function testSessionReceiptIsPrivateAndCannotBeUsedWithAForgedCommand(): void {
		$source = ['source' => self::SOURCE, 'fileId' => 42];
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects(self::once())->method('validate')->with('owner', 'delete', $source, true)->willReturn($source);
		$executor->expects(self::once())->method('execute')->with('owner', 'delete', $source, true)->willReturn([
			'status' => 'succeeded', 'reverse' => ['operation' => 'restore', 'entry' => $source],
		]);
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::never())->method('enqueue');
		$controller = $this->controller($queue, $executor, $this->createStub(IJobList::class), false);
		$receipt = $controller->executeInSession('delete', $source)->getData()['receipt'];
		self::assertStringNotContainsString(self::SOURCE, $receipt);
		self::assertSame(409, $controller->executeInSession('delete', $source, $receipt)->getStatus());
		self::assertSame(409, $controller->executeInSession(receipt: strrev($receipt))->getStatus());
		self::assertSame(400, $controller->executeInSession('restore', $source)->getStatus());
	}

	public function testCompactClientCanRecoverAnExistingReceiptAndDiscoverSupportBeforeSending(): void {
		$uuid = '12345678-1234-1234-1234-123456789abc';
		$id = str_repeat('b', 32);
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::exactly(2))->method('findRequest')->with('owner', $uuid)->willReturn(null, ['id' => $id]);
		$queue->method('get')->willReturn(['id' => $id]);
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturnMap([['X-NC-Operation-History', ''], ['X-NC-Operation-Queue', '1'], ['X-NC-Operation-Client', 'android']]);
		$controller = $this->controller($queue, $this->createStub(FileOperationExecutor::class), $this->createStub(IJobList::class), false, request: $request);
		foreach ([404, 200] as $status) {
			$response = $controller->showClientRequest($uuid);
			self::assertSame($status, $response->getStatus());
			self::assertSame('compact-v1', $response->getHeaders()['X-NC-Operation-Receipt']);
		}
		$restricted = $this->controller($queue, $this->createStub(FileOperationExecutor::class), $this->createStub(IJobList::class), true, false, $request);
		self::assertArrayNotHasKey('X-NC-Operation-Receipt', $restricted->showClientRequest($uuid)->getHeaders());
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('receiptHeaders')]
	public function testOnlyAnOptedInClientSubmitsACompactReceipt(string $version, string $client, bool $compact): void {
		$uuid = '12345678-1234-1234-1234-123456789abc';
		$entries = [['source' => 'trashbin/owner/trash/file.d1']];
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::once())->method('enqueue')->with('owner', $uuid, 'delete', self::isString(), $entries, null, $compact)->willReturn(str_repeat('b', 32));
		$queue->method('get')->willReturn(['status' => 'completed']);
		$executor = $this->createStub(FileOperationExecutor::class);
		$executor->method('validate')->willReturnArgument(2);
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturnMap([['X-NC-Operation-History', ''], ['X-NC-Operation-Queue', $version], ['X-NC-Operation-Client', $client]]);
		self::assertSame(202, $this->controller($queue, $executor, $this->createStub(IJobList::class), true, request: $request)->submit($uuid, 'delete', $entries)->getStatus());
	}

	public static function receiptHeaders(): array {
		return [['1', 'android', true], ['', 'android', false], ['1', '', false], ['2', 'android', false]];
	}

	public function testClientReceiptUsesPrivateOwnerAndUuid(): void {
		$request = 'a0f12345-1234-1234-1234-123456789abc';
		$batch = str_repeat('a', 32);
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::once())->method('findRequest')->with('owner', $request)->willReturn(['id' => $batch]);
		$queue->expects(self::once())->method('get')->with('owner', $batch)->willReturn(['id' => $batch]);
		$controller = $this->controller($queue, $this->createStub(FileOperationExecutor::class), $this->createStub(IJobList::class), false);
		self::assertSame(404, $controller->showClientRequest('dav:' . $request)->getStatus());
		self::assertSame(['id' => $batch], $controller->showClientRequest($request)->getData());
	}

	public function testClientModeRejectsBeforeEnqueue(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('findRequest')->with('owner', 'request-1')->willReturn(null);
		$queue->expects($this->never())->method('enqueue');
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->never())->method('validate');
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->never())->method('add');

		$response = $this->controller($queue, $executor, $jobs, false)->submit('request-1', 'delete', [['source' => self::SOURCE]]);

		self::assertSame(409, $response->getStatus());
		self::assertSame('client_mode', $response->getData()['code']);
	}

	public function testReportsAllSessionOnlyOrdinalsBeforeEnqueue(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->method('findRequest')->willReturn(null);
		$queue->expects($this->never())->method('enqueue');
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->exactly(3))->method('validate')->willReturnCallback(
			static fn (string $owner, string $operation, array $entry) => $entry['source'] === self::SOURCE
				? $entry
				: throw new FileOperationRequiresClientSession(),
		);
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->never())->method('add');

		$response = $this->controller($queue, $executor, $jobs, true)->submit('request-1', 'delete', [
			['source' => self::SOURCE],
			['source' => 'files/owner/session-mount/b.txt'],
			['source' => 'files/owner/session-mount/c.txt'],
		]);

		self::assertSame(409, $response->getStatus());
		self::assertSame(['code' => 'requires_client_session', 'ordinal' => 1, 'ordinals' => [1, 2]], $response->getData());
	}

	public function testReplayStillReturnsAcceptedOperationWhenModeChanges(): void {
		$entries = [['source' => self::SOURCE]];
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->method('findRequest')->willReturn([
			'id' => 'abc',
			'payload_hash' => hash('sha256', json_encode(['delete', $entries], JSON_THROW_ON_ERROR)),
		]);
		$queue->expects($this->once())->method('get')->with('owner', 'abc')->willReturn(['id' => 'abc', 'status' => 'queued']);
		$queue->expects($this->never())->method('enqueue');
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->never())->method('validate');

		$response = $this->controller($queue, $executor, $this->createStub(IJobList::class), false)->submit('request-1', 'delete', $entries);

		self::assertSame(202, $response->getStatus());
		self::assertSame('abc', $response->getData()['id']);
	}

	public function testEnqueueSavesNormalizedResourceBeforeSendingWakeSignal(): void {
		$entries = [['source' => self::SOURCE]];
		$normalized = ['source' => self::SOURCE, 'fileId' => 45];
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->method('findRequest')->willReturn(null);
		$queue->expects($this->once())->method('enqueue')->with('owner', 'request-2', 'delete', self::isString(), [$normalized])
			->willReturn('def');
		$queue->expects($this->once())->method('get')->with('owner', 'def')->willReturn(['id' => 'def']);
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->once())->method('add')->with(FileOperationWakeJob::class, ['id' => 'def']);
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->once())->method('validate')->with('owner', 'delete', $entries[0])->willReturn($normalized);

		$response = $this->controller($queue, $executor, $jobs, true)->submit('request-2', 'delete', $entries);

		self::assertSame(202, $response->getStatus());
		self::assertSame('def', $response->getData()['id']);
	}

	public function testLimitedTokensCannotReadOrSubmitFileOperations(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->never())->method('get');
		$queue->expects($this->never())->method('listRecent');
		$queue->expects($this->never())->method('findRequest');
		$controller = $this->controller($queue, $this->createStub(FileOperationExecutor::class), $this->createStub(IJobList::class), true, false);

		self::assertSame(403, $controller->list()->getStatus());
		self::assertSame(403, $controller->show(str_repeat('a', 32))->getStatus());
		self::assertSame(403, $controller->submit('request-1', 'delete', [['source' => self::SOURCE]])->getStatus());
	}

	public function testReadIsScopedToAuthenticatedUser(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('get')->with('owner', str_repeat('a', 32))->willReturn(null);

		$response = $this->controller($queue, $this->createStub(FileOperationExecutor::class), $this->createStub(IJobList::class), true)
			->show(str_repeat('a', 32));

		self::assertSame(404, $response->getStatus());
	}
}
