<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Session;

use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\PublicKeyTokenProvider;
use OC\Session\CryptoSessionData;
use OC\Session\Memory;
use OC\Session\SessionIdRenewer;
use OC\User\Session as UserSession;
use OCP\Authentication\Token\IToken;
use OCP\ISession;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use OCP\Server;
use OCP\Session\Exceptions\SessionNotAvailableException;
use OCP\Session\ISessionIdRenewer;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
final class SessionIdRenewerTest extends TestCase {
	private const OLD_ID = 'old-session-id-0123456789abcdef';
	private const NEW_ID = 'new-session-id-0123456789abcdef';

	private UserSession&MockObject $userSession;
	private ISession&MockObject $session;
	private ILockingProvider $lockingProvider;
	private string $currentId = self::OLD_ID;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->currentId = self::OLD_ID;
		$this->session = $this->createMock(ISession::class);
		$this->session->method('getId')
			->willReturnCallback(fn (): string => $this->currentId);
		$this->userSession = $this->createMock(UserSession::class);
		$this->userSession->method('getSession')
			->willReturn($this->session);
		$this->lockingProvider = Server::get(ILockingProvider::class);
	}

	#[\Override]
	protected function tearDown(): void {
		$provider = Server::get(PublicKeyTokenProvider::class);
		$provider->invalidateToken(self::OLD_ID);
		$provider->invalidateToken(self::NEW_ID);
		parent::tearDown();
	}

	private function expectRegenerate(): void {
		$this->session->expects($this->once())
			->method('regenerateId')
			->with(true, false)
			->willReturnCallback(function (): void {
				$this->currentId = self::NEW_ID;
			});
	}

	public function testIsRegistered(): void {
		$this->assertInstanceOf(SessionIdRenewer::class, Server::get(ISessionIdRenewer::class));
	}

	public function testKeepsTheTokenUnderTheNewId(): void {
		$provider = Server::get(PublicKeyTokenProvider::class);
		$token = $provider->generateToken(self::OLD_ID, 'renew-user', 'renew-login', 'secret password', 'Firefox', IToken::TEMPORARY_TOKEN, IToken::REMEMBER);
		$this->expectRegenerate();
		$this->userSession->expects($this->once())
			->method('renewMagicSessionId')
			->with(self::OLD_ID);

		$this->assertTrue((new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider))->renewSessionId());

		$renewed = $provider->getToken(self::NEW_ID);
		$this->assertSame($token->getId(), $renewed->getId());
		$this->assertSame('Firefox', $renewed->getName());
		$this->assertSame(IToken::REMEMBER, $renewed->getRemember());
		$this->assertSame('secret password', $provider->getPassword($renewed, self::NEW_ID));
		$this->expectException(InvalidTokenException::class);
		$provider->getToken(self::OLD_ID);
	}

	public function testMovesTheTokenBeforeTheRememberMeCookie(): void {
		$token = $this->createMock(PublicKeyToken::class);
		$provider = $this->createMock(IProvider::class);
		$provider->method('getToken')
			->with(self::OLD_ID)
			->willReturn($token);
		$this->expectRegenerate();
		$calls = [];
		$provider->expects($this->once())
			->method('rotate')
			->with($token, self::OLD_ID, self::NEW_ID)
			->willReturnCallback(function () use (&$calls, $token): PublicKeyToken {
				$calls[] = 'rotate';
				return $token;
			});
		$provider->expects($this->once())
			->method('invalidateToken')
			->with(self::OLD_ID)
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'forget';
			});
		$this->userSession->expects($this->once())
			->method('renewMagicSessionId')
			->with(self::OLD_ID)
			->willReturnCallback(function () use (&$calls): void {
				$this->assertTrue($this->lockingProvider->isLocked(SessionIdRenewer::getLockPath(self::OLD_ID), ILockingProvider::LOCK_EXCLUSIVE));
				$calls[] = 'cookie';
			});

		(new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider))->renewSessionId();

		$this->assertSame(['rotate', 'forget', 'cookie'], $calls);
		$this->assertFalse($this->lockingProvider->isLocked(SessionIdRenewer::getLockPath(self::OLD_ID), ILockingProvider::LOCK_EXCLUSIVE));
	}

	public function testRenewsTheIdOfASessionWithoutToken(): void {
		$provider = $this->createMock(IProvider::class);
		$provider->method('getToken')
			->willThrowException(new InvalidTokenException());
		$this->expectRegenerate();
		$provider->expects($this->never())->method('rotate');
		$provider->expects($this->never())->method('invalidateToken');
		$this->userSession->expects($this->never())->method('renewMagicSessionId');

		$this->assertTrue((new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider))->renewSessionId());

		$this->assertSame(self::NEW_ID, $this->currentId);
	}

	public function testKeepsTheTokenWhenTheIdCouldNotBeRenewed(): void {
		$provider = Server::get(PublicKeyTokenProvider::class);
		$token = $provider->generateToken(self::OLD_ID, 'renew-user', 'renew-login', 'secret password', 'Firefox');
		$this->session->expects($this->once())
			->method('regenerateId')
			->with(true, false);
		$this->userSession->expects($this->never())->method('renewMagicSessionId');

		$this->assertFalse((new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider))->renewSessionId());

		$kept = $provider->getToken(self::OLD_ID);
		$this->assertSame($token->getId(), $kept->getId());
		$this->assertSame('secret password', $provider->getPassword($kept, self::OLD_ID));
	}

	public function testDoesNotMoveATokenThatWasInvalidatedMeanwhile(): void {
		$provider = $this->createMock(IProvider::class);
		$provider->method('getToken')
			->willReturn($this->createMock(PublicKeyToken::class));
		$this->expectRegenerate();
		$provider->expects($this->once())
			->method('rotate')
			->willThrowException(new InvalidTokenException());
		$provider->expects($this->never())->method('invalidateToken');
		$this->userSession->expects($this->never())->method('renewMagicSessionId');

		$this->assertTrue((new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider))->renewSessionId());
	}

	public function testOnlyOneOfTwoOverlappingRequestsRenewsTheId(): void {
		$provider = $this->createMock(IProvider::class);
		$provider->method('getToken')
			->willReturn($this->createMock(PublicKeyToken::class));
		$provider->expects($this->once())->method('rotate');
		$renewer = new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider);
		$overlapping = null;
		$this->session->expects($this->once())
			->method('regenerateId')
			->willReturnCallback(function () use ($renewer, &$overlapping): void {
				$overlapping = $renewer->renewSessionId();
				$this->currentId = self::NEW_ID;
			});

		$this->assertTrue($renewer->renewSessionId());

		$this->assertFalse($overlapping);
	}

	public function testDoesNotRenewASessionThatAnotherRequestReplaced(): void {
		$this->userSession->method('getUser')
			->willReturn($this->createMock(IUser::class));
		$this->session->method('get')
			->with('user_id')
			->willReturn(null);
		$this->session->expects($this->never())->method('regenerateId');
		$provider = $this->createMock(IProvider::class);
		$provider->expects($this->never())->method('rotate');

		$this->assertFalse((new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider))->renewSessionId());
	}

	public static function missingTokenData(): array {
		return [
			'another request moved the token' => ['appPassword' => null, 'expected' => false],
			'login with an app password' => ['appPassword' => 'app-password', 'expected' => true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'missingTokenData')]
	public function testOpenSessionOfAUserWithoutToken(?string $appPassword, bool $expected): void {
		$this->userSession->method('getUser')
			->willReturn($this->createMock(IUser::class));
		$this->session->method('reopen')
			->willReturn(false);
		$this->session->method('get')
			->willReturnMap([
				['user_id', 'renew-user'],
				['app_password', $appPassword],
			]);
		$this->session->expects($expected ? $this->once() : $this->never())
			->method('regenerateId')
			->willReturnCallback(function (): void {
				$this->currentId = self::NEW_ID;
			});
		$provider = $this->createMock(IProvider::class);
		$provider->method('getToken')
			->with(self::OLD_ID, false)
			->willThrowException(new InvalidTokenException());

		$this->assertSame($expected, (new SessionIdRenewer($this->userSession, $provider, $this->lockingProvider))->renewSessionId());
	}

	public static function openSessionData(): array {
		return [
			'session is closed' => ['open' => false],
			'session is open' => ['open' => true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'openSessionData')]
	public function testKeepsWhatAnotherRequestStoredInTheSession(bool $open): void {
		$stored = new class(self::OLD_ID, self::NEW_ID) extends Memory {
			public ?\Closure $otherRequest = null;

			public function __construct(
				private string $id,
				private readonly string $nextId,
			) {
			}

			#[\Override]
			public function getId(): string {
				return $this->id;
			}

			#[\Override]
			public function regenerateId(bool $deleteOldSession = true, bool $updateToken = false): void {
				($this->otherRequest)();
				$this->id = $this->nextId;
				$this->sessionClosed = false;
			}
		};
		$crypto = Server::get(ICrypto::class);
		$session = new CryptoSessionData($stored, $crypto, 'passphrase');
		$session->set('user_id', 'renew-user');
		$session->close();
		$stored->otherRequest = function () use ($stored, $crypto): void {
			$request = new CryptoSessionData($stored, $crypto, 'passphrase');
			$request->set('other', 'value');
			$request->close();
		};
		if ($open) {
			$session->reopen();
		}
		$userSession = $this->createMock(UserSession::class);
		$userSession->method('getSession')->willReturn($session);
		$provider = $this->createMock(IProvider::class);
		$provider->method('getToken')
			->willThrowException(new InvalidTokenException());

		$this->assertTrue((new SessionIdRenewer($userSession, $provider, $this->lockingProvider))->renewSessionId());
		$session->set('confirmed', true);
		$session->close();

		$nextRequest = new CryptoSessionData($stored, $crypto, 'passphrase');
		$this->assertSame('value', $nextRequest->get('other'));
		$this->assertTrue($nextRequest->get('confirmed'));
	}

	public function testWithoutSessionNothingChanges(): void {
		$session = $this->createMock(ISession::class);
		$session->method('getId')
			->willThrowException(new SessionNotAvailableException());
		$session->expects($this->never())->method('regenerateId');
		$userSession = $this->createMock(UserSession::class);
		$userSession->method('getSession')->willReturn($session);
		$provider = $this->createMock(IProvider::class);
		$provider->expects($this->never())->method('rotate');

		$this->expectException(SessionNotAvailableException::class);
		(new SessionIdRenewer($userSession, $provider, $this->lockingProvider))->renewSessionId();
	}
}
