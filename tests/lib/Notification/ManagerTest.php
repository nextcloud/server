<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Test\Notification;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OC\AppFramework\Bootstrap\ServiceRegistration;
use OC\Notification\Manager;
use OCP\DB\Exception as DBException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lockdown\ILockdownManager;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IApp;
use OCP\Notification\IBulkApp;
use OCP\Notification\IDeferrableApp;
use OCP\Notification\IManager;
use OCP\Notification\IncompleteNotificationException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\InvalidValueException;
use OCP\RichObjectStrings\IRichTextFormatter;
use OCP\RichObjectStrings\IValidator;
use OCP\Support\Subscription\IRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ManagerTest extends TestCase {
	/** @var IManager */
	protected $manager;
	/** @var ICache|MockObject */
	protected $cache;
	/** @var RegistrationContext|MockObject */
	protected $registrationContext;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->cache = $this->createMock(ICache::class);
		$this->manager = $this->createInstanceWithMocks(Manager::class);
		$this->getAutoMock(ICacheFactory::class)->method('createDistributed')
			->with('notifications')
			->willReturn($this->cache);

		$this->registrationContext = $this->createMock(RegistrationContext::class);
		$this->getAutoMock(Coordinator::class)->method('getRegistrationContext')
			->willReturn($this->registrationContext);
	}

	public function testRegisterApp(): void {
		$this->assertEquals([], self::invokePrivate($this->manager, 'getApps'));

		$this->manager->registerApp(DummyApp::class);

		$this->assertCount(1, self::invokePrivate($this->manager, 'getApps'));
		$this->assertCount(1, self::invokePrivate($this->manager, 'getApps'));

		$this->manager->registerApp(DummyApp::class);

		$this->assertCount(2, self::invokePrivate($this->manager, 'getApps'));
	}

	public function testRegisterAppInvalid(): void {
		$this->manager->registerApp(DummyNotifier::class);

		$this->getAutoMock(LoggerInterface::class)->expects($this->once())
			->method('error');
		self::invokePrivate($this->manager, 'getApps');
	}

	public function testRegisterNotifier(): void {
		$this->assertEquals([], self::invokePrivate($this->manager, 'getNotifiers'));

		$this->manager->registerNotifierService(DummyNotifier::class);

		$this->assertCount(1, self::invokePrivate($this->manager, 'getNotifiers'));
		$this->assertCount(1, self::invokePrivate($this->manager, 'getNotifiers'));

		$this->manager->registerNotifierService(DummyNotifier::class);

		$this->assertCount(2, self::invokePrivate($this->manager, 'getNotifiers'));
	}

	public function testRegisterNotifierBootstrap(): void {
		$this->registrationContext->method('getNotifierServices')
			->willReturn([
				new ServiceRegistration('app', DummyNotifier::class),
			]);

		$this->assertCount(1, self::invokePrivate($this->manager, 'getNotifiers'));
		$this->assertCount(1, self::invokePrivate($this->manager, 'getNotifiers'));
	}

	public function testRegisterNotifierInvalid(): void {
		$this->manager->registerNotifierService(DummyApp::class);

		$this->getAutoMock(LoggerInterface::class)->expects($this->once())
			->method('error');
		self::invokePrivate($this->manager, 'getNotifiers');
	}

	public function testCreateNotification(): void {
		$action = $this->manager->createNotification();
		$this->assertInstanceOf(INotification::class, $action);
	}

	public function testNotify(): void {
		/** @var INotification|MockObject $notification */
		$notification = $this->getMockBuilder(INotification::class)
			->disableOriginalConstructor()
			->getMock();
		$notification->expects($this->once())
			->method('isValid')
			->willReturn(true);

		$manager = $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->getAutoMock(IValidator::class),
				$this->getAutoMock(IUserManager::class),
				$this->getAutoMock(ICacheFactory::class),
				$this->getAutoMock(IRegistry::class),
				$this->getAutoMock(LoggerInterface::class),
				$this->getAutoMock(Coordinator::class),
				$this->getAutoMock(IRichTextFormatter::class),
				$this->getAutoMock(ILockdownManager::class),
				$this->getAutoMock(IDBConnection::class),
			])
			->onlyMethods(['getApps'])
			->getMock();

		$manager->expects($this->once())
			->method('getApps')
			->willReturn([]);

		$manager->notify($notification);
	}

	public function testNotifyInvalid(): void {
		$this->expectException(\InvalidArgumentException::class);

		/** @var INotification|MockObject $notification */
		$notification = $this->getMockBuilder(INotification::class)
			->disableOriginalConstructor()
			->getMock();
		$notification->expects($this->once())
			->method('isValid')
			->willReturn(false);

		$manager = $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->getAutoMock(IValidator::class),
				$this->getAutoMock(IUserManager::class),
				$this->getAutoMock(ICacheFactory::class),
				$this->getAutoMock(IRegistry::class),
				$this->getAutoMock(LoggerInterface::class),
				$this->getAutoMock(Coordinator::class),
				$this->getAutoMock(IRichTextFormatter::class),
				$this->getAutoMock(ILockdownManager::class),
				$this->getAutoMock(IDBConnection::class),
			])
			->onlyMethods(['getApps'])
			->getMock();

		$manager->expects($this->never())
			->method('getApps');

		$manager->notify($notification);
	}

	/**
	 * @param IApp[] $apps
	 */
	private function getManagerWithApps(array $apps): Manager&MockObject {
		$manager = $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->getAutoMock(IValidator::class),
				$this->getAutoMock(IUserManager::class),
				$this->getAutoMock(ICacheFactory::class),
				$this->getAutoMock(IRegistry::class),
				$this->getAutoMock(LoggerInterface::class),
				$this->getAutoMock(Coordinator::class),
				$this->getAutoMock(IRichTextFormatter::class),
				$this->getAutoMock(ILockdownManager::class),
				$this->getAutoMock(IDBConnection::class),
			])
			->onlyMethods(['getApps'])
			->getMock();
		$manager->method('getApps')
			->willReturn($apps);
		return $manager;
	}

	private function getValidNotification(): INotification {
		return $this->manager->createNotification()
			->setApp('test')
			->setDateTime(new \DateTime())
			->setObject('type', 'id')
			->setSubject('subject');
	}

	public function testNotifyUsers(): void {
		$bulkApp = $this->createMock(IBulkApp::class);
		$bulkApp->expects($this->never())
			->method('notify');
		$bulkApp->expects($this->once())
			->method('notifyUsers')
			->with($this->anything(), ['user1', '2', 'user3'])
			->willReturnCallback(static function (INotification $notification): void {
				$notification->setUser('other')->setSubject('other');
			});

		$notified = [];
		$app = $this->createMock(IApp::class);
		$app->expects($this->exactly(3))
			->method('notify')
			->willReturnCallback(function (INotification $notification) use (&$notified): void {
				$notified[] = $notification->getUser();
				$this->assertSame('subject', $notification->getSubject());
				if ($notification->getUser() === 'user1') {
					throw new IncompleteNotificationException();
				}
			});

		$notification = $this->getValidNotification();
		$this->getManagerWithApps([$bulkApp, $app])->notifyUsers($notification, ['user1', '2', 'user1', 'user3']);

		$this->assertSame(['user1', '2', 'user3'], $notified);
		$this->assertSame('', $notification->getUser());
	}

	public static function dataNotifyUsersBulkAppThrows(): array {
		return [
			'incomplete for the app' => [new IncompleteNotificationException(), 0],
			'not handled by the app' => [new InvalidValueException('user'), 1],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataNotifyUsersBulkAppThrows')]
	public function testNotifyUsersBulkAppThrows(\InvalidArgumentException $exception, int $expectedErrors): void {
		$bulkApp = $this->createMock(IBulkApp::class);
		$bulkApp->method('notifyUsers')
			->willThrowException($exception);
		$app = $this->createMock(IApp::class);
		$app->expects($this->exactly(2))
			->method('notify');
		$this->getAutoMock(LoggerInterface::class)->expects($this->exactly($expectedErrors))
			->method('error');

		$this->getManagerWithApps([$bulkApp, $app])->notifyUsers($this->getValidNotification(), ['user1', 'user2']);
	}

	public static function dataNotifyUsersDefer(): array {
		return [
			'not deferred by the caller' => [false, 1],
			'deferred by the caller' => [true, 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataNotifyUsersDefer')]
	public function testNotifyUsersDefer(bool $alreadyDeferring, int $expectedFlushes): void {
		$app = $this->createMock(IDeferrableApp::class);
		$app->method('notify')
			->willThrowException(new \RuntimeException());
		$app->expects($this->exactly($expectedFlushes))
			->method('flush');

		$manager = $this->getManagerWithApps([$app]);
		if ($alreadyDeferring) {
			$manager->defer();
		}

		$this->expectException(\RuntimeException::class);
		$manager->notifyUsers($this->getValidNotification(), ['user1']);
	}

	public static function dataFlushFailure(): array {
		return [
			'other failure' => [new \RuntimeException(), false],
			'other failure in a transaction' => [new \RuntimeException(), true],
			'database failure' => [new DBException(), false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataFlushFailure')]
	public function testFlushFailure(\Exception $exception, bool $inTransaction): void {
		$this->getAutoMock(IDBConnection::class)->method('inTransaction')
			->willReturn($inTransaction);
		$app = $this->createMock(IDeferrableApp::class);
		$app->expects($this->once())
			->method('flush');
		$failingApp = $this->createMock(IDeferrableApp::class);
		$failingApp->expects($this->once())
			->method('flush')
			->willThrowException($exception);
		$this->getAutoMock(LoggerInterface::class)->expects($this->once())
			->method('error');

		$manager = $this->getManagerWithApps([$app, $failingApp]);
		$this->assertTrue($manager->defer());
		$manager->flush();
		$this->assertTrue($manager->defer());
	}

	public function testFlushDatabaseFailureInTransaction(): void {
		$this->getAutoMock(IDBConnection::class)->method('inTransaction')
			->willReturn(true);
		$exception = new DBException();
		$app = $this->createMock(IDeferrableApp::class);
		$app->method('flush')
			->willThrowException($exception);

		$manager = $this->getManagerWithApps([$app]);
		$this->assertTrue($manager->defer());
		try {
			$manager->flush();
			$this->fail('The database failure was not passed on');
		} catch (DBException $e) {
			$this->assertSame($exception, $e);
		}
		$this->assertTrue($manager->defer());
	}

	public function testNotifyUsersNobody(): void {
		$app = $this->createMock(IBulkApp::class);
		$app->expects($this->never())
			->method('notifyUsers');

		$this->getManagerWithApps([$app])->notifyUsers($this->getValidNotification(), []);
	}

	public static function dataNotifyUsersInvalid(): array {
		return [
			'incomplete notification' => ['', ['user1'], IncompleteNotificationException::class],
			'invalid user' => ['subject', ['user1', ''], InvalidValueException::class],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataNotifyUsersInvalid')]
	public function testNotifyUsersInvalid(string $subject, array $userIds, string $exception): void {
		$app = $this->createMock(IApp::class);
		$app->expects($this->never())
			->method('notify');

		$notification = $this->manager->createNotification()
			->setApp('test')
			->setDateTime(new \DateTime())
			->setObject('type', 'id');
		if ($subject !== '') {
			$notification->setSubject($subject);
		}

		$this->expectException($exception);
		$this->getManagerWithApps([$app])->notifyUsers($notification, $userIds);
	}

	public function testMarkProcessed(): void {
		/** @var INotification|MockObject $notification */
		$notification = $this->getMockBuilder(INotification::class)
			->disableOriginalConstructor()
			->getMock();

		$manager = $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->getAutoMock(IValidator::class),
				$this->getAutoMock(IUserManager::class),
				$this->getAutoMock(ICacheFactory::class),
				$this->getAutoMock(IRegistry::class),
				$this->getAutoMock(LoggerInterface::class),
				$this->getAutoMock(Coordinator::class),
				$this->getAutoMock(IRichTextFormatter::class),
				$this->getAutoMock(ILockdownManager::class),
				$this->getAutoMock(IDBConnection::class),
			])
			->onlyMethods(['getApps'])
			->getMock();

		$manager->expects($this->once())
			->method('getApps')
			->willReturn([]);

		$manager->markProcessed($notification);
	}

	public function testGetCount(): void {
		/** @var INotification|MockObject $notification */
		$notification = $this->getMockBuilder(INotification::class)
			->disableOriginalConstructor()
			->getMock();

		$manager = $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->getAutoMock(IValidator::class),
				$this->getAutoMock(IUserManager::class),
				$this->getAutoMock(ICacheFactory::class),
				$this->getAutoMock(IRegistry::class),
				$this->getAutoMock(LoggerInterface::class),
				$this->getAutoMock(Coordinator::class),
				$this->getAutoMock(IRichTextFormatter::class),
				$this->getAutoMock(ILockdownManager::class),
				$this->getAutoMock(IDBConnection::class),
			])
			->onlyMethods(['getApps'])
			->getMock();

		$manager->expects($this->once())
			->method('getApps')
			->willReturn([]);

		$manager->getCount($notification);
	}

	public static function dataIsFairUseOfFreePushService(): array {
		return [
			[true, 999, true],
			[true, 1000, true],
			[false, 999, true],
			[false, 1000, false],
		];
	}

	/**
	 * @param bool $hasValidSubscription
	 * @param int $userCount
	 * @param bool $isFair
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataIsFairUseOfFreePushService')]
	public function testIsFairUseOfFreePushService(bool $hasValidSubscription, int $userCount, bool $isFair): void {
		$this->getAutoMock(IRegistry::class)->method('delegateHasValidSubscription')
			->willReturn($hasValidSubscription);

		$this->getAutoMock(IUserManager::class)->method('countSeenUsers')
			->willReturn($userCount);

		$this->assertSame($isFair, $this->manager->isFairUseOfFreePushService());
	}

	public static function dataPrepareAlreadyProcessed(): array {
		return [
			'file access' => [true, 1],
			'no file access' => [false, 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataPrepareAlreadyProcessed')]
	public function testPrepareAlreadyProcessed(bool $canAccessFilesystem, int $markProcessed): void {
		$notification = $this->createMock(INotification::class);
		$notifier = $this->createMock(INotifier::class);
		$notifier->method('prepare')
			->willThrowException(new AlreadyProcessedException());
		$this->getAutoMock(ILockdownManager::class)->method('canAccessFilesystem')
			->willReturn($canAccessFilesystem);

		$manager = $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->getAutoMock(IValidator::class),
				$this->getAutoMock(IUserManager::class),
				$this->getAutoMock(ICacheFactory::class),
				$this->getAutoMock(IRegistry::class),
				$this->getAutoMock(LoggerInterface::class),
				$this->getAutoMock(Coordinator::class),
				$this->getAutoMock(IRichTextFormatter::class),
				$this->getAutoMock(ILockdownManager::class),
				$this->getAutoMock(IDBConnection::class),
			])
			->onlyMethods(['getNotifiers', 'markProcessed'])
			->getMock();
		$manager->method('getNotifiers')
			->willReturn([$notifier]);
		$manager->expects($this->exactly($markProcessed))
			->method('markProcessed')
			->with($notification);

		$this->expectException(AlreadyProcessedException::class);
		$manager->prepare($notification, 'en');
	}
}
