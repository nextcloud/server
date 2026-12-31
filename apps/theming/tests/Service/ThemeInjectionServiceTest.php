<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Service;

use OCA\Theming\Service\ThemeInjectionService;
use OCA\Theming\Service\ThemesService;
use OCA\Theming\Service\ThemeStylesheetService;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class ThemeInjectionServiceTest extends TestCase {
	private bool $incognitoMode = false;
	private ?IUser $activeUser = null;
	private array $headers = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->headers = \OC_Util::$headers;
	}

	#[\Override]
	protected function tearDown(): void {
		\OC_Util::$headers = $this->headers;
		self::invokePrivate(new Util(), 'needUpgradeCache', [null]);
		parent::tearDown();
	}

	private function createUser(string $userId): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		return $user;
	}

	private function injectHeaders(IUserSession $userSession, ?string $sessionUserId, string $expectedVersion): void {
		$session = $this->createMock(ISession::class);
		$session->method('get')->with('user_id')->willReturn($sessionUserId);

		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback($this->createUser(...));

		$themeStylesheetService = $this->createMock(ThemeStylesheetService::class);
		$themeStylesheetService->method('getCombinedCssHash')
			->willReturnCallback(fn (): string => $this->incognitoMode ? 'guest' : ($this->activeUser?->getUID() ?? 'guest'));

		$themesService = $this->createMock(ThemesService::class);
		$themesService->method('getThemes')->willReturn([]);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->expects($this->once())
			->method('linkToRoute')
			->with('theming.Theming.getCombinedStylesheet', ['v' => $expectedVersion])
			->willReturn('/apps/theming/themes/combined.css?v=' . $expectedVersion);

		$service = new ThemeInjectionService($urlGenerator, $themesService, $themeStylesheetService, $userSession, $session, $userManager);
		$service->injectHeaders();
	}

	public static function dataStylesheetVersion(): array {
		return [
			'regular page' => [false, 'alice', 'alice', 'alice'],
			'page in incognito mode' => [true, 'alice', 'alice', 'alice'],
			'page of a guest' => [false, null, null, 'guest'],
			'page that a guest gets for another user' => [false, 'owner', null, 'guest'],
			'page that a user gets for another user' => [false, 'owner', 'alice', 'alice'],
		];
	}

	#[DataProvider('dataStylesheetVersion')]
	public function testStylesheetVersionIsTheOneOfTheSession(bool $incognitoMode, ?string $activeUserId, ?string $sessionUserId, string $expectedVersion): void {
		self::invokePrivate(new Util(), 'needUpgradeCache', [false]);
		$activeUser = $activeUserId === null ? null : $this->createUser($activeUserId);
		$this->incognitoMode = $incognitoMode;
		$this->activeUser = $activeUser;

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('isIncognitoMode')->willReturnCallback(fn (): bool => $this->incognitoMode);
		$userSession->method('setIncognitoMode')->willReturnCallback(function (bool $mode): void {
			$this->incognitoMode = $mode;
		});
		$userSession->method('getUser')->willReturnCallback(fn (): ?IUser => $this->incognitoMode ? null : $this->activeUser);
		$userSession->method('setVolatileActiveUser')->willReturnCallback(function (?IUser $user): void {
			$this->activeUser = $user;
		});

		$this->injectHeaders($userSession, $sessionUserId, $expectedVersion);

		$this->assertSame($incognitoMode, $this->incognitoMode);
		$this->assertSame($activeUser, $this->activeUser);
	}

	public function testSessionIsIgnoredWhileAnUpgradeIsPending(): void {
		self::invokePrivate(new Util(), 'needUpgradeCache', [true]);
		$this->incognitoMode = true;

		$userSession = $this->createMock(IUserSession::class);
		$userSession->expects($this->never())->method('setIncognitoMode');
		$userSession->expects($this->never())->method('getUser');

		$this->injectHeaders($userSession, 'alice', 'guest');
	}
}
