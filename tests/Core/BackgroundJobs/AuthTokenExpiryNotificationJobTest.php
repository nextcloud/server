<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\BackgroundJobs;

use OC\Authentication\Token\PublicKeyTokenMapper;
use OC\Core\AppInfo\ConfigLexicon;
use OC\Core\BackgroundJobs\AuthTokenExpiryNotificationJob;
use OC\Notification\Notification;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\IConfig;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\RichObjectStrings\IRichTextFormatter;
use OCP\RichObjectStrings\IValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class AuthTokenExpiryNotificationJobTest extends TestCase {
	private const NOW = 1_800_000_000;
	private const HOUR = 60 * 60;
	private const DAY = 24 * self::HOUR;

	public function testNotifiesEachStageOnce(): void {
		$mapper = $this->createMock(PublicKeyTokenMapper::class);
		$mapper->expects($this->once())
			->method('getMaxExpiresBefore')
			->with(self::NOW + 7 * self::DAY)
			->willReturn([
				['id' => 1, 'uid' => 'alice', 'maxExpires' => self::NOW + 3 * self::DAY],
				['id' => 2, 'uid' => 'alice', 'maxExpires' => self::NOW + 2 * self::HOUR],
				['id' => 3, 'uid' => 'alice', 'maxExpires' => self::NOW - self::HOUR],
				['id' => 4, 'uid' => 'carol', 'maxExpires' => self::NOW + 5 * self::DAY],
				['id' => 5, 'uid' => 'dave', 'maxExpires' => self::NOW],
			]);

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValuesByUsers')
			->with('core', ConfigLexicon::AUTH_TOKEN_EXPIRY_NOTIFIED, ValueType::ARRAY)
			->willReturn([
				'alice' => [2 => 'week', 3 => 'expired'],
				'bob' => [9 => 'week'],
				'carol' => [4 => 'week'],
			]);
		$stored = [];
		$userConfig->method('setValueArray')
			->willReturnCallback(function (string $uid, string $app, string $key, array $value) use (&$stored): bool {
				$this->assertSame(['core', ConfigLexicon::AUTH_TOKEN_EXPIRY_NOTIFIED], [$app, $key]);
				$stored[$uid] = $value;
				return true;
			});
		$userConfig->expects($this->once())
			->method('deleteUserConfig')
			->with('bob', 'core', ConfigLexicon::AUTH_TOKEN_EXPIRY_NOTIFIED);

		$notificationManager = $this->createMock(INotificationManager::class);
		$notificationManager->method('createNotification')
			->willReturnCallback(fn () => new Notification($this->createMock(IValidator::class), $this->createMock(IRichTextFormatter::class)));
		$processed = [];
		$notificationManager->method('markProcessed')
			->willReturnCallback(function (INotification $notification) use (&$processed): void {
				$processed[] = $notification->getUser() . '/' . $notification->getObjectId();
			});
		$sent = [];
		$notificationManager->method('notify')
			->willReturnCallback(function (INotification $notification) use (&$sent): void {
				$this->assertSame(['core', 'auth_token'], [$notification->getApp(), $notification->getObjectType()]);
				$sent[] = [$notification->getUser(), $notification->getObjectId(), $notification->getSubject(), $notification->getSubjectParameters()];
			});

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$time->method('getDateTime')->willReturnCallback(fn (string $at) => new \DateTime($at));

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueInt')->with('token_auth_max_lifetime', 0)->willReturn(90 * self::DAY);

		$job = new AuthTokenExpiryNotificationJob($time, $mapper, $userConfig, $notificationManager, $config);
		self::invokePrivate($job, 'run', [null]);

		$this->assertSame([
			['alice', '1', 'auth_token_expiring', ['expires' => self::NOW + 3 * self::DAY]],
			['alice', '2', 'auth_token_expiring', ['expires' => self::NOW + 2 * self::HOUR]],
			['dave', '5', 'auth_token_expired', ['expires' => self::NOW]],
		], $sent);
		$this->assertSame(['alice/1', 'alice/2', 'dave/5'], $processed);
		$this->assertSame([
			'alice' => [1 => 'week', 2 => 'day', 3 => 'expired'],
			'dave' => [5 => 'expired'],
		], $stored);
	}

	public static function dataShortLifetimes(): array {
		return [
			'disabled since, warn as usual' => [0, ['1/auth_token_expiring', '2/auth_token_expiring', '3/auth_token_expired']],
			'longer than a week' => [30 * self::DAY, ['1/auth_token_expiring', '2/auth_token_expiring', '3/auth_token_expired']],
			'a week: a new token would be warned about right away' => [7 * self::DAY, ['2/auth_token_expiring', '3/auth_token_expired']],
			'three days' => [3 * self::DAY, ['2/auth_token_expiring', '3/auth_token_expired']],
			'a day' => [self::DAY, ['3/auth_token_expired']],
			'an hour' => [self::HOUR, ['3/auth_token_expired']],
		];
	}

	/**
	 * A warning period that is not shorter than the lifetime would notify about every new token
	 */
	#[DataProvider('dataShortLifetimes')]
	public function testSkipsWarningsLongerThanTheLifetime(int $maxLifetime, array $expected): void {
		$mapper = $this->createMock(PublicKeyTokenMapper::class);
		$mapper->method('getMaxExpiresBefore')->willReturn([
			['id' => 1, 'uid' => 'alice', 'maxExpires' => self::NOW + 2 * self::DAY],
			['id' => 2, 'uid' => 'alice', 'maxExpires' => self::NOW + 30 * 60],
			['id' => 3, 'uid' => 'alice', 'maxExpires' => self::NOW - 60],
		]);
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValuesByUsers')->willReturn([]);
		$notificationManager = $this->createMock(INotificationManager::class);
		$notificationManager->method('createNotification')
			->willReturnCallback(fn () => new Notification($this->createMock(IValidator::class), $this->createMock(IRichTextFormatter::class)));
		$sent = [];
		$notificationManager->method('notify')
			->willReturnCallback(function (INotification $notification) use (&$sent): void {
				$sent[] = $notification->getObjectId() . '/' . $notification->getSubject();
			});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$time->method('getDateTime')->willReturnCallback(fn (string $at) => new \DateTime($at));
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueInt')->with('token_auth_max_lifetime', 0)->willReturn($maxLifetime);

		$job = new AuthTokenExpiryNotificationJob($time, $mapper, $userConfig, $notificationManager, $config);
		self::invokePrivate($job, 'run', [null]);

		$this->assertSame($expected, $sent);
	}
}
