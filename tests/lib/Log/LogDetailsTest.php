<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Log;

use OC\Log\LogDetails;
use OC\SystemConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class LogDetailsTest extends TestCase {
	private LogDetails $logDetails;
	private IUserManager&MockObject $userManager;

	protected function setUp(): void {
		parent::setUp();

		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')
			->willReturnCallback(static fn (string $key, mixed $default = '') => $key === 'installed' ? true : $default);
		$this->logDetails = new class($config) extends LogDetails {
		};

		$this->userManager = $this->createMock(IUserManager::class);
	}

	protected function tearDown(): void {
		$this->restoreAllServices();
		parent::tearDown();
	}

	private function setSessionUser(?string $userId): void {
		$user = null;
		if ($userId !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($userId);
		}
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$this->overwriteService(IUserSession::class, $userSession);
	}

	public function testDisplayNameIsAddedNextToUser(): void {
		$this->setSessionUser('a3f9c2e1');
		$this->userManager->method('getDisplayName')->with('a3f9c2e1')->willReturn('Alice Martin');
		$this->overwriteService(IUserManager::class, $this->userManager);

		$entry = $this->logDetails->logDetails('admin_audit', 'File deleted', 1);

		$this->assertSame('a3f9c2e1', $entry['user']);
		$this->assertSame('Alice Martin', $entry['userDisplayName']);
		$keys = array_keys($entry);
		$this->assertSame(array_search('user', $keys, true) + 1, array_search('userDisplayName', $keys, true));
	}

	public function testDisplayNameIsOmittedWithoutLoggedInUser(): void {
		$this->setSessionUser(null);
		$this->userManager->expects($this->never())->method('getDisplayName');
		$this->overwriteService(IUserManager::class, $this->userManager);

		$entry = $this->logDetails->logDetails('admin_audit', 'File deleted', 1);

		$this->assertSame('--', $entry['user']);
		$this->assertArrayNotHasKey('userDisplayName', $entry);
	}

	public function testDisplayNameIsOmittedWhenUnknown(): void {
		$this->setSessionUser('a3f9c2e1');
		$this->userManager->method('getDisplayName')->willReturn(null);
		$this->overwriteService(IUserManager::class, $this->userManager);

		$entry = $this->logDetails->logDetails('admin_audit', 'File deleted', 1);

		$this->assertArrayNotHasKey('userDisplayName', $entry);
	}

	public function testDisplayNameIsOmittedWhenLookupFails(): void {
		$this->setSessionUser('a3f9c2e1');
		$this->userManager->method('getDisplayName')->willThrowException(new \RuntimeException('LDAP unavailable'));
		$this->overwriteService(IUserManager::class, $this->userManager);

		$entry = $this->logDetails->logDetails('admin_audit', 'File deleted', 1);

		$this->assertSame('a3f9c2e1', $entry['user']);
		$this->assertArrayNotHasKey('userDisplayName', $entry);
	}

	public function testDisplayNameLookupDoesNotRecurse(): void {
		$this->setSessionUser('a3f9c2e1');
		$innerEntry = null;
		$this->userManager->expects($this->once())
			->method('getDisplayName')
			->willReturnCallback(function () use (&$innerEntry): string {
				$innerEntry = $this->logDetails->logDetails('user_ldap', 'Looking up display name', 0);
				return 'Alice Martin';
			});
		$this->overwriteService(IUserManager::class, $this->userManager);

		$entry = $this->logDetails->logDetails('admin_audit', 'File deleted', 1);

		$this->assertSame('Alice Martin', $entry['userDisplayName']);
		$this->assertIsArray($innerEntry);
		$this->assertArrayNotHasKey('userDisplayName', $innerEntry);
	}

	public static function dataUrlRedaction(): array {
		return [
			'access token' => [
				'/index.php/apps/richdocuments/wopi/files/4_oc?access_token=C1OOAl2hdd5y&access_token_ttl=1666141500000',
				'/index.php/apps/richdocuments/wopi/files/4_oc?access_token=*****&access_token_ttl=1666141500000',
			],
			'access header, not first' => [
				'/wopi/files/1/contents?foo=bar&access_header=X-Token%3A%20secret#frag',
				'/wopi/files/1/contents?foo=bar&access_header=*****#frag',
			],
			'session token' => [
				'/index.php/apps/text/image?documentId=12&sessionId=3&sessionToken=Zk9fQ2x1&imageFileName=a.png',
				'/index.php/apps/text/image?documentId=12&sessionId=3&sessionToken=*****&imageFileName=a.png',
			],
			'similar name untouched' => [
				'/apps/x?my_access_token=keep',
				'/apps/x?my_access_token=keep',
			],
			'no query' => ['/apps/files/', '/apps/files/'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataUrlRedaction')]
	public function testUrlRedaction(string $requestUri, string $expected): void {
		$this->setSessionUser(null);
		$request = $this->createMock(IRequest::class);
		$request->method('getRequestUri')->willReturn($requestUri);
		$this->overwriteService(IRequest::class, $request);

		$entry = $this->logDetails->logDetails('richdocuments', 'Opened file', 1);

		$this->assertSame($expected, $entry['url']);
	}
}
