<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\Tests;

use OCA\Files_Sharing\Config\ConfigLexicon;
use OCA\Files_Sharing\Event\UserShareAccessUpdatedEvent;
use OCA\Files_Sharing\External\Manager as ExternalManager;
use OCA\Files_Sharing\Listener\SharesUpdatedListener;
use OCA\Files_Sharing\Listener\UserHomeSetupListener;
use OCA\Files_Sharing\ShareRecipientUpdater;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\Share\Events\BeforeShareDeletedEvent;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\IManager;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Test\Mock\Config\MockAppConfig;
use Test\Mock\Config\MockUserConfig;
use Test\Traits\UserTrait;

class SharesUpdatedListenerTest extends \Test\TestCase {
	use UserTrait;

	private SharesUpdatedListener $sharesUpdatedListener;
	private ShareRecipientUpdater&MockObject $shareRecipientUpdater;
	private IManager&MockObject $manager;
	private IUserConfig $userConfig;
	private IAppConfig $appConfig;
	private ClockInterface&MockObject $clock;
	private LoggerInterface&MockObject $logger;
	private UserHomeSetupListener $homeSetupListener;
	private $clockFn;

	private int $time = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->shareRecipientUpdater = $this->createMock(ShareRecipientUpdater::class);
		$this->manager = $this->createMock(IManager::class);
		$this->appConfig = new MockAppConfig([
			ConfigLexicon::UPDATE_CUTOFF_TIME => -1,
		]);
		$this->userConfig = new MockUserConfig();
		$this->clock = $this->createMock(ClockInterface::class);
		$this->clockFn = function () {
			return new \DateTimeImmutable("@{$this->time}");
		};
		$this->clock->method('now')
			->willReturnCallback(function () {
				// extra wrapper so we can modify clockFn
				return ($this->clockFn)();
			});
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->homeSetupListener = new UserHomeSetupListener($this->shareRecipientUpdater, $this->userConfig);

