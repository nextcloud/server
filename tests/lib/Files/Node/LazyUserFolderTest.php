<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Node;

use OC\Authentication\Token\PublicKeyToken;
use OC\Files\Node\LazyUserFolder;
use OCA\Files\TokenScopes;
use OCP\Authentication\Token\IToken;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Lockdown\ILockdownManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
class LazyUserFolderTest extends TestCase {
	use UserTrait;

	private ISetupManager $setupManager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->setupManager = Server::get(ISetupManager::class);
		$this->createUser('lazyuser', 'password');
		$this->loginAsUser('lazyuser');
		$this->setupManager->tearDown();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->setTokenScope([IToken::SCOPE_FILESYSTEM => true]);
		$this->setupManager->tearDown();
		self::logout();
		parent::tearDown();
	}

	private function setTokenScope(array $scope): void {
		$token = new PublicKeyToken();
		$token->setScope($scope);
		Server::get(ILockdownManager::class)->setToken($token);
	}

	public static function dataPermissions(): array {
		$readOnly = [TokenScopes::FILES_READ, TokenScopes::DAV_READ];
		return [
			'full access' => [
				[IToken::SCOPE_FILESYSTEM => true],
				Constants::PERMISSION_ALL & ~Constants::PERMISSION_SHARE,
			],
			'read only' => [
				[IToken::SCOPE_FILESYSTEM => true, 'scopes' => $readOnly],
				Constants::PERMISSION_READ,
			],
			'read and write' => [
				[IToken::SCOPE_FILESYSTEM => true, 'scopes' => [...$readOnly, TokenScopes::FILES_WRITE, TokenScopes::DAV_WRITE]],
				Constants::PERMISSION_ALL & ~Constants::PERMISSION_SHARE,
			],
			'no access to files' => [
				[IToken::SCOPE_FILESYSTEM => false],
				Constants::PERMISSION_READ,
			],
		];
	}

	#[DataProvider('dataPermissions')]
	public function testPermissionsBeforeFullSetup(array $scope, int $expected): void {
		$this->setTokenScope($scope);

		$folder = Server::get(IRootFolder::class)->getUserFolder('lazyuser');

		$this->assertInstanceOf(LazyUserFolder::class, $folder);
		$this->assertSame($expected, $folder->getPermissions());
		$this->assertSame(($expected & Constants::PERMISSION_UPDATE) !== 0, $folder->isUpdateable());
	}
}
