<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\Controller\PublicFileOperationController;
use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\PublicFileOperationExecutor;
use OCP\BackgroundJob\IJobList;
use OCP\Constants;
use OCP\IRequest;
use OCP\ISession;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class PublicFileOperationControllerTest extends TestCase {
	public function testHistoryFromGuestSessionCannotBeReadByAnotherGuest(): void {
		$share = $this->createStub(IShare::class);
		$share->method('getFullId')->willReturn('ocinternal:123');
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ | Constants::PERMISSION_DELETE);
		$share->method('getToken')->willReturn('public-fixture');
		$shareManager = $this->createStub(IManager::class);
		$shareManager->method('getShareByToken')->willReturn($share);
		$settings = $this->createStub(FileOperationExecutionSettings::class);
		$settings->method('isServerMode')->willReturn(true);
		$queue = $this->createMock(FileOperationQueue::class);
		$executor = $this->createStub(PublicFileOperationExecutor::class);
		$executor->method('bind')->willReturn(['shareId' => 'ocinternal:123', 'seal' => 'seal', 'expiresAt' => 100]);
		$executor->method('validate')->willReturn(['source' => 'item.txt', 'fileId' => 123]);
		$id = str_repeat('a', 32);
		$owner = null;
		$queue->expects(self::once())->method('enqueue')->willReturnCallback(
			static function (string $principal, string $requestId, string $operation, string $hash, array $entries, array $context) use (&$owner, $id): string {
				self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $principal);
				self::assertSame('ocinternal:123', $context['shareId']);
				self::assertSame([['source' => 'item.txt', 'fileId' => 123]], $entries);
				$owner = $principal;
				return $id;
			},
		);
		$queue->expects(self::exactly(3))->method('get')->willReturnCallback(
			static function (string $principal, string $requestedId, bool $public) use (&$owner, $id): ?array {
				return $public && $owner === $principal && $requestedId === $id ? ['id' => $id, 'entries' => [['ordinal' => 0, 'status' => 'queued', 'source' => 'private.txt', 'fileId' => 12]]] : null;
			},
		);
		$makeController = function (string $sessionSecret) use ($shareManager, $settings, $queue, $executor): PublicFileOperationController {
			$session = $this->createStub(ISession::class);
			$session->method('get')->willReturn($sessionSecret);
			$controller = new PublicFileOperationController(
				'files', $this->createStub(IRequest::class), $session, $shareManager, $settings, $queue,
				$this->createStub(IJobList::class), $executor, new NullLogger(),
			);
			$controller->setToken('public-fixture');
			self::assertTrue($controller->isValidToken());
			return $controller;
		};

		$first = $makeController(str_repeat('a', 64));
		$second = $makeController(str_repeat('b', 64));
		self::assertSame(202, $first->submit('public-fixture', 'request-123', 'delete', [['source' => 'item.txt']])->getStatus());
		$status = $first->show('public-fixture', $id);
		self::assertSame(200, $status->getStatus());
		self::assertSame([['ordinal' => 0, 'status' => 'queued']], $status->getData()['entries']);
		self::assertSame(404, $second->show('public-fixture', $id)->getStatus());
	}
}
