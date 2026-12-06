<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\BackgroundJob\FileOperationWakeJob;
use OCA\Files\Controller\FileOperationTrashController;
use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\FileOperationExecutor;
use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\FileOperationRequiresClientSession;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Trashbin\Trash\LegacyTrashBackend;
use OCA\Files_Trashbin\Trash\TrashItem;
use OCA\Files_Trashbin\Trashbin;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\Files\FileInfo;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lockdown\ILockdownManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class FileOperationTrashControllerTest extends TestCase {
	private const SOURCE = 'trashbin/owner/trash/caf%C3%A9%20%231%25.txt.d1234567890';

	public function testSnapshotsAllRootItemsInOneBatchWithoutTheClientEntryLimit(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('enqueue')->with('owner', 'trash-1', 'delete', self::isString(), self::callback(
			static fn (array $entries): bool => count($entries) === 501
				&& $entries[0] === ['source' => self::SOURCE, 'fileId' => 45, 'trashRecordId' => 145]
				&& $entries[500] === ['source' => 'trashbin/owner/trash/item-500.d1234567890', 'fileId' => 545, 'trashRecordId' => 645],
		))->willReturn('batch-1');
		$queue->expects($this->once())->method('get')->with('owner', 'batch-1')->willReturn(['id' => 'batch-1', 'total' => 501]);
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->exactly(501))->method('validate')->willReturnArgument(2);
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->once())->method('add')->with(FileOperationWakeJob::class, ['id' => 'batch-1']);

		$items = [$this->trashItem('café #1%.txt', 45), $this->trashItem('descendant.txt', 99, false)];
		for ($i = 1; $i <= 500; $i++) {
			$items[] = $this->trashItem("item-$i", 45 + $i);
		}
		$trash = $this->createMock(ITrashManager::class);
		$trash->expects($this->once())->method('listTrashRoot')->with(self::callback(static fn (IUser $user): bool => $user->getUID() === 'owner'))->willReturn($items);
		$trash->expects($this->never())->method('removeItem');

		$response = $this->controller($queue, $trash, $executor, $jobs)->emptyTrash('trash-1');

		self::assertSame(202, $response->getStatus());
		self::assertSame(['id' => 'batch-1', 'total' => 501], $response->getData());
	}

	public function testReplayReturnsOriginalBatchWithoutResnapshottingInClientMode(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('findRequest')->with('owner', 'trash-1')->willReturn([
			'id' => 'batch-1',
			'payload_hash' => hash('sha256', 'empty-trash'),
		]);
		$queue->expects($this->once())->method('get')->with('owner', 'batch-1')->willReturn(['id' => 'batch-1', 'total' => 1]);
		$queue->expects($this->never())->method('enqueue');
		$trash = $this->createMock(ITrashManager::class);
		$trash->expects($this->never())->method('listTrashRoot');

		$response = $this->controller($queue, $trash, serverMode: false)->emptyTrash('trash-1');

		self::assertSame(202, $response->getStatus());
		self::assertSame('batch-1', $response->getData()['id']);
	}

	public function testCompactEmptyTrashKeepsTheOriginalClientRequestId(): void {
		$uuid = '12345678-1234-1234-1234-123456789abc';
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::once())->method('findRequest')->with('owner', $uuid)->willReturn(null);
		$queue->expects(self::once())->method('enqueue')->with('owner', $uuid, 'delete', hash('sha256', 'empty-trash'), [], null, true)->willReturn('batch');
		$queue->method('get')->willReturn(['id' => 'batch']);
		$trash = $this->createStub(ITrashManager::class);
		$trash->method('listTrashRoot')->willReturn([]);
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturnMap([['X-NC-Operation-History', ''], ['X-NC-Operation-Queue', '1'], ['X-NC-Operation-Client', 'android']]);
		self::assertSame(202, $this->controller($queue, $trash, request: $request)->emptyTrash($uuid)->getStatus());
	}

	public function testUnacceptedClientModeDoesNotEnumerateTrash(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->never())->method('enqueue');
		$trash = $this->createMock(ITrashManager::class);
		$trash->expects($this->never())->method('listTrashRoot');

		$response = $this->controller($queue, $trash, serverMode: false)->emptyTrash('trash-1');

		self::assertSame(409, $response->getStatus());
		self::assertSame(['code' => 'client_mode'], $response->getData());
	}

	public function testRejectsNativeDavReceiptNamespace(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::never())->method('findRequest');
		$queue->expects(self::never())->method('enqueue');
		$trash = $this->createMock(ITrashManager::class);
		$trash->expects(self::never())->method('listTrashRoot');

		$response = $this->controller($queue, $trash)->emptyTrash('dav:67048389-3903-4d66-93a9-2fc2226d5d18');

		self::assertSame(400, $response->getStatus());
		self::assertSame(['code' => 'invalid_operation_batch'], $response->getData());
	}

	public function testUnauthenticatedAndFilesystemRestrictedCallsCannotReadOrQueueTrash(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->never())->method('findRequest');
		$queue->expects($this->never())->method('enqueue');
		$trash = $this->createMock(ITrashManager::class);
		$trash->expects($this->never())->method('listTrashRoot');

		self::assertSame(401, $this->controller($queue, $trash, authenticated: false)->emptyTrash('trash-1')->getStatus());
		self::assertSame(403, $this->controller($queue, $trash, filesystemAllowed: false)->emptyTrash('trash-1')->getStatus());
	}

	public function testTrashDeletionDisabledCannotQueueSnapshot(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->never())->method('enqueue');
		$trash = $this->createMock(ITrashManager::class);
		$trash->expects($this->never())->method('listTrashRoot');

		self::assertSame(403, $this->controller($queue, $trash, deletionAllowed: false)->emptyTrash('trash-1')->getStatus());
	}

	public function testTrashSnapshotRequiresFilesystemLocking(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->never())->method('enqueue');
		$trash = $this->createMock(ITrashManager::class);
		$trash->expects($this->never())->method('listTrashRoot');

		$response = $this->controller($queue, $trash, lockingEnabled: false)->emptyTrash('trash-1');

		self::assertSame(409, $response->getStatus());
		self::assertSame(['code' => 'requires_client_session'], $response->getData());
	}

	public function testSessionOnlyStorageRejectsBeforeEnqueue(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->never())->method('enqueue');
		$trash = $this->createStub(ITrashManager::class);
		$trash->method('listTrashRoot')->willReturn([$this->trashItem('café #1%.txt', 45)]);
		$executor = $this->createStub(FileOperationExecutor::class);
		$executor->method('validate')->willThrowException(new FileOperationRequiresClientSession());

		$response = $this->controller($queue, $trash, $executor)->emptyTrash('trash-1');

		self::assertSame(409, $response->getStatus());
		self::assertSame(['code' => 'requires_client_session'], $response->getData());
	}

	public function testMissingIdentityIsPersistedAsAnEntryWithoutCapturingAReplacement(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('enqueue')->with('owner', 'trash-1', 'delete', self::isString(), [
			['source' => self::SOURCE, 'fileId' => null, 'trashRecordId' => null],
		])->willReturn('batch-1');
		$queue->method('get')->willReturn(['id' => 'batch-1', 'total' => 1]);
		$trash = $this->createStub(ITrashManager::class);
		$trash->method('listTrashRoot')->willReturn([$this->trashItem('café #1%.txt', null)]);
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->never())->method('validate');

		self::assertSame(202, $this->controller($queue, $trash, $executor)->emptyTrash('trash-1')->getStatus());
	}

	public function testItemsFromBackendsWithoutALockingIdentityAreReportedWithoutDeletion(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects($this->once())->method('enqueue')->with('owner', 'trash-1', 'delete', self::isString(), [
			['source' => self::SOURCE, 'fileId' => 42, 'trashRecordId' => null],
		])->willReturn('batch-1');
		$queue->method('get')->willReturn(['id' => 'batch-1', 'total' => 1]);
		$item = $this->createStub(ITrashItem::class);
		$item->method('getName')->willReturn('café #1%.txt');
		$item->method('getId')->willReturn(42);
		$item->method('getDeletedTime')->willReturn(1234567890);
		$item->method('isRootItem')->willReturn(true);
		$trash = $this->createStub(ITrashManager::class);
		$trash->method('listTrashRoot')->willReturn([$item]);
		$executor = $this->createMock(FileOperationExecutor::class);
		$executor->expects($this->never())->method('validate');

		self::assertSame(202, $this->controller($queue, $trash, $executor)->emptyTrash('trash-1')->getStatus());
	}

	private function trashItem(string $name, ?int $id, bool $root = true): ITrashItem {
		$file = $this->createStub(FileInfo::class);
		$file->method('getName')->willReturn($name);
		$file->method('getId')->willReturn($id);
		return new TrashItem(
			$this->createStub(LegacyTrashBackend::class),
			$name,
			1234567890,
			($root ? '/' : '/folder/') . Trashbin::getTrashFilename($name, 1234567890),
			$file,
			$this->createStub(IUser::class),
			null,
			$id === null ? null : 100 + $id,
		);
	}

	private function controller(
		FileOperationQueue $queue,
		ITrashManager $trash,
		?FileOperationExecutor $executor = null,
		?IJobList $jobs = null,
		bool $serverMode = true,
		bool $authenticated = true,
		bool $filesystemAllowed = true,
		bool $deletionAllowed = true,
		bool $lockingEnabled = true,
		?IRequest $request = null,
	): FileOperationTrashController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('owner');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($authenticated ? $user : null);
		$settings = $this->createStub(FileOperationExecutionSettings::class);
		$settings->method('isServerMode')->willReturn($serverMode);
		$lockdown = $this->createStub(ILockdownManager::class);
		$lockdown->method('canAccessFilesystem')->willReturn($filesystemAllowed);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(
			static fn (string $key, bool $default): bool => match ($key) {
				'files.trash.delete' => $deletionAllowed,
				'filelocking.enabled' => $lockingEnabled,
				default => $default,
			},
		);
		return new FileOperationTrashController(
			'files',
			$request ?? $this->createStub(IRequest::class),
			$session,
			$settings,
			$queue,
			$jobs ?? $this->createStub(IJobList::class),
			$executor ?? $this->createStub(FileOperationExecutor::class),
			$lockdown,
			$apps,
			$config,
			new NullLogger(),
			$trash,
		);
	}
}
