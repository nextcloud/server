<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Lockdown\Filesystem;

use OC\Authentication\Token\PublicKeyToken;
use OC\Files\Filesystem;
use OC\Lockdown\Filesystem\NullStorage;
use OCP\Authentication\Token\IToken;
use OCP\Files\ISetupManager;
use OCP\IUserManager;
use OCP\Lockdown\ILockdownManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\Traits\UserTrait;

#[Group('DB')]
class NoFSTest extends \Test\TestCase {
	use UserTrait;

	#[\Override]
	protected function tearDown(): void {
		$token = new PublicKeyToken();
		$token->setScope([
			IToken::SCOPE_FILESYSTEM => true
		]);
		Server::get(ILockdownManager::class)->setToken($token);
		parent::tearDown();
	}

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$token = new PublicKeyToken();
		$token->setScope([
			IToken::SCOPE_FILESYSTEM => false
		]);

		Server::get(ILockdownManager::class)->setToken($token);
		$this->createUser('foo', 'var');
	}

	public function testSetupFS(): void {
		$setupManager = Server::get(ISetupManager::class);
		$setupManager->tearDown();
		$setupManager->setupForUser(Server::get(IUserManager::class)->get('foo'));

		$this->assertInstanceOf(NullStorage::class, Filesystem::getStorage('/foo/files'));
	}
}
