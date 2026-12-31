<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User;

use OC\AllConfig;
use OC\Avatar\AvatarManager;
use OC\Files\Mount\ObjectHomeMountProvider;
use OC\User\Database;
use OC\User\User;
use OCP\Comments\ICommentsManager;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\FileInfo;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorageFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Security\ICredentialsManager;
use OCP\Server;
use OCP\User\Events\BeforePasswordUpdatedEvent;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\PasswordUpdatedEvent;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;
use Test\Util\User\Dummy;

class UserTest extends TestCase {
	protected IEventDispatcher&MockObject $dispatcher;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
	}

	public function testDisplayName(): void {
		$backend = $this->createMock(\OC\User\Backend::class);
		$backend->expects($this->once())
			->method('getDisplayName')
			->with($this->equalTo('foo'))
			->willReturn('Foo');

		$backend->expects($this->any())
			->method('implementsActions')
			->with($this->equalTo(\OC\User\Backend::GET_DISPLAYNAME))
			->willReturn(true);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertEquals('Foo', $user->getDisplayName());
	}

	/**
	 * if the display name contain whitespaces only, we expect the uid as result
	 */
	public function testDisplayNameEmpty(): void {
		$backend = $this->createMock(\OC\User\Backend::class);
		$backend->expects($this->once())
			->method('getDisplayName')
			->with($this->equalTo('foo'))
			->willReturn('  ');

		$backend->expects($this->any())
			->method('implementsActions')
			->with($this->equalTo(\OC\User\Backend::GET_DISPLAYNAME))
			->willReturn(true);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertEquals('foo', $user->getDisplayName());
	}

	public function testDisplayNameNotSupported(): void {
		$backend = $this->createMock(\OC\User\Backend::class);
		$backend->expects($this->never())
			->method('getDisplayName');

		$backend->expects($this->any())
			->method('implementsActions')
			->with($this->equalTo(\OC\User\Backend::GET_DISPLAYNAME))
			->willReturn(false);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertEquals('foo', $user->getDisplayName());
	}

	#[Group('DB')]
	public function testSetPassword(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');
		$backend->expects($this->once())
			->method('setPassword')
			->with($this->equalTo('foo'), $this->equalTo('bar'))
			->willReturn(true);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_PASSWORD);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->setPassword('bar', ''));
	}

	public function testSetPasswordNotSupported(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->expects($this->never())
			->method('setPassword');

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(false);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->setPassword('bar', ''));
	}

	public function testClearPassword(): void {
		$backend = $this->createMock(Database::class);
		$backend->expects($this->once())
			->method('clearPassword')
			->with('foo')
			->willReturn(true);

		$events = [];
		$this->dispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$events): void {
				$this->assertSame('', $event->getPassword());
				$events[] = $event::class;
			});

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->clearPassword());
		$this->assertSame([BeforePasswordUpdatedEvent::class, PasswordUpdatedEvent::class], $events);
	}

	public function testClearPasswordFailureSkipsUpdatedEvent(): void {
		$backend = $this->createMock(Database::class);
		$backend->method('clearPassword')->willReturn(false);

		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(BeforePasswordUpdatedEvent::class));

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->clearPassword());
	}

	public function testClearPasswordNotSupported(): void {
		$backend = $this->createMock(Dummy::class);
		$backend->expects($this->never())->method('setPassword');

		$this->dispatcher->expects($this->never())->method('dispatchTyped');

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->clearPassword());
	}

	public function testChangeAvatarSupportedYes(): void {
		$backend = $this->createMock(AvatarUserDummy::class);
		$backend->expects($this->once())
			->method('canChangeAvatar')
			->with($this->equalTo('foo'))
			->willReturn(true);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(function ($actions) {
				if ($actions === \OC\User\Backend::PROVIDE_AVATAR) {
					return true;
				} else {
					return false;
				}
			});

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->canChangeAvatar());
	}

	public function testChangeAvatarSupportedNo(): void {
		$backend = $this->createMock(AvatarUserDummy::class);
		$backend->expects($this->once())
			->method('canChangeAvatar')
			->with($this->equalTo('foo'))
			->willReturn(false);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(function ($actions) {
				if ($actions === \OC\User\Backend::PROVIDE_AVATAR) {
					return true;
				} else {
					return false;
				}
			});

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->canChangeAvatar());
	}

	public function testChangeAvatarNotSupported(): void {
		$backend = $this->createMock(AvatarUserDummy::class);
		$backend->expects($this->never())
			->method('canChangeAvatar');

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(false);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->canChangeAvatar());
	}

	#[Group('DB')]
	public function testDelete(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');
		$backend->expects($this->once())
			->method('deleteUser')
			->with($this->equalTo('foo'))
			->willReturn(true);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->delete());
	}

	#[Group('DB')]
	public function testDeleteWithDifferentHome(): void {
		$homeProvider = Server::get(ObjectHomeMountProvider::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('foo');
		if ($homeProvider->getHomeMountForUser($user, $this->createMock(IStorageFactory::class)) !== null) {
			$this->markTestSkipped('Skipping test for non local home storage');
		}

		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');

		$backend->expects($this->once())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::GET_HOME);

		// important: getHome MUST be called before deleteUser because
		// once the user is deleted, getHome implementations might not
		// return anything
		$backend->expects($this->once())
			->method('getHome')
			->with($this->equalTo('foo'))
			->willReturn('/home/foo');

		$backend->expects($this->once())
			->method('deleteUser')
			->with($this->equalTo('foo'))
			->willReturn(true);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->delete());
	}

	public function testGetHome(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->expects($this->once())
			->method('getHome')
			->with($this->equalTo('foo'))
			->willReturn('/home/foo');

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::GET_HOME);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertEquals('/home/foo', $user->getHome());
	}

	public function testGetBackendClassName(): void {
		$user = new User('foo', new \Test\Util\User\Dummy(), $this->dispatcher);
		$this->assertEquals('Dummy', $user->getBackendClassName());
		$user = new User('foo', new Database(), $this->dispatcher);
		$this->assertEquals('Database', $user->getBackendClassName());
	}

	public function testGetHomeNotSupported(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->expects($this->never())
			->method('getHome');

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(false);

		$allConfig = $this->getMockBuilder(IConfig::class)
			->disableOriginalConstructor()
			->getMock();
		$allConfig->expects($this->any())
			->method('getSystemValueString')
			->with($this->equalTo('datadirectory'))
			->willReturn('arbitrary/path');

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->any())
			->method('getValueBool')
			->willReturn(true);

		$user = new User('foo', $backend, $this->dispatcher, $allConfig, $userConfig);
		$this->assertEquals('arbitrary/path/foo', $user->getHome());
	}

	public function testCanChangePassword(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_PASSWORD);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->canChangePassword());
	}

	public function testCanChangePasswordNotSupported(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(false);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->canChangePassword());
	}

	public function testCanChangeDisplayName(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_DISPLAYNAME);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')
			->with('allow_user_to_change_display_name')
			->willReturn(true);

		$user = new User('foo', $backend, $this->dispatcher, $config);
		$this->assertTrue($user->canChangeDisplayName());
	}

	public function testCanChangeDisplayNameNotSupported(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(false);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->canChangeDisplayName());
	}

	public function testSetDisplayNameSupported(): void {
		$backend = $this->createMock(Database::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_DISPLAYNAME);

		$backend->expects($this->once())
			->method('setDisplayName')
			->with('foo', 'Foo')
			->willReturn(true);

		$user = new User('foo', $backend, $this->createMock(IEventDispatcher::class));
		$this->assertTrue($user->setDisplayName('Foo'));
		$this->assertEquals('Foo', $user->getDisplayName());
	}

	/**
	 * A whitespace-only value clears a stored display name. With nothing stored it is a no-op.
	 */
	public function testSetDisplayNameEmpty(): void {
		$backend = $this->createMock(Database::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_DISPLAYNAME);
		$backend->expects($this->never())
			->method('setDisplayName');

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->setDisplayName(' '));
		$this->assertSame('', $user->getDisplayLabel());
		$this->assertEquals('foo', $user->getDisplayName());
	}

	public function testSetDisplayNameClearsStoredName(): void {
		$backend = $this->createMock(Database::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_DISPLAYNAME || $actions === \OC\User\Backend::GET_DISPLAYNAME);
		$backend->method('getDisplayLabel')->willReturn('Foo');
		$backend->method('getDisplayName')->willReturn('Foo');
		$backend->expects($this->once())
			->method('setDisplayName')
			->with('foo', '')
			->willReturn(true);

		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(function (Event $event): bool {
				return $event instanceof UserChangedEvent
					&& $event->getFeature() === 'displayName'
					&& $event->getValue() === 'foo'
					&& $event->getOldValue() === 'Foo';
			}));

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->setDisplayName(''));
		$this->assertSame('', $user->getDisplayLabel());
		$this->assertSame('foo', $user->getDisplayName());
	}

	public function testSetDisplayNameStoresUserId(): void {
		$backend = $this->createMock(Database::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_DISPLAYNAME);
		$backend->method('getDisplayLabel')->willReturn('');
		$backend->expects($this->once())
			->method('setDisplayName')
			->with('foo', 'foo')
			->willReturn(true);

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertTrue($user->setDisplayName('foo'));
		$this->assertSame('foo', $user->getDisplayLabel());
		$this->assertSame('foo', $user->getDisplayName());
	}

	public function testSetDisplayNameNotSupported(): void {
		$backend = $this->createMock(Database::class);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturn(false);

		$backend->expects($this->never())
			->method('setDisplayName');

		$user = new User('foo', $backend, $this->dispatcher);
		$this->assertFalse($user->setDisplayName('Foo'));
		$this->assertEquals('foo', $user->getDisplayName());
	}

	#[Group('DB')]
	public function testSetPasswordHooks(): void {
		$hooksCalled = 0;

		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');
		$backend->expects($this->once())
			->method('setPassword')
			->willReturn(true);

		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event) use (&$hooksCalled): void {
					if ($event instanceof BeforePasswordUpdatedEvent) {
						$hooksCalled++;
						$this->assertEquals('foo', $event->getUser()->getUID());
						$this->assertEquals('bar', $event->getPassword());
					} elseif ($event instanceof PasswordUpdatedEvent) {
						$hooksCalled++;
						$this->assertEquals('foo', $event->getUser()->getUID());
						$this->assertEquals('bar', $event->getPassword());
					} else {
						$this->fail('was not expecting any more events');
					}
				}
			);

		$backend->expects($this->any())
			->method('implementsActions')
			->willReturnCallback(static fn (int $actions): bool => $actions === \OC\User\Backend::SET_PASSWORD);

		$user = new User('foo', $backend, $this->dispatcher);

		$user->setPassword('bar', '');
		$this->assertEquals(2, $hooksCalled);
	}

	public static function dataDeleteEvent(): array {
		return [
			[true, 2],
			[false, 1],
		];
	}

	#[Group('DB')]
	#[DataProvider(methodName: 'dataDeleteEvent')]
	public function testDeleteEvent(bool $result, int $expectedHooks): void {
		$hooksCalled = 0;

		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');
		$backend->expects($this->once())
			->method('deleteUser')
			->willReturn($result);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->willReturnArgument(1);
		$config->method('getSystemValueString')
			->willReturnArgument(1);
		$config->method('getSystemValueBool')
			->willReturnArgument(1);
		$config->method('getSystemValueInt')
			->willReturnArgument(1);

		$userConfig = $this->createMock(IUserConfig::class);

		$user = new User('foo', $backend, $this->dispatcher, $config, $userConfig);

		$this->dispatcher->expects(self::atLeastOnce())
			->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event) use (&$hooksCalled): void {
					if ($event instanceof BeforeUserDeletedEvent) {
						$hooksCalled++;
						$this->assertEquals('foo', $event->getUser()->getUID());
					} elseif ($event instanceof UserDeletedEvent) {
						$hooksCalled++;
						$this->assertEquals('foo', $event->getUser()->getUID());
					} else {
						var_dump(get_class($event));
						$this->fail('was not expecting any more events');
					}
				}
			);

		$commentsManager = $this->createMock(ICommentsManager::class);
		$notificationManager = $this->createMock(INotificationManager::class);
		$avatarManager = $this->createMock(AvatarManager::class);
		$credentialsManager = $this->createMock(ICredentialsManager::class);

		if ($result) {
			$userConfig->expects($this->atLeastOnce())
				->method('deleteAllUserConfig')
				->with('foo');

			$commentsManager->expects($this->once())
				->method('deleteReferencesOfActor')
				->with('users', 'foo');
			$commentsManager->expects($this->once())
				->method('deleteReadMarksFromUser')
				->with($user);

			$notification = $this->createMock(INotification::class);
			$notification->expects($this->once())
				->method('setUser')
				->with('foo');

			$notificationManager->expects($this->once())
				->method('createNotification')
				->willReturn($notification);
			$notificationManager->expects($this->once())
				->method('markProcessed')
				->with($notification);

			$avatarManager->expects($this->once())
				->method('deleteUserAvatar')
				->with('foo');
			$credentialsManager->expects($this->once())
				->method('erase')
				->with('foo');
		} else {
			$userConfig->expects($this->never())
				->method('deleteAllUserConfig');

			$commentsManager->expects($this->never())
				->method('deleteReferencesOfActor');
			$commentsManager->expects($this->never())
				->method('deleteReadMarksFromUser');

			$notificationManager->expects($this->never())
				->method('createNotification');
			$notificationManager->expects($this->never())
				->method('markProcessed');

			$avatarManager->expects($this->never())
				->method('deleteUserAvatar');
			$credentialsManager->expects($this->never())
				->method('erase');
		}

		$this->overwriteService(INotificationManager::class, $notificationManager);
		$this->overwriteService(AvatarManager::class, $avatarManager);
		$this->overwriteService(ICredentialsManager::class, $credentialsManager);
		$this->overwriteService(ICommentsManager::class, $commentsManager);

		$this->assertSame($result, $user->delete());

		$this->restoreService(AllConfig::class);
		$this->restoreService(ICommentsManager::class);
		$this->restoreService(INotificationManager::class);
		$this->restoreService(AvatarManager::class);
		$this->restoreService(ICredentialsManager::class);

		$this->assertEquals($expectedHooks, $hooksCalled);
	}

	#[Group('DB')]
	public function testDeleteRefusedByBackendKeepsAvatarAndCredentials(): void {
		$backend = new class extends Dummy {
			#[\Override]
			public function deleteUser($uid): bool {
				return false;
			}
		};
		$uid = $this->getUniqueID('user');
		$backend->createUser($uid, 'password');

		$userManager = Server::get(IUserManager::class);
		$userManager->registerBackend($backend);
		$avatarManager = Server::get(AvatarManager::class);
		$credentialsManager = Server::get(ICredentialsManager::class);

		try {
			$user = $userManager->get($uid);
			$avatarManager->getAvatar($uid)->set(file_get_contents(\OC::$SERVERROOT . '/tests/data/testavatar.png'));
			$credentialsManager->store($uid, 'test', ['password' => 'secret']);

			$this->assertFalse($user->delete());

			$this->assertTrue($avatarManager->getAvatar($uid)->exists());
			$this->assertSame(['password' => 'secret'], $credentialsManager->retrieve($uid, 'test'));
		} finally {
			$avatarManager->deleteUserAvatar($uid);
			$credentialsManager->erase($uid);
			Server::get(IUserConfig::class)->deleteAllUserConfig($uid);
			$userManager->removeBackend($backend);
		}
	}

	#[Group('DB')]
	public function testDeleteRecoverState() {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');
		$backend->expects($this->once())
			->method('deleteUser')
			->willReturn(true);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->willReturnArgument(1);
		$config->method('getSystemValueString')
			->willReturnArgument(1);
		$config->method('getSystemValueBool')
			->willReturnArgument(1);
		$config->method('getSystemValueInt')
			->willReturnArgument(1);
		$config->expects(self::once())
			->method('setUserValue')
			->with('foo', 'core', 'deleted', 'true');

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects(self::once())
			->method('setValueString')
			->with(
				'foo', 'core', 'deleted.home-path', '/home/path'
			);

		$commentsManager = $this->createMock(ICommentsManager::class);
		$commentsManager->expects($this->once())
			->method('deleteReferencesOfActor')
			->willThrowException(new \Error('Test exception'));

		$this->overwriteService(ICommentsManager::class, $commentsManager);
		$this->expectException(\Error::class);

		$user = $this->getMockBuilder(User::class)
			->onlyMethods(['getHome'])
			->setConstructorArgs(['foo', $backend, $this->dispatcher, $config, $userConfig])
			->getMock();

		$user->expects(self::atLeastOnce())
			->method('getHome')
			->willReturn('/home/path');

		$user->delete();

		$this->restoreService(ICommentsManager::class);
	}

	public static function dataGetCloudId(): array {
		return [
			['https://localhost:8888/nextcloud', 'foo@localhost:8888/nextcloud'],
			['http://localhost:8888/nextcloud', 'foo@http://localhost:8888/nextcloud'],
		];
	}

	#[DataProvider(methodName: 'dataGetCloudId')]
	public function testGetCloudId(string $absoluteUrl, string $cloudId): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')
			->withAnyParameters()
			->willReturn($absoluteUrl);
		$user = new User('foo', $backend, $this->dispatcher, null, null, $urlGenerator);
		$this->assertEquals($cloudId, $user->getCloudId());
	}

	#[Group('DB')]
	public function testSetEMailAddressEmpty(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');

		$hooksCalled = 0;

		$this->dispatcher->addListener(UserChangedEvent::class, function (UserChangedEvent $event) use (&$hooksCalled): void {
			$hooksCalled++;
			$this->assertEquals('eMailAddress', $event->getFeature());
			$this->assertEquals('', $event->getValue());
		});

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())
			->method('deleteUserConfig')
			->with(
				'foo',
				'settings',
				'email'
			);

		$user = new User('foo', $backend, $this->dispatcher, null, $userConfig);
		$user->setSystemEMailAddress('');
	}

	#[Group('DB')]
	public function testSetEMailAddress(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');

		$hooksCalled = 0;

		$this->dispatcher->addListener(UserChangedEvent::class, function (UserChangedEvent $event) use (&$hooksCalled): void {
			$hooksCalled++;
			$this->assertEquals('eMailAddress', $event->getFeature());
			$this->assertEquals('foo@bar.com', $event->getValue());
		});

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())
			->method('setValueString')
			->with(
				'foo',
				'settings',
				'email',
				'foo@bar.com'
			);

		$user = new User('foo', $backend, $this->dispatcher, null, $userConfig);
		$user->setSystemEMailAddress('foo@bar.com');
	}

	public function testSetEMailAddressNoChange(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->never())
			->method('dispatch');
		$dispatcher->expects($this->never())
			->method('dispatchTyped');

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->any())
			->method('getValueString')
			->willReturn('foo@bar.com');
		$userConfig->expects($this->any())
			->method('setValueString');

		$user = new User('foo', $backend, $dispatcher, null, $userConfig);
		$user->setSystemEMailAddress('foo@bar.com');
	}

	#[Group('DB')]
	public function testSetQuota(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');

		$hooksCalled = 0;

		$this->dispatcher->addListener(UserChangedEvent::class, function (UserChangedEvent $event) use (&$hooksCalled): void {
			$hooksCalled++;
			$this->assertEquals('quota', $event->getFeature());
			$this->assertEquals('23 TB', $event->getValue());
		});

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())
			->method('setValueString')
			->with(
				'foo',
				'files',
				'quota',
				'23 TB'
			);

		/* Overwrite IRootFolder to avoid crash about unknown user */
		$this->overwriteService(IRootFolder::class, $this->createMock(IRootFolder::class));

		$user = new User('foo', $backend, $this->dispatcher, null, $userConfig);
		$user->setQuota('23 TB');

		$this->restoreService(IRootFolder::class);
	}

	public function testGetDefaultUnlimitedQuota(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');

		$config = $this->createMock(IConfig::class);
		$userConfig = $this->createMock(IUserConfig::class);
		$user = new User('foo', $backend, $this->dispatcher, $config, $userConfig);

		$userValueMap = [
			['foo', 'files', 'quota', 'default', 'default'],
		];
		$appValueMap = [
			['files', 'default_quota', 'none', 'none'],
			// allow unlimited quota
			['files', 'allow_unlimited_quota', '1', '1'],
		];
		$userConfig->method('getValueString')
			->willReturnMap($userValueMap);
		$config->method('getAppValue')
			->willReturnMap($appValueMap);

		$this->assertEquals('none', $user->getQuota());
		$this->assertEquals(FileInfo::SPACE_UNLIMITED, $user->getQuotaBytes());
	}

	public function testGetDefaultUnlimitedQuotaForbidden(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$config = $this->createMock(IConfig::class);
		$userConfig = $this->createMock(IUserConfig::class);
		$user = new User('foo', $backend, $this->dispatcher, $config, $userConfig);

		$userValueMap = [
			['foo', 'files', 'quota', 'default', 'default'],
		];
		$appValueMap = [
			['files', 'default_quota', 'none', 'none'],
			// do not allow unlimited quota
			['files', 'allow_unlimited_quota', '1', '0'],
			['files', 'quota_preset', '1 GB, 5 GB, 10 GB', '1 GB, 5 GB, 10 GB'],
			// expect seeing 1 GB used as fallback value
			['files', 'default_quota', '1 GB', '1 GB'],
		];
		$userConfig->method('getValueString')
			->willReturnMap($userValueMap);
		$config->method('getAppValue')
			->willReturnMap($appValueMap);

		$this->assertEquals('1 GB', $user->getQuota());
		$this->assertEquals(1024 * 1024 * 1024, $user->getQuotaBytes());
	}

	public function testSetQuotaAddressNoChange(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->any())
			->method('getValueString')
			->willReturn('23 TB');
		$userConfig->expects($this->never())
			->method('setValueString');

		/* Overwrite IRootFolder to avoid crash about unknown user */
		$this->overwriteService(IRootFolder::class, $this->createMock(IRootFolder::class));

		$user = new User('foo', $backend, $this->dispatcher, null, $userConfig);
		$user->setQuota('23 TB');

		$this->restoreService(IRootFolder::class);
	}

	public function testGetLastLogin(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueInt')
			->willReturnCallback(function ($uid, $app, $key, $default) {
				if ($uid === 'foo' && $app === 'login' && $key === 'lastLogin') {
					return 42;
				} else {
					return $default;
				}
			});

		$user = new User('foo', $backend, $this->dispatcher, null, $userConfig);
		$this->assertSame(42, $user->getLastLogin());
	}

	#[Group('DB')]
	public function testSetEnabled(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);
		$backend->method('getBackendName')->willReturn('foo');

		$config = $this->createMock(IConfig::class);
		$config->expects($this->once())
			->method('setUserValue')
			->with(
				$this->equalTo('foo'),
				$this->equalTo('core'),
				$this->equalTo('enabled'),
				'true'
			);
		/* dav event listener gets the manager list from config */
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects(self::any())
			->method('getValueBool')
			->willReturnCallback(
				fn ($user, $app, $key, $default) => ($key === 'enabled' ? false : $default)
			);

		$user = new User('foo', $backend, $this->dispatcher, $config, $userConfig);
		$user->setEnabled(true);
	}

	public function testSetDisabled(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$config = $this->createMock(IConfig::class);
		$config->expects($this->once())
			->method('setUserValue')
			->with(
				$this->equalTo('foo'),
				$this->equalTo('core'),
				$this->equalTo('enabled'),
				'false'
			);

		$user = $this->getMockBuilder(User::class)
			->setConstructorArgs([
				'foo',
				$backend,
				$this->dispatcher,
				$config,
			])
			->onlyMethods(['isEnabled', 'triggerChange'])
			->getMock();

		$user->expects($this->once())
			->method('isEnabled')
			->willReturn(true);
		$user->expects($this->once())
			->method('triggerChange')
			->with(
				'enabled',
				false
			);

		$user->setEnabled(false);
	}

	public function testSetDisabledAlreadyDisabled(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())
			->method('setUserValue');
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->never())
			->method('setValueBool');

		$user = $this->getMockBuilder(User::class)
			->setConstructorArgs([
				'foo',
				$backend,
				$this->dispatcher,
				$config,
				$userConfig,
			])
			->onlyMethods(['isEnabled', 'triggerChange'])
			->getMock();

		$user->expects($this->once())
			->method('isEnabled')
			->willReturn(false);
		$user->expects($this->never())
			->method('triggerChange');

		$user->setEnabled(false);
	}

	public function testGetEMailAddress(): void {
		$backend = $this->createMock(\Test\Util\User\Dummy::class);

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueString')
			->willReturnCallback(function ($uid, $app, $key, $default) {
				if ($uid === 'foo' && $app === 'settings' && $key === 'email') {
					return 'foo@bar.com';
				} else {
					return $default;
				}
			});

		$user = new User('foo', $backend, $this->dispatcher, null, $userConfig);
		$this->assertSame('foo@bar.com', $user->getEMailAddress());
	}
}
