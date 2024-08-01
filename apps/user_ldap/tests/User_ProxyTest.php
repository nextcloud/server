<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Tests;

use OCA\User_LDAP\AccessFactory;
use OCA\User_LDAP\Helper;
use OCA\User_LDAP\ILDAPWrapper;
use OCA\User_LDAP\User\DeletedUsersIndex;
use OCA\User_LDAP\User\OfflineUser;
use OCA\User_LDAP\User_Proxy;
use OCA\User_LDAP\UserPluginManager;
use OCP\IAppConfig;
use OCP\Notification\IManager as INotificationManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class User_ProxyTest extends TestCase {
	protected Helper&MockObject $helper;
	private ILDAPWrapper&MockObject $ldapWrapper;
	private AccessFactory&MockObject $accessFactory;
	private INotificationManager&MockObject $notificationManager;
	private User_Proxy&MockObject $proxy;
	private UserPluginManager&MockObject $userPluginManager;
	protected LoggerInterface&MockObject $logger;
	protected DeletedUsersIndex&MockObject $deletedUsersIndex;
	protected IAppConfig&MockObject $appConfig;

	protected function setUp(): void {
		parent::setUp();

		$this->helper = $this->createMock(Helper::class);
		$this->ldapWrapper = $this->createMock(ILDAPWrapper::class);
		$this->accessFactory = $this->createMock(AccessFactory::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->userPluginManager = $this->createMock(UserPluginManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->deletedUsersIndex = $this->createMock(DeletedUsersIndex::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->proxy = $this->getMockBuilder(User_Proxy::class)
			->setConstructorArgs([
				$this->helper,
				$this->ldapWrapper,
				$this->accessFactory,
				$this->notificationManager,
				$this->userPluginManager,
				$this->logger,
				$this->deletedUsersIndex,
				$this->appConfig,
			])
			->onlyMethods(['handleRequest'])
			->getMock();
	}

	public function testSetPassword(): void {
		$this->proxy
			->expects($this->once())
			->method('handleRequest')
			->with('MyUid', 'setPassword', ['MyUid', 'MyPassword'])
			->willReturn(true);

		$this->assertTrue($this->proxy->setPassword('MyUid', 'MyPassword'));
	}

	public function testSetDisplayName(): void {
		$this->proxy
			->expects($this->once())
			->method('handleRequest')
			->with('MyUid', 'setDisplayName', ['MyUid', 'MyPassword'])
			->willReturn(true);

		$this->assertTrue($this->proxy->setDisplayName('MyUid', 'MyPassword'));
	}

	public function testCreateUser(): void {
		$this->proxy
			->expects($this->once())
			->method('handleRequest')
			->with('MyUid', 'createUser', ['MyUid', 'MyPassword'])
			->willReturn(true);

		$this->assertTrue($this->proxy->createUser('MyUid', 'MyPassword'));
	}

	public static function dataIsUserEnabled(): array {
		return [
			'setting off, marked user keeps database value' => [false, true, true, true],
			'setting off, marked disabled user stays disabled' => [false, true, false, false],
			'setting on, marked user is disabled' => [true, true, true, false],
			'setting on, unmarked user keeps database value' => [true, false, true, true],
			'setting on, unmarked disabled user stays disabled' => [true, false, false, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataIsUserEnabled')]
	public function testIsUserEnabled(bool $markRemnantsAsDisabled, bool $isMarked, bool $databaseValue, bool $expected): void {
		$this->appConfig->method('getValueBool')
			->with('user_ldap', 'backend_mark_remnants_as_disabled')
			->willReturn($markRemnantsAsDisabled);
		$this->deletedUsersIndex->method('isUserMarked')
			->with('MyUid')
			->willReturn($isMarked);
		$this->proxy->expects($this->never())
			->method('handleRequest');

		$this->assertSame($expected, $this->proxy->isUserEnabled('MyUid', fn () => $databaseValue));
	}

	public function testGetDisabledUserListWithSettingOff(): void {
		$this->appConfig->method('getValueBool')
			->with('user_ldap', 'backend_mark_remnants_as_disabled')
			->willReturn(false);
		$this->deletedUsersIndex->expects($this->never())
			->method('getUsers');

		$this->assertSame([], $this->proxy->getDisabledUserList());
	}

	public function testGetDisabledUserListWithSettingOn(): void {
		$this->appConfig->method('getValueBool')
			->with('user_ldap', 'backend_mark_remnants_as_disabled')
			->willReturn(true);
		$users = array_map(function (string $name): OfflineUser {
			$user = $this->createMock(OfflineUser::class);
			$user->method('getOCName')->willReturn($name);
			return $user;
		}, ['alice', 'bob', 'carol']);
		$this->deletedUsersIndex->method('getUsers')
			->willReturn($users);

		$this->assertSame(['alice', 'bob', 'carol'], $this->proxy->getDisabledUserList());
		$this->assertSame(['bob'], $this->proxy->getDisabledUserList(1, 1));
	}
}
