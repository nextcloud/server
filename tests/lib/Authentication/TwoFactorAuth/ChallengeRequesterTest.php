<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Authentication\TwoFactorAuth;

use OC\Authentication\Token\IProvider as TokenProvider;
use OC\Authentication\TwoFactorAuth\ChallengeRequester;
use OC\Authentication\TwoFactorAuth\Manager;
use OC\Authentication\TwoFactorAuth\ProviderSet;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IToken;
use OCP\Authentication\TwoFactorAuth\IProvider;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Session\Exceptions\SessionNotAvailableException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Test\TestCase;

final class ChallengeRequesterTest extends TestCase {
	private Manager&MockObject $manager;
	private ISession&MockObject $session;
	private ContainerInterface&MockObject $container;
	private IURLGenerator&MockObject $urlGenerator;
	private IUserSession&MockObject $userSession;
	private TokenProvider&MockObject $tokenProvider;
	private IUser&MockObject $user;
	private ChallengeRequester $requester;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(Manager::class);
		$this->session = $this->createMock(ISession::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->tokenProvider = $this->createMock(TokenProvider::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
		$this->requester = new ChallengeRequester($this->container, $this->urlGenerator, $this->userSession, $this->tokenProvider);
	}

	private function withSession(
		?string $sessionUid = 'alice',
		bool $appPassword = false,
		bool $appApi = false,
		bool $hasProvider = true,
		bool $enforced = false,
		bool $pending = false,
		?string $tokenUid = 'alice',
		bool $remembered = false,
		bool $hasId = true,
		bool $replaced = false,
		bool $revoked = false,
	): void {
		$sessionUser = null;
		if ($sessionUid !== null) {
			$sessionUser = $this->createMock(IUser::class);
			$sessionUser->method('getUID')->willReturn($sessionUid);
		}
		$this->userSession->method('getUser')->willReturn($sessionUser);
		$this->container->method('get')->willReturnMap([
			[ISession::class, $this->session],
			[Manager::class, $this->manager],
		]);
		$this->session->method('exists')
			->willReturnCallback(static fn (string $key): bool => match ($key) {
				'app_password' => $appPassword,
				Manager::SESSION_UID_KEY => $pending,
				default => false,
			});
		$this->session->method('get')
			->willReturnCallback(static fn (string $key): mixed => $key === 'app_api' ? $appApi : null);
		if ($hasId) {
			$id = 'session-id';
			$this->session->method('getId')
				->willReturnCallback(static function () use (&$id): string {
					return $id;
				});
			if ($replaced) {
				$this->session->method('reopen')
					->willReturnCallback(static function () use (&$id): bool {
						$id = 'fresh-session-id';
						return true;
					});
			}
		} else {
			$this->session->method('getId')->willThrowException(new SessionNotAvailableException());
		}
		if ($tokenUid === null) {
			$this->tokenProvider->method('getToken')
				->with('session-id')
				->willThrowException(new InvalidTokenException());
		} else {
			$token = $this->createMock(IToken::class);
			$token->method('getUID')->willReturn($tokenUid);
			$token->method('getRemember')->willReturn($remembered ? IToken::REMEMBER : IToken::DO_NOT_REMEMBER);
			$lookups = 0;
			$this->tokenProvider->method('getToken')
				->with('session-id')
				->willReturnCallback(static function () use (&$lookups, $token, $revoked): IToken {
					if ($revoked && $lookups++ > 0) {
						throw new InvalidTokenException();
					}
					return $token;
				});
		}
		$this->manager->method('isTwoFactorAuthenticated')
			->with($this->user)
			->willReturn($hasProvider || $enforced);
		$this->manager->method('getProviderSet')
			->with($this->user)
			->willReturn(new ProviderSet($hasProvider ? [$this->createMock(IProvider::class)] : [], false));
	}

	public static function dataIsAvailable(): array {
		return [
			'second factor' => [[], true],
			'no second factor' => [['hasProvider' => false], false],
			'enforced, but no second factor set up' => [['hasProvider' => false, 'enforced' => true], false],
			'app password session' => [['appPassword' => true], false],
			'AppAPI session' => [['appApi' => true], false],
			'session of another user' => [['sessionUid' => 'bob'], false],
			'impersonated by another user' => [['tokenUid' => 'admin'], false],
			'no session token' => [['tokenUid' => null], false],
			'session without an ID' => [['hasId' => false], false],
			'no user in the session' => [['sessionUid' => null], false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataIsAvailable')]
	public function testIsAvailable(array $session, bool $expected): void {
		$this->withSession(...$session);

		$this->assertSame($expected, $this->requester->isAvailable($this->user));
	}

	public function testIsAvailableLooksNothingUpBeforeTheSessionHasItsUser(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->container->expects($this->never())
			->method('get');

		$this->assertFalse($this->requester->isAvailable($this->user));
	}

	public static function dataSessionState(): array {
		return [
			'closed session' => [true, ['prepareTwoFactorLogin', 'close', 'regenerateId', 'close']],
			'session opened by the caller' => [false, ['prepareTwoFactorLogin', 'close', 'regenerateId']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSessionState')]
	public function testRequestChallengeMarksTheSessionAndReturnsTheChallengeUrl(bool $reopened, array $expectedCalls): void {
		$this->withSession();
		$calls = [];
		$this->session->method('reopen')->willReturn($reopened);
		$this->session->method('close')
			->willReturnCallback(static function () use (&$calls): void {
				$calls[] = 'close';
			});
		$this->session->expects($this->once())
			->method('regenerateId')
			->with(true, true)
			->willReturnCallback(static function () use (&$calls): void {
				$calls[] = 'regenerateId';
			});
		$this->session->expects($this->once())
			->method('remove')
			->with(Manager::SESSION_UID_DONE);
		$this->manager->expects($this->once())
			->method('prepareTwoFactorLogin')
			->with($this->user, false)
			->willReturnCallback(static function () use (&$calls): void {
				$calls[] = 'prepareTwoFactorLogin';
			});
		$this->urlGenerator->expects($this->once())
			->method('linkToRoute')
			->with('core.TwoFactorChallenge.selectChallenge', ['redirect_url' => '/apps/settings/user/security'])
			->willReturn('/index.php/login/selectchallenge?redirect_url=%2Fapps%2Fsettings%2Fuser%2Fsecurity');

		$this->assertSame(
			'/index.php/login/selectchallenge?redirect_url=%2Fapps%2Fsettings%2Fuser%2Fsecurity',
			$this->requester->requestChallenge($this->user, '/apps/settings/user/security'),
		);
		$this->assertSame($expectedCalls, $calls);
	}

	public function testRequestChallengeKeepsARememberedSessionRemembered(): void {
		$this->withSession(remembered: true);
		$this->manager->expects($this->once())
			->method('prepareTwoFactorLogin')
			->with($this->user, true);
		$this->urlGenerator->method('linkToRoute')
			->willReturn('/index.php/login/selectchallenge?redirect_url=%2F');

		$this->requester->requestChallenge($this->user, '/');
	}

	public function testRequestChallengeKeepsAChallengeThatIsAlreadyPending(): void {
		$this->withSession(pending: true);
		$this->session->expects($this->never())
			->method('close');
		$this->session->expects($this->never())
			->method('regenerateId');
		$this->session->expects($this->never())
			->method('remove');
		$this->manager->expects($this->never())
			->method('prepareTwoFactorLogin');
		$this->urlGenerator->method('linkToRoute')
			->willReturn('/index.php/login/selectchallenge?redirect_url=%2F');

		$this->assertSame(
			'/index.php/login/selectchallenge?redirect_url=%2F',
			$this->requester->requestChallenge($this->user, '/'),
		);
	}

	public function testRequestChallengeKeepsTheChallengeOfARequestThatReplacedTheId(): void {
		$this->withSession(replaced: true);
		$this->session->expects($this->once())
			->method('close');
		$this->session->expects($this->never())
			->method('regenerateId');
		$this->manager->expects($this->never())
			->method('prepareTwoFactorLogin');
		$this->urlGenerator->method('linkToRoute')
			->willReturn('/index.php/login/selectchallenge?redirect_url=%2F');

		$this->assertSame(
			'/index.php/login/selectchallenge?redirect_url=%2F',
			$this->requester->requestChallenge($this->user, '/'),
		);
	}

	public function testRequestChallengeRefusesASessionThatIsRevokedMeanwhile(): void {
		$this->withSession(revoked: true);
		$this->session->method('reopen')->willReturn(true);
		$this->session->expects($this->once())
			->method('close');
		$this->manager->expects($this->never())
			->method('prepareTwoFactorLogin');

		$this->expectException(\LogicException::class);
		$this->requester->requestChallenge($this->user, '/');
	}

	public function testRequestChallengeRefusesSessionsThatCannotBeChallenged(): void {
		$this->withSession(appPassword: true);
		$this->session->expects($this->never())
			->method('reopen');
		$this->session->expects($this->never())
			->method('regenerateId');
		$this->session->expects($this->never())
			->method('remove');
		$this->manager->expects($this->never())
			->method('prepareTwoFactorLogin');

		$this->expectException(\LogicException::class);
		$this->requester->requestChallenge($this->user, '/');
	}
}
