<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Notification;

use OC\Authentication\Exceptions\ExpiredTokenException;
use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\PublicKeyToken;
use OC\Core\Notification\CoreNotifier;
use OC\Notification\Notification;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\RichObjectStrings\IRichTextFormatter;
use OCP\RichObjectStrings\IValidator;
use Test\TestCase;

class CoreNotifierTest extends TestCase {
	public function testPrepareCodeIntegrityChanged(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10n->method('n')->willReturnCallback(
			fn (string $singular, string $plural, int $count, array $parameters = []): string
				=> vsprintf(str_replace('%n', (string)$count, $count === 1 ? $singular : $plural), $parameters)
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->with('core', 'de')->willReturn($l10n);

		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')
			->with('settings.AdminSettings.index', ['section' => 'overview'])
			->willReturn('https://cloud.example.com/settings/admin/overview');
		$url->method('getAbsoluteURL')->willReturn('https://cloud.example.com/core/img/actions/error.svg');

		$notification = new Notification($this->createMock(IValidator::class), $this->createMock(IRichTextFormatter::class));
		$notification->setApp('core')
			->setSubject('code_integrity_changed', ['files' => 1, 'unverified' => ['core']]);

		$notifier = new CoreNotifier(
			$this->createMock(IConfig::class),
			$factory,
			$url,
			$this->createMock(IProvider::class),
			$this->createMock(IDateTimeFormatter::class),
			$this->createMock(IDateTimeZone::class),
		);
		$notifier->prepare($notification, 'de');

		$this->assertSame('The code integrity check result has changed', $notification->getParsedSubject());
		$this->assertSame(
			"1 file does not match the signed release. It may have been modified or added without authorization.\n"
			. "1 component could not be verified because its signature is missing or invalid: core\n"
			. 'Review the results in the administration overview.',
			$notification->getParsedMessage(),
		);
		$this->assertSame('https://cloud.example.com/settings/admin/overview', $notification->getLink());
	}

	public function testPrepareAuthTokenExpiring(): void {
		$token = $this->createToken('alice');
		$tokenProvider = $this->createMock(IProvider::class);
		$tokenProvider->method('getTokenById')->with(42)->willReturn($token);
		$timeZone = new \DateTimeZone('Europe/Berlin');
		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->method('getTimeZone')->with(1_800_000_000, 'alice')->willReturn($timeZone);
		$dateTimeFormatter = $this->createMock(IDateTimeFormatter::class);
		$dateTimeFormatter->method('formatDateTime')
			->with(1_800_000_000, 'long', 'short', $timeZone, $this->anything())
			->willReturn('January 15, 2027, 9:00 AM');

		$notification = $this->createAuthTokenNotification('alice', 'auth_token_expiring');
		$this->createNotifier($tokenProvider, $dateTimeFormatter, $dateTimeZone)->prepare($notification, 'de');

		$this->assertSame('Your app password "Desktop client" expires soon', $notification->getParsedSubject());
		$this->assertSame('It stops working on January 15, 2027, 9:00 AM. To keep the device connected, log in again from it.', $notification->getParsedMessage());
		$this->assertSame('https://cloud.example.com/settings/user/security', $notification->getLink());
	}

	public function testPrepareAuthTokenExpired(): void {
		$token = $this->createToken('alice');
		$tokenProvider = $this->createMock(IProvider::class);
		$tokenProvider->method('getTokenById')->willThrowException(new ExpiredTokenException($token));

		$notification = $this->createAuthTokenNotification('alice', 'auth_token_expired');
		$this->createNotifier($tokenProvider)->prepare($notification, 'de');

		$this->assertSame('Your app password "Desktop client" has expired', $notification->getParsedSubject());
	}

	public function testPrepareAuthTokenDeleted(): void {
		$tokenProvider = $this->createMock(IProvider::class);
		$tokenProvider->method('getTokenById')->willThrowException(new InvalidTokenException());

		$this->expectException(AlreadyProcessedException::class);
		$this->createNotifier($tokenProvider)->prepare($this->createAuthTokenNotification('alice', 'auth_token_expired'), 'de');
	}

	public function testPrepareAuthTokenOfAnotherUser(): void {
		$tokenProvider = $this->createMock(IProvider::class);
		$tokenProvider->method('getTokenById')->willReturn($this->createToken('bob'));

		$this->expectException(AlreadyProcessedException::class);
		$this->createNotifier($tokenProvider)->prepare($this->createAuthTokenNotification('alice', 'auth_token_expired'), 'de');
	}

	private function createToken(string $uid): PublicKeyToken {
		$token = new PublicKeyToken();
		$token->setUid($uid);
		$token->setName('Desktop client');
		return $token;
	}

	private function createAuthTokenNotification(string $uid, string $subject): Notification {
		$notification = new Notification($this->createMock(IValidator::class), $this->createMock(IRichTextFormatter::class));
		$notification->setApp('core')
			->setUser($uid)
			->setObject('auth_token', '42')
			->setSubject($subject, ['expires' => 1_800_000_000]);
		return $notification;
	}

	private function createNotifier(IProvider $tokenProvider, ?IDateTimeFormatter $dateTimeFormatter = null, ?IDateTimeZone $dateTimeZone = null): CoreNotifier {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->with('core', 'de')->willReturn($l10n);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')
			->with('settings.PersonalSettings.index', ['section' => 'security'])
			->willReturn('https://cloud.example.com/settings/user/security');
		$url->method('getAbsoluteURL')->willReturn('https://cloud.example.com/core/img/actions/password.svg');

		return new CoreNotifier(
			$this->createMock(IConfig::class),
			$factory,
			$url,
			$tokenProvider,
			$dateTimeFormatter ?? $this->createMock(IDateTimeFormatter::class),
			$dateTimeZone ?? $this->createMock(IDateTimeZone::class),
		);
	}
}
