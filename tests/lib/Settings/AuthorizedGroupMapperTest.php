<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Settings;

use OC\Lockdown\LockdownManager;
use OC\Settings\AuthorizedGroup;
use OC\Settings\AuthorizedGroupMapper;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class AuthorizedGroupMapperTest extends TestCase {
	private const GROUP = 'authorized-group-mapper-test';

	private AuthorizedGroupMapper $mapper;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->mapper = Server::get(AuthorizedGroupMapper::class);
		$authorizedGroup = new AuthorizedGroup();
		$authorizedGroup->setGroupId(self::GROUP);
		$authorizedGroup->setClass('Some\\Setting');
		$this->mapper->insert($authorizedGroup);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->mapper->removeGroup(self::GROUP);
		parent::tearDown();
	}

	public static function users(): array {
		return [
			'current user, full access' => ['alice', false, ['Some\\Setting']],
			'current user, scoped' => ['alice', true, []],
			'another user, scoped' => ['bob', true, ['Some\\Setting']],
		];
	}

	#[DataProvider('users')]
	public function testFindAllClassesForUser(string $uid, bool $scoped, array $expected): void {
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('alice');
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($currentUser);
		$this->overwriteService(IUserSession::class, $userSession);
		$lockdownManager = $this->createMock(LockdownManager::class);
		$lockdownManager->method('isScoped')->willReturn($scoped);
		$this->overwriteService(LockdownManager::class, $lockdownManager);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('getUserGroupIds')->with($user)->willReturn([self::GROUP]);
		$this->overwriteService(IGroupManager::class, $groupManager);

		$this->assertSame($expected, $this->mapper->findAllClassesForUser($user));
	}
}
