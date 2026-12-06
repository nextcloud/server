<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use InvalidArgumentException;
use OCA\DAV\Connector\Sabre\ServerFactory;
use OCA\DAV\Files\Sharing\PublicFileOperationShareView;
use OCA\Files\Service\PublicFileOperationExecutor;
use OCA\Files\Service\PublicFileOperationShare;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\ISetupManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequestId;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PublicFileOperationExecutorTest extends TestCase {
	public function testRequiresStoredSourceIdentityBeforeOpeningDav(): void {
		$access = $this->createMock(PublicFileOperationShare::class);
		$access->method('normalize')->willReturn(['source' => 'file']);
		$access->expects(self::never())->method('resolve');

		self::assertSame(['status' => 'failed', 'error' => 'source_identity_unavailable'],
			$this->executor($access)->execute([], 'delete', ['source' => 'file']));
	}

	public function testRevokedLinkNeverOpensDavAndRestoresPublicContext(): void {
		$access = $this->createStub(PublicFileOperationShare::class);
		$access->method('normalize')->willReturn(['source' => 'file', 'fileId' => 45]);
		$access->method('resolve')->willReturnCallback(static function () {
			self::assertTrue(\OC_User::isIncognitoMode());
			throw new ShareNotFound();
		});

		$original = \OC_User::isIncognitoMode();
		self::assertSame(['status' => 'failed', 'error' => 'operation_forbidden'],
			$this->executor($access)->execute([], 'delete', ['source' => 'file']));
		self::assertSame($original, \OC_User::isIncognitoMode());
	}

	public function testPermissionDowngradeNeverOpensDav(): void {
		$access = $this->createStub(PublicFileOperationShare::class);
		$access->method('normalize')->willReturn(['source' => 'file', 'fileId' => 45]);
		$access->method('resolve')->willReturn($this->createStub(IShare::class));
		$access->method('checkPermissions')->willThrowException(new InvalidArgumentException());

		self::assertSame(['status' => 'failed', 'error' => 'operation_forbidden'],
			$this->executor($access)->execute([], 'delete', ['source' => 'file']));
	}

	private function executor(PublicFileOperationShare $access): PublicFileOperationExecutor {
		$serverFactory = $this->createMock(ServerFactory::class);
		$serverFactory->expects(self::never())->method('createServer');
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		return new PublicFileOperationExecutor(
			$access,
			$serverFactory,
			$this->createStub(PublicFileOperationShareView::class),
			$this->createStub(ISetupManager::class),
			$this->createStub(IAppManager::class),
			$this->createStub(IAppConfig::class),
			$config,
			$this->createStub(IRequestId::class),
			$this->createStub(IEventDispatcher::class),
			$this->createStub(LoggerInterface::class),
		);
	}
}
