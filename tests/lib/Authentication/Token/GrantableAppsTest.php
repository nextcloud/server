<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Authentication\Token;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OC\Authentication\Token\GrantableApps;
use OCP\App\IAppManager;
use OCP\Authentication\Token\ITokenScopeProvider;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class GrantableAppsTest extends TestCase {
	public function testEnabledAppsWithoutScopedAppsByName(): void {
		$user = $this->createMock(IUser::class);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('findLanguage')->willReturn('de');
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledAppsForUser')->with($user)->willReturn(['files', 'spreed', 'dav', 'app_api', 'assistant', 'circles', 'deck', 'files_sharing', 'sharing', 'activity']);
		$appManager->method('getAppInfo')->willReturnCallback(static fn (string $app, bool $path, ?string $lang): ?array => $lang === 'de' ? match ($app) {
			'spreed' => ['name' => 'Talk'],
			'circles' => ['name' => 'Teams'],
			'deck' => ['name' => 'Deck'],
			default => null,
		} : null);
		$appManager->method('getAppIcon')->willReturnCallback(static fn (string $app): ?string => $app === 'deck' ? 'deck.svg' : null);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->with('core', 'places/default-app-icon.svg')->willReturn('default.svg');

		$deckScopes = $this->createMock(ITokenScopeProvider::class);
		$deckScopes->method('getScopes')->willReturn([
			['id' => 'cards:read', 'name' => 'Boards and cards'],
			['id' => 'cards:write'],
		]);
		$this->overwriteService('DeckTokenScopes', $deckScopes);
		$talkScopes = $this->createMock(ITokenScopeProvider::class);
		$talkScopes->method('getScopes')->willThrowException(new \RuntimeException());
		$this->overwriteService('TalkTokenScopes', $talkScopes);
		$context = new RegistrationContext($this->createMock(LoggerInterface::class));
		$context->registerTokenScopeProvider('deck', 'DeckTokenScopes');
		$context->registerTokenScopeProvider('spreed', 'TalkTokenScopes');
		$context->registerTokenScopeProvider('files', 'NeverLoaded');
		$coordinator = $this->createMock(Coordinator::class);
		$coordinator->method('getRegistrationContext')->willReturn($context);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$grantableApps = new GrantableApps($appManager, $userSession, $l10nFactory, $urlGenerator, $coordinator, $logger);

		$this->assertSame([
			['id' => 'activity', 'name' => 'activity', 'icon' => 'default.svg', 'scopes' => []],
			['id' => 'deck', 'name' => 'Deck', 'icon' => 'deck.svg', 'scopes' => [['id' => 'deck:cards:read', 'name' => 'Boards and cards']]],
			['id' => 'spreed', 'name' => 'Talk', 'icon' => 'default.svg', 'scopes' => []],
			['id' => 'circles', 'name' => 'Teams', 'icon' => 'default.svg', 'scopes' => []],
		], $grantableApps->entries());
		$this->assertSame(['spreed', 'circles', 'deck', 'activity'], $grantableApps->getAppIds());
	}

	public function testNothingWithoutUser(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$grantableApps = $this->createInstanceWithMocks(GrantableApps::class, ['userSession' => $userSession]);

		$this->assertSame([], $grantableApps->getAppIds());
		$this->assertSame([], $grantableApps->entries());
	}
}
