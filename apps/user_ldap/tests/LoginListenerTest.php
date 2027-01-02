<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Tests;

use OCA\User_LDAP\Access;
use OCA\User_LDAP\Connection;
use OCA\User_LDAP\Db\GroupMembership;
use OCA\User_LDAP\Db\GroupMembershipMapper;
use OCA\User_LDAP\Group_Proxy;
use OCA\User_LDAP\ILDAPWrapper;
use OCA\User_LDAP\LoginListener;
use OCA\User_LDAP\Service\UpdateGroupsService;
use OCA\User_LDAP\User_Proxy;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class LoginListenerTest extends \Test\TestCase {
	private IEventDispatcher&MockObject $dispatcher;
	private Group_Proxy&MockObject $groupBackend;
	private IGroupManager&MockObject $groupManager;
	private User_Proxy&MockObject $userBackend;
	private LoggerInterface&MockObject $logger;
	private GroupMembershipMapper&MockObject $groupMembershipMapper;
	private IUserConfig&MockObject $userConfig;
	private INotificationManager&MockObject $notificationManager;
	private UpdateGroupsService&MockObject $updateGroupsService;

	private LoginListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->groupBackend = $this->createMock(Group_Proxy::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userBackend = $this->createMock(User_Proxy::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->groupMembershipMapper = $this->createMock(GroupMembershipMapper::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->updateGroupsService = $this->createMock(UpdateGroupsService::class);

		$this->listener = new LoginListener(
			$this->dispatcher,
			$this->groupBackend,
			$this->groupManager,
			$this->userBackend,
			$this->logger,
			$this->groupMembershipMapper,
			$this->userConfig,
			$this->notificationManager,
			$this->updateGroupsService,
		);
	}

	public static function dataProviderPasswordExpiryWarning(): array {
		return [
			'UTC' => [null, 'YmdHis\\Z'],
			'custom policy' => ['cn=custom,ou=policies,dc=foo,dc=bar', 'YmdHis\\Z'],
			'fractional seconds' => [null, 'YmdHis.123\\Z'],
			'long fraction' => [null, 'YmdHis.123456789\\Z'],
			'comma fraction' => [null, 'YmdHis,123\\Z'],
			'positive offset' => [null, 'YmdHisO', '+05:30'],
			'negative offset with fraction' => [null, 'YmdHis.123O', '-07:00'],
			'hour offset' => [null, 'YmdHis+05', '+05:00'],
			'invalid value' => [null, 'invalid', 'UTC', false],
			'invalid date' => [null, '20230230120000Z', 'UTC', false],
			'invalid offset' => [null, '20231010120000+2560', 'UTC', false],
			'null byte' => [null, "20231010120000\0Z", 'UTC', false],
			'missing timezone' => [null, 'YmdHis', 'UTC', false],
			'empty value' => [null, '', 'UTC', false],
		];
	}

	#[DataProvider(methodName: 'dataProviderPasswordExpiryWarning')]
	public function testHandlePasswordExpiryWarning(?string $customDn, string $format, string $timezone = 'UTC', bool $valid = true): void {
		$changedTime = (new \DateTime('now', new \DateTimeZone($timezone)))->sub(new \DateInterval('P28D'));
		$pwdChangedTime = $valid ? $changedTime->format($format) : $format;
		$uid = 'alice';
		$dn = 'uid=alice,dc=foo,dc=bar';
		// Cannot use createMock because of the __destruct in Connection
		$connection = $this->getMockBuilder(Connection::class)
			->setConstructorArgs([$this->createMock(ILDAPWrapper::class)])
			->getMock();
		$connection->expects(self::any())
			->method('__get')
			->willReturnCallback(function ($name) {
				if ($name === 'ldapDefaultPPolicyDN') {
					return 'cn=default,ou=policies,dc=foo,dc=bar';
				}
				if ($name === 'turnOnPasswordChange') {
					return '1';
				}
				return $name;
			});

		$access = $this->createMock(Access::class);
		$access->expects(self::atLeastOnce())
			->method('getConnection')
			->willReturn($connection);
		$access->expects(self::any())
			->method('search')
			->willReturnCallback(static function (string $filter, string $base) use ($dn, $customDn, $pwdChangedTime) {
				if ($base === $dn) {
					$attrs = [
						[
							'pwdchangedtime' => [$pwdChangedTime],
							'pwdgraceusetime' => [],
						],
					];
					if ($customDn !== null) {
						$attrs[0]['pwdpolicysubentry'] = [$customDn];
					}
					return $attrs;
				}
				if ($base === ($customDn ?? 'cn=default,ou=policies,dc=foo,dc=bar')) {
					return [
						[
							'pwdmaxage' => ['2592000'],
							'pwdexpirewarning' => ['2591999'],
						],
					];
				}
				throw new \Error('Should not happen');
			});
		$access->method('username2dn')->with($uid)->willReturn($dn);
		$this->userBackend->expects(self::once())
			->method('getLDAPAccess')
			->willReturn($access);

		$notification = $this->getMockBuilder(INotification::class)
			->disableOriginalConstructor()
			->getMock();
		$notification->expects($this->any())
			->method('setApp')
			->willReturn($notification);
		$notification->expects($this->any())
			->method('setUser')
			->willReturn($notification);
		$notification->expects($this->any())
			->method('setObject')
			->willReturn($notification);
		$notification->expects($this->any())
			->method('setDateTime')
			->willReturn($notification);

		$notification->expects($valid ? self::once() : self::never())
			->method('setSubject')
			->with('pwd_exp_warn_days', [2])
			->willReturn($notification);
		$this->logger->expects($valid ? self::never() : self::once())
			->method('warning')
			->with('Unable to parse LDAP pwdChangedTime for user {user}', ['app' => 'user_ldap', 'user' => $uid]);
		$this->notificationManager->expects($this->exactly($valid ? 2 : 0))
			->method('createNotification')
			->willReturn($notification);
		$this->notificationManager->expects($this->exactly($valid ? 1 : 0))
			->method('notify');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		self::invokePrivate($this->listener, 'handlePasswordExpiry', [$user]);
	}

	public function testUpdateGroupsDispatchesRemovalForLostGroup(): void {
		$this->groupMembershipMapper->method('findGroupMembershipsForUser')
			->with('alice')
			->willReturn([
				GroupMembership::fromParams(['groupid' => 'vanishedGroup', 'userid' => 'alice']),
				GroupMembership::fromParams(['groupid' => 'keptGroup', 'userid' => 'alice']),
			]);
		$this->groupBackend->method('getUserGroups')
			->with('alice')
			->willReturn(['keptGroup']);
		$this->groupMembershipMapper->expects($this->once())
			->method('delete');
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$this->updateGroupsService->expects($this->once())
			->method('dispatchUserRemovedEvent')
			->with('vanishedGroup', $user);

		self::invokePrivate($this->listener, 'updateGroups', [$user]);
	}
}
