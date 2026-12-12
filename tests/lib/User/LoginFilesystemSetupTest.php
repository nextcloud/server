<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User;

use OC\User\LoginFilesystemSetup;
use OCP\Files\ISetupManager;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class LoginFilesystemSetupTest extends TestCase {
	private ISetupManager&MockObject $setupManager;
	private IRequest&MockObject $request;
	private IUser&MockObject $user;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->setupManager = $this->createMock(ISetupManager::class);
		$this->request = $this->createMock(IRequest::class);
		$this->user = $this->createMock(IUser::class);
	}

	public static function dataAfterLogin(): array {
		return [
			'password login on the web' => ['/index.php', false, true],
			'password login over WebDAV' => ['/remote.php', false, true],
			'token login over WebDAV' => ['/remote.php', true, true],
			'token login on an app API' => ['/index.php', true, false],
			'token login on OCS' => ['/ocs/v2.php', true, false],
		];
	}

	#[DataProvider('dataAfterLogin')]
	public function testAfterLogin(string $scriptName, bool $isTokenLogin, bool $setsUp): void {
		$this->request->method('getScriptName')->willReturn($scriptName);
		$this->setupManager->expects($setsUp ? $this->once() : $this->never())
			->method('setupForUser')
			->with($this->user);

		(new LoginFilesystemSetup($this->setupManager, $this->request))->afterLogin($this->user, $isTokenLogin);
	}
}
