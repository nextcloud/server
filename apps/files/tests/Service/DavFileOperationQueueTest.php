<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\BackgroundJob\FileOperationWakeJob;
use OCA\Files\Service\DavFileOperationQueue;
use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\FileOperationExecutor;
use OCA\Files\Service\FileOperationQueue;
use OCP\BackgroundJob\IJobList;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lockdown\ILockdownManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sabre\DAV\Server;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;

class DavFileOperationQueueTest extends TestCase {
	private const UUID = '67048389-3903-4d66-93a9-2fc2226d5d18';
	private const DAV = '/nc/remote.php/dav/';

	private function server(FileOperationQueue $queue, bool $enabled, ?IJobList $jobs = null): Server {
		$session = $this->createStub(IUserSession::class);
		$user = $this->createStub(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$user->method('getUID')->willReturn('alice');
		$session->method('getUser')->willReturn($user);
		$lockdown = $this->createStub(ILockdownManager::class);
		$lockdown->method('canAccessFilesystem')->willReturn(true);
		$settings = $this->createStub(FileOperationExecutionSettings::class);
		$settings->method('getMode')->willReturn($enabled ? 'server' : 'client');
		$settings->method('isServerMode')->willReturn($enabled);
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('getWebroot')->willReturn('/nc');
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example/nc/');
		$executor = $this->createStub(FileOperationExecutor::class);
		$executor->method('validate')->willReturnCallback(static function (string $owner, string $operation, array $entry): array {
			return $entry + ['fileId' => 18];
		});
		$server = new Server();
		$server->setBaseUri(self::DAV);
		// Isolate admission from Sabre's ordinary filesystem handlers.
		foreach (['MOVE', 'COPY', 'DELETE'] as $method) {
			$server->removeAllListeners('method:' . $method);
		}
		(new DavFileOperationQueue($session, $lockdown, $settings, $executor, $queue, $jobs ?? $this->createStub(IJobList::class), $urls, new NullLogger()))->register($server);
		return $server;
	}

	private function request(string $method, string $path, array $headers = []): Request {
		$request = new Request($method, self::DAV . $path, $headers);
		$request->setBaseUrl(self::DAV);
		return $request;
	}

	public function testDiscoveryAndUnnegotiatedRequests(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::never())->method('findRequest');
		$queue->expects(self::never())->method('enqueue');
		$server = $this->server($queue, true);
		$response = new Response();
		$server->emit('afterMethod:OPTIONS', [$this->request('OPTIONS', 'files/alice', [DavFileOperationQueue::VERSION_HEADER => '1']), $response]);
		self::assertSame('server', $response->getHeader(DavFileOperationQueue::MODE_HEADER));
		self::assertSame(DavFileOperationQueue::REPLAY_METHOD, $response->getHeader(DavFileOperationQueue::REPLAY_HEADER));
		self::assertTrue($server->emit('method:DELETE', [$this->request('DELETE', 'files/alice/a'), new Response()]));
		self::assertTrue($server->emit('method:MOVE', [$this->request('MOVE', 'uploads/alice/part/.file', [DavFileOperationQueue::VERSION_HEADER => '1', 'Prefer' => 'respond-async']), new Response()]));
	}

	public function testNativeAdmissionOnlyWithServerMode(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::once())->method('enqueue')->with(
			'alice', 'dav:' . self::UUID, 'move', self::isString(),
			[['source' => 'files/alice/a%20b', 'fileId' => 61, 'destination' => 'files/alice/destination', 'overwrite' => false]],
		)->willReturn(str_repeat('a', 32));
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects(self::once())->method('add')->with(FileOperationWakeJob::class, ['id' => str_repeat('a', 32)]);
		$headers = [
			DavFileOperationQueue::VERSION_HEADER => '1',
			DavFileOperationQueue::REQUEST_HEADER => self::UUID,
			DavFileOperationQueue::FILE_ID_HEADER => '61',
			'Prefer' => 'respond-async',
			'Destination' => 'https://cloud.example' . self::DAV . 'files/alice/destination',
			'Overwrite' => 'F',
		];
		$request = $this->request('MOVE', 'files/alice/a%20b', $headers);
		$response = new Response();
		self::assertFalse($this->server($queue, false)->emit('method:MOVE', [$request, $response]));
		self::assertSame(409, $response->getStatus());
		self::assertSame('{"code":"operation_mode_changed"}', $response->getBodyAsString());
		$response = new Response();
		self::assertFalse($this->server($queue, true, $jobs)->emit('method:MOVE', [$request, $response]));
		self::assertSame(202, $response->getStatus());
		self::assertSame('/nc/ocs/v2.php/apps/files/api/v1/operation-batches/' . str_repeat('a', 32), $response->getHeader('Location'));
	}

	public function testGuardedReplayRequiresOriginalIdentityAndCannotRunAsSynchronousDav(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::once())->method('enqueue')->with('alice', 'dav:' . self::UUID, 'delete', self::isString(),
			[['source' => 'files/alice/item', 'fileId' => 61]])->willReturn(str_repeat('b', 32));
		$headers = [
			DavFileOperationQueue::VERSION_HEADER => '1',
			DavFileOperationQueue::REQUEST_HEADER => self::UUID,
			DavFileOperationQueue::FILE_ID_HEADER => '61',
			DavFileOperationQueue::REPLAY_HEADER => 'DELETE',
			'Prefer' => 'respond-async',
		];
		foreach ([
			[false, $headers, 409],
			[true, $headers + ['If-Match' => '"etag"'], 409],
			[true, array_diff_key($headers, [DavFileOperationQueue::FILE_ID_HEADER => true]), 400],
			[true, [DavFileOperationQueue::REPLAY_HEADER => 'MOVE', 'Overwrite' => 'T'] + $headers, 400],
			[true, $headers, 202],
		] as [$enabled, $case, $expected]) {
			$response = new Response();
			$request = $this->request(DavFileOperationQueue::REPLAY_METHOD, 'files/alice/item', $case);
			self::assertFalse($this->server($queue, $enabled)->emit('method:' . DavFileOperationQueue::REPLAY_METHOD, [$request, $response]));
			self::assertSame($expected, $response->getStatus());
		}
	}

	public function testNativePermanentDeletionUsesOriginalDavHandler(): void {
		$queue = $this->createMock(FileOperationQueue::class);
		$queue->expects(self::never())->method('enqueue');
		$request = $this->request('DELETE', 'files/alice/item', [
			DavFileOperationQueue::VERSION_HEADER => '1',
			DavFileOperationQueue::REQUEST_HEADER => self::UUID,
			'Prefer' => 'respond-async',
			'X-NC-Skip-Trashbin' => 'true',
		]);
		self::assertTrue($this->server($queue, true)->emit('method:DELETE', [$request, new Response()]));
	}
}