		$this->sharesUpdatedListener = new SharesUpdatedListener(
			$this->manager,
			$this->shareRecipientUpdater,
			$this->userConfig,
			$this->clock,
			$this->logger,
			$this->appConfig,
			$this->homeSetupListener,
			$this->createMock(ExternalManager::class),
		);
	}

	public function testShareAdded() {
		$share = $this->createMock(IShare::class);
		$user1 = $this->createUser('user1', '');
		$user2 = $this->createUser('user2', '');

		$this->manager->method('getUsersForShare')
			->willReturn([$user1, $user2]);

		$event = new ShareCreatedEvent($share);

		$this->shareRecipientUpdater
			->expects($this->exactly(2))
			->method('updateForAddedShare')
			->willReturnCallback(function (IUser $user, IShare $eventShare) use ($user1, $user2, $share): void {
				$this->assertContains($user, [$user1, $user2]);
				$this->assertEquals($share, $eventShare);
			});

		$this->sharesUpdatedListener->handle($event);
	}

	public function testShareAddedFilterOwner() {
		$share = $this->createMock(IShare::class);
		$user1 = $this->createUser('user1', '');
		$user2 = $this->createUser('user2', '');
		$share->method('getSharedBy')
			->willReturn($user1->getUID());

		$this->manager->method('getUsersForShare')
			->willReturn([$user1, $user2]);

		$event = new ShareCreatedEvent($share);

		$this->shareRecipientUpdater
			->expects($this->exactly(1))
			->method('updateForAddedShare')
			->willReturnCallback(function (IUser $user, IShare $eventShare) use ($user2, $share): void {
				$this->assertEquals($user, $user2);
				$this->assertEquals($share, $eventShare);
			});

		$this->sharesUpdatedListener->handle($event);
	}

	public function testShareAddedSkipsUnresolvableUser(): void {
		$share = $this->createMock(IShare::class);
		$user1 = $this->createUser('user1', '');
		$user2 = $this->createUser('user2', '');

		$this->manager->method('getUsersForShare')
			->willReturn([$user1, $user2]);

		$event = new ShareCreatedEvent($share);

		// user1 is an orphaned recipient that no backend can resolve
		$this->shareRecipientUpdater
			->expects($this->exactly(2))
			->method('updateForAddedShare')
			->willReturnCallback(function (IUser $user) use ($user1): void {
				if ($user === $user1) {
					throw new UserNotFoundException('Backends provided no user object');
				}
			});

		// the failure is logged, not thrown
		$this->logger->expects($this->once())->method('debug');

		// must not throw: user2 is still processed
		$this->sharesUpdatedListener->handle($event);
	}

	public function testHomeSetupListenerIsRestoredAfterFailure(): void {
		$user = $this->createUser('user1', '');
		$this->shareRecipientUpdater->method('updateForUser')
			->willThrowException(new \RuntimeException('update failed'));

		try {
			$this->sharesUpdatedListener->handle(new UserShareAccessUpdatedEvent([$user]));
			$this->fail('The exception should not be swallowed');
		} catch (\RuntimeException $e) {
			$this->assertSame('update failed', $e->getMessage());
		}

		$this->assertFalse($this->homeSetupListener->setDisabled(false));
	}

	public function testShareAccessUpdated() {
		$user1 = $this->createUser('user1', '');
		$user2 = $this->createUser('user2', '');

		$event = new UserShareAccessUpdatedEvent([$user1, $user2]);

		$this->shareRecipientUpdater
			->expects($this->exactly(2))
			->method('updateForUser')
			->willReturnCallback(function (IUser $user) use ($user1, $user2): void {
				$this->assertContains($user, [$user1, $user2]);
			});

		$this->sharesUpdatedListener->handle($event);
	}

	public function testShareDeleted() {
		$share = $this->createMock(IShare::class);
		$user1 = $this->createUser('user1', '');
		$user2 = $this->createUser('user2', '');

		$this->manager->method('getUsersForShare')
			->willReturn([$user1, $user2]);

		$event = new BeforeShareDeletedEvent($share);

		$this->shareRecipientUpdater
			->expects($this->exactly(2))
			->method('updateForDeletedShare')
			->willReturnCallback(function (IUser $user) use ($user1, $user2, $share): void {
				$this->assertContains($user, [$user1, $user2]);
			});

		$this->sharesUpdatedListener->handle($event);
	}

	public static function shareMarkAfterTimeProvider(): array {
		// note that each user will take exactly 1s in this test
		return [
			[0, 0],
			[0.9, 1],
			[1.1, 2],
			[-1, 2],
		];
	}

	public function testCutoffSpansMultipleHandleInvocations(): void {
		$share = $this->createMock(IShare::class);
		$user1 = $this->createUser('user1', '');

		$this->manager->method('getUsersForShare')
			->willReturn([$user1]);

		$event = new ShareCreatedEvent($share);
		$this->sharesUpdatedListener->setCutOffMarkTime(4);

		// First handle at t=0: firstRun=0, elapsed=0 < 0.5 → callback runs
		$this->shareRecipientUpdater
			->expects($this->exactly(2))
			->method('updateForAddedShare');

		$this->assertFalse(
			$this->userConfig->getValueBool($user1->getUID(), 'files_sharing', ConfigLexicon::USER_NEEDS_SHARE_REFRESH)
		);

		$this->sharesUpdatedListener->handle($event);
		$this->time = 1;
		$this->sharesUpdatedListener->handle($event);
		$this->time = 4;
		$this->sharesUpdatedListener->handle($event);

		$this->assertTrue(
			$this->userConfig->getValueBool($user1->getUID(), 'files_sharing', ConfigLexicon::USER_NEEDS_SHARE_REFRESH)
		);
	}

	#[DataProvider('shareMarkAfterTimeProvider')]
	public function testShareMarkAfterTime(float $cutOff, int $expectedCount) {
		$share = $this->createMock(IShare::class);
		$user1 = $this->createUser('user1', '');
		$user2 = $this->createUser('user2', '');

		$this->manager->method('getUsersForShare')
			->willReturn([$user1, $user2]);

		$event = new ShareCreatedEvent($share);

		$this->sharesUpdatedListener->setCutOffMarkTime($cutOff);
		$time = 0;
		$this->clockFn = function () use (&$time) {
			$time++;
			return new \DateTimeImmutable('@' . $time);
		};

		$this->shareRecipientUpdater
			->expects($this->exactly($expectedCount))
			->method('updateForAddedShare');

		$this->sharesUpdatedListener->handle($event);

		$this->assertEquals($expectedCount < 1, $this->userConfig->getValueBool($user1->getUID(), 'files_sharing', ConfigLexicon::USER_NEEDS_SHARE_REFRESH));
		$this->assertEquals($expectedCount < 2, $this->userConfig->getValueBool($user2->getUID(), 'files_sharing', ConfigLexicon::USER_NEEDS_SHARE_REFRESH));
	}
}
