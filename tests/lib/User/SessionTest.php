<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User;

use OC\AppFramework\Http\Request;
use OC\Authentication\Events\LoginFailed;
use OC\Authentication\Exceptions\PasswordlessTokenException;
use OC\Authentication\Exceptions\PasswordLoginForbiddenException;
use OC\Authentication\RememberLogin\RememberLoginToken;
use OC\Authentication\RememberLogin\RememberLoginTokenMapper;
use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\PublicKeyToken;
use OC\Security\CSRF\CsrfTokenManager;
use OC\Session\Memory;
use OC\User\LoginException;
use OC\User\Manager;
use OC\User\Session;
use OC\User\User;
use OCA\DAV\Connector\Sabre\Auth;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IToken;
use OCP\DB\Exception as DbException;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\ISession;
use OCP\IUser;
use OCP\Lockdown\ILockdownManager;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\ISecureRandom;
use OCP\Session\Exceptions\SessionNotAvailableException;
use OCP\User\Events\BeforeUserLoggedInEvent;
use OCP\User\Events\PostLoginEvent;
use OCP\User\Events\UserLoggedInEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use function array_diff;
use function get_class_methods;

class SessionTest extends TestCase {
	private const REMEMBER_ME_LIFETIME = 60 * 60 * 24 * 15;

	private ITimeFactory&MockObject $timeFactory;
	private IProvider&MockObject $tokenProvider;
	private IConfig&MockObject $config;
	private IThrottler&MockObject $throttler;
	private ISecureRandom&MockObject $random;
	private Manager&MockObject $manager;
	private ISession&MockObject $session;
	private Session&MockObject $userSession;
	private ILockdownManager&MockObject $lockdownManager;
	private LoggerInterface&MockObject $logger;
	private IEventDispatcher&MockObject $dispatcher;
	private RememberLoginTokenMapper&MockObject $rememberLoginTokenMapper;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->expects($this->any())
			->method('getTime')
			->willReturn(10000);
		$this->tokenProvider = $this->createMock(IProvider::class);
		$this->config = $this->createMock(IConfig::class);
		$this->throttler = $this->createMock(IThrottler::class);
		$this->random = $this->createMock(ISecureRandom::class);
		$this->manager = $this->createMock(Manager::class);
		$this->manager
			->method('getUserNameFromLoginName')
			->willReturnArgument(0);
		$this->session = $this->createMock(ISession::class);
		$this->lockdownManager = $this->createMock(ILockdownManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->rememberLoginTokenMapper = $this->createMock(RememberLoginTokenMapper::class);
		$this->overwriteService(RememberLoginTokenMapper::class, $this->rememberLoginTokenMapper);
		$this->userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([
				$this->manager,
				$this->session,
				$this->timeFactory,
				$this->tokenProvider,
				$this->config,
				$this->random,
				$this->lockdownManager,
				$this->logger,
				$this->dispatcher,
			])
			->onlyMethods([
				'setMagicInCookie',
				'unsetMagicInCookie',
			])
			->getMock();
	}

	public static function isLoggedInData(): array {
		return [
			[true],
			[false],
		];
	}

	#[Group(name: 'DB')]
	#[DataProvider(methodName: 'isLoggedInData')]
	public function testIsLoggedIn($isLoggedIn): void {
		$session = $this->createMock(Memory::class);

		$manager = $this->createMock(Manager::class);

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods([
				'getUser'
			])
			->getMock();
		$user = new User('sepp', null, $this->createMock(IEventDispatcher::class));
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn($isLoggedIn ? $user : null);
		$this->assertEquals($isLoggedIn, $userSession->isLoggedIn());
	}

	public function testSetUser(): void {
		$session = $this->createMock(Memory::class);
		$session->expects($this->once())
			->method('set')
			->with('user_id', 'foo');

		$manager = $this->createMock(Manager::class);

		$user = $this->createMock(IUser::class);
		$user->expects($this->once())
			->method('getUID')
			->willReturn('foo');

		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);
		$userSession->setUser($user);
	}

	public function testLoginValidPasswordEnabled(): void {
		$session = $this->createMock(Memory::class);
		$session->expects($this->once())
			->method('regenerateId');
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('bar')
			->willThrowException(new InvalidTokenException());
		$session->expects($this->exactly(2))
			->method('set')
			->with($this->callback(function (string $key): bool {
				return $key === 'user_id' || $key === 'loginname';
			}));

		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('isEnabled')
			->willReturn(true);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('foo');
		$user->expects($this->once())
			->method('updateLastLoginTimestamp');

		$manager->expects($this->once())
			->method('checkPasswordNoLogging')
			->with('foo', 'bar')
			->willReturn($user);

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods([
				'prepareUserLogin'
			])
			->getMock();
		$userSession->expects($this->once())
			->method('prepareUserLogin');

		$this->dispatcher->expects($this->exactly(3))
			->method('dispatchTyped')
			->with(
				$this->callback(function (BeforeUserLoggedInEvent|PostLoginEvent|UserLoggedInEvent $e): bool {
					if ($e instanceof BeforeUserLoggedInEvent) {
						return $e->getUsername() === 'foo' && $e->getPassword() === 'bar';
					}
					return $e->getUser()->getUID() === 'foo'
						&& $e->getPassword() === 'bar'
						&& $e->isTokenLogin() === false;
				})
			);

		$userSession->login('foo', 'bar');
		$this->assertEquals($user, $userSession->getUser());
	}

	public function testLoginValidPasswordDisabled(): void {
		$this->expectException(LoginException::class);

		$session = $this->createMock(Memory::class);
		$session->expects($this->never())
			->method('set');
		$session->expects($this->once())
			->method('regenerateId');
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('bar')
			->willThrowException(new InvalidTokenException());

		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('isEnabled')
			->willReturn(false);
		$user->expects($this->never())
			->method('updateLastLoginTimestamp');

		$manager->expects($this->once())
			->method('checkPasswordNoLogging')
			->with('foo', 'bar')
			->willReturn($user);

		$this->dispatcher->expects($this->never())
			->method('dispatch');

		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);
		$userSession->login('foo', 'bar');
	}

	public function testLoginInvalidPassword(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$user = $this->createMock(IUser::class);

		$session->expects($this->never())
			->method('set');
		$session->expects($this->once())
			->method('regenerateId');
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('bar')
			->willThrowException(new InvalidTokenException());

		$user->expects($this->never())
			->method('isEnabled');
		$user->expects($this->never())
			->method('updateLastLoginTimestamp');

		$manager->expects($this->once())
			->method('checkPasswordNoLogging')
			->with('foo', 'bar')
			->willReturn(false);

		$this->dispatcher->expects($this->never())
			->method('dispatch');

		$userSession->login('foo', 'bar');
	}

	public function testPasswordlessLoginNoLastCheckUpdate(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		// Keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('foo');
		$user->method('isEnabled')->willReturn(true);
		$manager->method('get')
			->with('foo')
			->willReturn($user);

		$session->expects($this->once())
			->method('regenerateId');
		$token = new PublicKeyToken();
		$token->setId(1);
		$token->setLoginName('foo');
		$token->setLastCheck(0); // Never
		$token->setUid('foo');
		$this->tokenProvider
			->method('getPassword')
			->with($token)
			->willThrowException(new PasswordlessTokenException());
		$this->tokenProvider
			->method('getToken')
			->with('app-password')
			->willReturn($token);
		$this->tokenProvider->expects(self::never())
			->method('updateToken');

		$userSession->login('foo', 'app-password');
	}

	public function testLoginWithPercentEncodedLoginName(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		// Keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('foo');
		$user->method('isEnabled')->willReturn(true);
		$manager->method('get')
			->with('foo')
			->willReturn($user);

		$session->expects($this->once())
			->method('regenerateId');
		$token = new PublicKeyToken();
		$token->setId(1);
		$token->setLoginName('foo@example.com');
		$token->setLastCheck(0); // Never
		$token->setUid('foo');
		$this->tokenProvider
			->method('getPassword')
			->with($token)
			->willThrowException(new PasswordlessTokenException());
		$this->tokenProvider
			->method('getToken')
			->with('app-password')
			->willReturn($token);

		// The client percent-encoded the login name, e.g. iOS 18.4 does this
		// for CalDAV/CardDAV accounts, so it no longer matches the token.
		$userSession->login('foo%40example.com', 'app-password');

		$this->assertSame($user, $userSession->getUser());
	}

	public function testLoginWithDifferentLoginNameStillFails(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$session->expects($this->once())
			->method('regenerateId');
		$token = new PublicKeyToken();
		$token->setId(1);
		$token->setLoginName('foo');
		$token->setLastCheck(0); // Never
		$token->setUid('foo');
		$this->tokenProvider
			->method('getToken')
			->with('app-password')
			->willReturn($token);
		$manager->expects($this->once())
			->method('checkPasswordNoLogging')
			->with('bar', 'app-password')
			->willReturn(false);

		// Decoding must not turn an unrelated login name into a match.
		$this->assertFalse($userSession->login('bar', 'app-password'));
		$this->assertNull($userSession->getUser());
	}

	public function testLoginLastCheckUpdate(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		// Keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('foo');
		$user->method('isEnabled')->willReturn(true);
		$manager->method('get')
			->with('foo')
			->willReturn($user);

		$session->expects($this->once())
			->method('regenerateId');
		$token = new PublicKeyToken();
		$token->setId(1);
		$token->setLoginName('foo');
		$token->setLastCheck(0); // Never
		$token->setUid('foo');
		$this->tokenProvider
			->method('getPassword')
			->with($token)
			->willReturn('secret');
		$this->tokenProvider
			->method('getToken')
			->with('app-password')
			->willReturn($token);
		$this->tokenProvider->expects(self::once())
			->method('updateToken');

		$userSession->login('foo', 'app-password');
	}

	public function testLoginWithAppTokenFetchesTokenOnce(): void {
		$session = $this->createMock(Memory::class);
		$manager = $this->createMock(Manager::class);
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('foo');
		$user->method('isEnabled')->willReturn(true);
		$manager->method('get')
			->with('foo')
			->willReturn($user);

		$token = new PublicKeyToken();
		$token->setId(1);
		$token->setLoginName('foo');
		$token->setLastCheck(0);
		$token->setUid('foo');
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('app-password')
			->willReturn($token);
		$this->tokenProvider
			->method('getPassword')
			->with($token)
			->willThrowException(new PasswordlessTokenException());

		$this->assertTrue($userSession->login('foo', 'app-password'));
		$this->assertSame($user, $userSession->getUser());
	}

	public function testLoginNonExisting(): void {
		$session = $this->createMock(Memory::class);
		$manager = $this->createMock(Manager::class);
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$session->expects($this->never())
			->method('set');
		$session->expects($this->once())
			->method('regenerateId');
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('bar')
			->willThrowException(new InvalidTokenException());

		$manager->expects($this->once())
			->method('checkPasswordNoLogging')
			->with('foo', 'bar')
			->willReturn(false);

		$userSession->login('foo', 'bar');
	}

	public function testLogClientInNoTokenPasswordWith2fa(): void {
		$this->expectException(PasswordLoginForbiddenException::class);

		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['loginWithCredentials', 'supportsCookies', 'createSessionToken', 'getUser'])
			->getMock();

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('doe')
			->willThrowException(new InvalidTokenException());
		$this->config->expects($this->once())
			->method('getSystemValueBool')
			->with('token_auth_enforced', false)
			->willReturn(true);
		$request
			->expects($this->any())
			->method('getRemoteAddress')
			->willReturn('192.168.0.1');
		$this->throttler
			->expects($this->exactly(2))
			->method('sleepDelayOrThrowOnMax')
			->with('192.168.0.1');
		$this->throttler
			->expects($this->any())
			->method('getDelay')
			->with('192.168.0.1')
			->willReturn(0);

		$this->throttler
			->expects($this->once())
			->method('registerUniqueAttempt')
			->with('login', '192.168.0.1', ['john','doe'], ['user' => 'john']);
		$this->dispatcher
			->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event): void {
					if ($event instanceof LoginFailed) {
						$this->assertEquals($event, new LoginFailed('john', 'doe'));
					} elseif ($event instanceof BeforeUserLoggedInEvent) {
						$this->assertEquals($event, new BeforeUserLoggedInEvent('john', 'doe'));
					} else {
						$this->fail('Unexpected event');
					}
				}
			);

		$userSession->logClientIn('john', 'doe', $request, $this->throttler);
	}

	public function testLogClientInUnexist(): void {
		$manager = $this->createMock(Manager::class);
		$manager
			->method('getUserNameFromLoginName')
			->willReturnArgument(0);
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);

		/** @var Session $userSession */
		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['loginWithCredentials', 'supportsCookies', 'createSessionToken', 'getUser'])
			->getMock();

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('doe')
			->willThrowException(new InvalidTokenException());
		$this->config->expects($this->once())
			->method('getSystemValueBool')
			->with('token_auth_enforced', false)
			->willReturn(false);
		$manager->method('getByEmail')
			->with('unexist')
			->willReturn([]);

		$this->assertFalse($userSession->logClientIn('unexist', 'doe', $request, $this->throttler));
	}

	public function testLogClientInWithTokenPassword(): void {
		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['loginWithCredentials', 'supportsCookies', 'createSessionToken', 'getUser'])
			->getMock();

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('I-AM-AN-APP-PASSWORD')
			->willReturn($this->createMock(IToken::class));
		$userSession->expects($this->once())
			->method('loginWithCredentials')
			->with('john', 'I-AM-AN-APP-PASSWORD')
			->willReturn(true);

		$session->expects($this->once())
			->method('set')
			->with('app_password', 'I-AM-AN-APP-PASSWORD');
		$request
			->expects($this->any())
			->method('getRemoteAddress')
			->willReturn('192.168.0.1');
		$this->throttler
			->expects($this->once())
			->method('sleepDelayOrThrowOnMax')
			->with('192.168.0.1');
		$this->throttler
			->expects($this->any())
			->method('getDelay')
			->with('192.168.0.1')
			->willReturn(0);

		$this->assertTrue($userSession->logClientIn('john', 'I-AM-AN-APP-PASSWORD', $request, $this->throttler));
	}

	public function testLogClientInWithTokenPasswordDispatchesBeforeLoginOnce(): void {
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('192.168.0.1');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('john');
		$user->method('isEnabled')->willReturn(true);
		$this->manager->method('get')
			->with('john')
			->willReturn($user);

		$token = new PublicKeyToken();
		$token->setId(1);
		$token->setUid('john');
		$token->setLoginName('john');
		$token->setType(IToken::PERMANENT_TOKEN);
		$token->setLastCheck(10000);
		$this->tokenProvider->method('getToken')
			->with('I-AM-AN-APP-PASSWORD')
			->willReturn($token);
		$this->tokenProvider->method('getPassword')
			->with($token, 'I-AM-AN-APP-PASSWORD')
			->willReturn('secret');

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$this->manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['prepareUserLogin'])
			->getMock();

		$beforeLoginEvents = [];
		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$beforeLoginEvents): void {
				if ($event instanceof BeforeUserLoggedInEvent) {
					$beforeLoginEvents[] = $event;
				}
			});

		$this->assertTrue($userSession->logClientIn('john', 'I-AM-AN-APP-PASSWORD', $request, $this->throttler));
		$this->assertEquals([new BeforeUserLoggedInEvent('john', 'I-AM-AN-APP-PASSWORD')], $beforeLoginEvents);
	}

	public function testLogClientInNoTokenPasswordNo2fa(): void {
		$this->expectException(PasswordLoginForbiddenException::class);

		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['loginWithCredentials', 'isTwoFactorEnforced'])
			->getMock();

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('doe')
			->willThrowException(new InvalidTokenException());
		$this->config->expects($this->once())
			->method('getSystemValueBool')
			->with('token_auth_enforced', false)
			->willReturn(false);

		$userSession->expects($this->once())
			->method('isTwoFactorEnforced')
			->with('john')
			->willReturn(true);

		$request
			->expects($this->any())
			->method('getRemoteAddress')
			->willReturn('192.168.0.1');
		$this->throttler
			->expects($this->exactly(2))
			->method('sleepDelayOrThrowOnMax')
			->with('192.168.0.1');
		$this->throttler
			->expects($this->any())
			->method('getDelay')
			->with('192.168.0.1')
			->willReturn(0);

		$this->throttler
			->expects($this->once())
			->method('registerUniqueAttempt')
			->with('login', '192.168.0.1', ['john','doe'], ['user' => 'john']);

		$this->dispatcher
			->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event): void {
					if ($event instanceof LoginFailed) {
						$this->assertEquals($event, new LoginFailed('john', 'doe'));
					} elseif ($event instanceof BeforeUserLoggedInEvent) {
						$this->assertEquals($event, new BeforeUserLoggedInEvent('john', 'doe'));
					} else {
						$this->fail('Unexpected event');
					}
				}
			);

		$userSession->logClientIn('john', 'doe', $request, $this->throttler);
	}

	public function testTryTokenLoginNoHeaderNoSessionCookie(): void {
		$request = $this->createMock(IRequest::class);
		$this->config->expects(self::once())
			->method('getSystemValueString')
			->with('instanceid')
			->willReturn('abc123');
		$request->method('getHeader')->with('Authorization')->willReturn('');
		$request->method('getCookie')->with('abc123')->willReturn(null);
		$this->tokenProvider->expects(self::never())
			->method('getToken');

		$loginResult = $this->userSession->tryTokenLogin($request);

		self::assertFalse($loginResult);
	}

	public function testTryTokenLoginAuthorizationHeaderTokenNotFound(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Authorization')->willReturn('Bearer abcde-12345');
		$this->tokenProvider->expects(self::once())
			->method('getToken')
			->with('abcde-12345')
			->willThrowException(new InvalidTokenException());

		$loginResult = $this->userSession->tryTokenLogin($request);

		self::assertFalse($loginResult);
	}

	public function testTryTokenLoginSessionIdTokenNotFound(): void {
		$request = $this->createMock(IRequest::class);
		$this->config->expects(self::once())
			->method('getSystemValueString')
			->with('instanceid')
			->willReturn('abc123');
		$request->method('getHeader')->with('Authorization')->willReturn('');
		$request->method('getCookie')->with('abc123')->willReturn('abcde12345');
		$this->session->expects(self::once())
			->method('getId')
			->willReturn('abcde12345');
		$this->tokenProvider->expects(self::once())
			->method('getToken')
			->with('abcde12345')
			->willThrowException(new InvalidTokenException());

		$loginResult = $this->userSession->tryTokenLogin($request);

		self::assertFalse($loginResult);
	}

	public function testTryTokenLoginNotAnAppPassword(): void {
		$request = $this->createMock(IRequest::class);
		$this->config->expects(self::once())
			->method('getSystemValueString')
			->with('instanceid')
			->willReturn('abc123');
		$request->method('getHeader')->with('Authorization')->willReturn('');
		$request->method('getCookie')->with('abc123')->willReturn('abcde12345');
		$this->session->expects(self::once())
			->method('getId')
			->willReturn('abcde12345');
		$dbToken = new PublicKeyToken();
		$dbToken->setId(42);
		$dbToken->setUid('johnny');
		$dbToken->setLoginName('johnny');
		$dbToken->setLastCheck(0);
		$dbToken->setType(IToken::TEMPORARY_TOKEN);
		$dbToken->setRemember(IToken::REMEMBER);
		$this->tokenProvider->expects(self::any())
			->method('getToken')
			->with('abcde12345')
			->willReturn($dbToken);
		$this->session->expects(self::never())
			->method('clear');
		$this->session->method('set')
			->willReturnCallback(function ($key, $value): void {
				if ($key === 'app_password') {
					throw new ExpectationFailedException('app_password should not be set in session');
				}
			});
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$this->manager->method('get')
			->with('johnny')
			->willReturn($user);

		$loginResult = $this->userSession->tryTokenLogin($request);

		self::assertTrue($loginResult);
	}

	public static function dataInvalidatedOneTimeToken(): array {
		return [
			'used for the first time' => ['invalidated' => true],
			'already used by another request' => ['invalidated' => false],
		];
	}

	#[DataProvider(methodName: 'dataInvalidatedOneTimeToken')]
	public function testTryTokenLoginWithAOneTimeToken(bool $invalidated): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Authorization')->willReturn('Bearer one-time-token');
		$request->method('getPathInfo')->willReturn('/core/getapppassword-onetime');
		$this->tokenProvider->method('getToken')
			->with('one-time-token')
			->willReturn($this->oneTimeToken());
		$this->tokenProvider->expects(self::once())
			->method('invalidateTokenById')
			->with('johnny', 42)
			->willReturn($invalidated);
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$user->method('getUID')->willReturn('johnny');
		$this->manager->method('get')
			->with('johnny')
			->willReturn($user);
		$stored = $removed = [];
		$this->session->method('set')
			->willReturnCallback(function (string $key) use (&$stored): void {
				$stored[] = $key;
			});
		$this->session->method('remove')
			->willReturnCallback(function (string $key) use (&$removed): void {
				$removed[] = $key;
			});

		$this->assertSame($invalidated, $this->userSession->tryTokenLogin($request));

		$this->assertSame($invalidated, in_array('one_time_token', $stored, true));
		$this->assertSame(!$invalidated, in_array('user_id', $removed, true));
	}

	#[DataProvider(methodName: 'dataInvalidatedOneTimeToken')]
	public function testLogClientInWithAOneTimeToken(bool $invalidated): void {
		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('192.168.0.1');
		$request->method('getPathInfo')->willReturn('/core/getapppassword-onetime');
		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['loginWithCredentials'])
			->getMock();
		$userSession->method('loginWithCredentials')->willReturn(true);
		$this->tokenProvider->method('getToken')->willReturn($this->oneTimeToken());
		$this->tokenProvider->expects(self::once())
			->method('invalidateTokenById')
			->with('johnny', 42)
			->willReturn($invalidated);
		$stored = $removed = [];
		$session->method('set')
			->willReturnCallback(function (string $key) use (&$stored): void {
				$stored[] = $key;
			});
		$session->method('remove')
			->willReturnCallback(function (string $key) use (&$removed): void {
				$removed[] = $key;
			});

		$this->assertSame($invalidated, $userSession->logClientIn('john', 'one-time-token', $request, $this->throttler));

		$this->assertSame($invalidated, in_array('one_time_token', $stored, true));
		$this->assertSame(!$invalidated, in_array('user_id', $removed, true));
	}

	private function oneTimeToken(): PublicKeyToken {
		$token = new PublicKeyToken();
		$token->setId(42);
		$token->setUid('johnny');
		$token->setLoginName('johnny');
		$token->setLastCheck(0);
		$token->setType(IToken::ONETIME_TOKEN);
		return $token;
	}

	public function testTryTokenLoginOcmAccessTokenRejectedFromBearerByDefault(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Authorization')->willReturn('Bearer ocm-access-token');
		$dbToken = new PublicKeyToken();
		$dbToken->setId(42);
		$dbToken->setUid('alice');
		$dbToken->setLoginName('alice');
		$dbToken->setLastCheck(0);
		$dbToken->setType(IToken::TEMPORARY_TOKEN);
		$dbToken->setName(IToken::OCM_ACCESS_TOKEN_NAME);
		$this->tokenProvider->expects(self::once())
			->method('getToken')
			->with('ocm-access-token')
			->willReturn($dbToken);
		// The guard must reject before any login is attempted.
		$this->manager->expects(self::never())
			->method('get');

		$loginResult = $this->userSession->tryTokenLogin($request);

		self::assertFalse($loginResult);
	}

	public function testTryTokenLoginOcmAccessTokenAllowedFromBearerWhenPermitted(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Authorization')->willReturn('Bearer ocm-access-token');
		$dbToken = new PublicKeyToken();
		$dbToken->setId(42);
		$dbToken->setUid('alice');
		$dbToken->setLoginName('alice');
		$dbToken->setLastCheck(0);
		$dbToken->setType(IToken::TEMPORARY_TOKEN);
		$dbToken->setName(IToken::OCM_ACCESS_TOKEN_NAME);
		$this->tokenProvider->method('getToken')
			->with('ocm-access-token')
			->willReturn($dbToken);
		$this->session->method('set')
			->willReturnCallback(function ($key, $value): void {
				if ($key === 'app_password') {
					throw new ExpectationFailedException('app_password should not be set in session');
				}
			});
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$this->manager->method('get')
			->with('alice')
			->willReturn($user);

		$loginResult = $this->userSession->tryTokenLogin($request, true);

		self::assertTrue($loginResult);
	}

	public function testTryTokenLoginDispatchesBeforeLoginOnce(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Authorization')->willReturn('Bearer app-token');
		$dbToken = new PublicKeyToken();
		$dbToken->setId(42);
		$dbToken->setUid('alice');
		$dbToken->setLoginName('alice');
		$dbToken->setLastCheck(10000);
		$dbToken->setType(IToken::PERMANENT_TOKEN);
		$this->tokenProvider->method('getToken')
			->with('app-token')
			->willReturn($dbToken);
		$this->tokenProvider->expects($this->once())
			->method('getPassword')
			->with($dbToken, 'app-token')
			->willReturn('secret');
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$this->manager->method('get')
			->with('alice')
			->willReturn($user);

		$beforeLoginEvents = [];
		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$beforeLoginEvents): void {
				if ($event instanceof BeforeUserLoggedInEvent) {
					$beforeLoginEvents[] = $event;
				}
			});

		$this->assertTrue($this->userSession->tryTokenLogin($request));
		$this->assertEquals([new BeforeUserLoggedInEvent('alice', 'secret')], $beforeLoginEvents);
	}

	private function mockAppPasswordLogin(?string $sessionCookie): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Authorization')->willReturn('Bearer app-token');
		$this->config->method('getSystemValueString')->with('instanceid')->willReturn('abc123');
		$request->method('getCookie')->with('abc123')->willReturn($sessionCookie);
		$dbToken = new PublicKeyToken();
		$dbToken->setId(42);
		$dbToken->setUid('alice');
		$dbToken->setLoginName('alice');
		$dbToken->setLastCheck(10000);
		$dbToken->setType(IToken::PERMANENT_TOKEN);
		$this->tokenProvider->method('getToken')
			->with('app-token')
			->willReturn($dbToken);
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$this->manager->method('get')
			->with('alice')
			->willReturn($user);
		return $request;
	}

	public function testTryTokenLoginAuthorizationHeaderClearsClientSessionFirst(): void {
		$request = $this->mockAppPasswordLogin('client-chosen-id');

		$cleared = false;
		$this->session->expects($this->once())
			->method('clear')
			->willReturnCallback(function () use (&$cleared): void {
				$cleared = true;
			});
		$assertCleared = function () use (&$cleared): void {
			$this->assertTrue($cleared);
		};
		$this->session->method('set')->willReturnCallback($assertCleared);
		$this->dispatcher->method('dispatchTyped')->willReturnCallback($assertCleared);

		$this->assertTrue($this->userSession->tryTokenLogin($request));
	}

	public function testTryTokenLoginAuthorizationHeaderKeepsSessionOfSameAppPassword(): void {
		$request = $this->mockAppPasswordLogin('own-session-id');
		$this->session->method('get')
			->willReturnMap([['app_password', 'app-token']]);
		$this->session->expects($this->never())
			->method('clear');

		$this->assertTrue($this->userSession->tryTokenLogin($request));
	}

	public function testTryTokenLoginAuthorizationHeaderWithoutSessionCookieKeepsSession(): void {
		$request = $this->mockAppPasswordLogin(null);
		$this->session->expects($this->never())
			->method('clear');

		$this->assertTrue($this->userSession->tryTokenLogin($request));
	}

	public static function rememberLoginValidTokenData(): array {
		// The clock of the tests says 10000
		return [
			'current token' => ['supersededAt' => null],
			'token replaced by a concurrent request' => ['supersededAt' => 10000 - IProvider::SUPERSEDED_GRACE_PERIOD],
		];
	}

	#[DataProvider(methodName: 'rememberLoginValidTokenData')]
	public function testRememberLoginValidToken(?int $supersededAt): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie', 'setLoginName'])
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();

		$user = $this->createMock(IUser::class);
		$token = 'goodToken';
		$oldSessionId = 'sess321';
		$sessionId = 'sess123';

		$session->expects($this->once())
			->method('regenerateId');
		$manager->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($user);

		$storedRememberLoginToken = new RememberLoginToken();
		$storedRememberLoginToken->uid = 'foo';
		$storedRememberLoginToken->token = $token;
		$storedRememberLoginToken->supersededAt = $supersededAt;

		$this->rememberLoginTokenMapper->expects($this->once())
			->method('findByToken')
			->with($token)
			->willReturn($storedRememberLoginToken);
		$this->rememberLoginTokenMapper->method('getIssuedAt')
			->with($storedRememberLoginToken)
			->willReturn(10000 - self::REMEMBER_ME_LIFETIME);
		$this->mockRememberMeLifetime();
		$this->random->expects($this->once())
			->method('generate')
			->with(32)
			->willReturn('abcdefg123456');
		// Requests that were sent with the replaced token can still use it for the grace period
		$this->rememberLoginTokenMapper->expects($supersededAt === null ? $this->once() : $this->never())
			->method('markSuperseded')
			->with($storedRememberLoginToken, 10000);
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('deleteByToken');
		$this->rememberLoginTokenMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (RememberLoginToken $newToken): bool => $newToken->uid === 'foo' && $newToken->token === 'abcdefg123456'));

		$tokenObject = $this->createMock(IToken::class);
		$tokenObject->expects($this->once())
			->method('getLoginName')
			->willReturn('foobar');
		$tokenObject->method('getId')
			->willReturn(42);

		$session->expects($this->once())
			->method('getId')
			->willReturn($sessionId);
		$this->tokenProvider->expects($this->once())
			->method('renewSessionTokenWithGracePeriod')
			->with($oldSessionId, $sessionId)
			->willReturnCallback(function (string $oldSessionId, string $sessionId, \Closure $store) use ($tokenObject): IToken {
				$store();
				return $tokenObject;
			});

		$oldTokenObject = $this->createMock(IToken::class);
		$oldTokenObject->expects($this->once())
			->method('getUID')
			->willReturn('foo');

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->willReturn($oldTokenObject);

		$user->expects($this->any())
			->method('getUID')
			->willReturn('foo');
		$userSession->expects($this->once())
			->method('setMagicInCookie');
		$user->expects($this->once())
			->method('updateLastLoginTimestamp');
		$setUID = false;
		$session
			->method('set')
			->willReturnCallback(function ($k, $v) use (&$setUID): void {
				if ($k === 'user_id' && $v === 'foo') {
					$setUID = true;
				}
			});
		$userSession->expects($this->once())
			->method('setLoginName')
			->willReturn('foobar');

		$granted = $userSession->loginWithCookie('foo', $token, $oldSessionId);

		$this->assertTrue($setUID);

		$this->assertTrue($granted);
	}

	public static function rememberLoginOrderData(): array {
		return [
			'current token' => ['legacy' => false],
			'legacy token' => ['legacy' => true],
		];
	}

	#[DataProvider(methodName: 'rememberLoginOrderData')]
	public function testRememberLoginReplacesTheTokenLast(bool $legacy): void {
		$session = $this->createMock(Memory::class);
		$session->method('getId')
			->willReturn('sess123');
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('foo');
		$manager = $this->createMock(Manager::class);
		$manager->method('get')
			->willReturn($user);
		$now = 10000;
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')
			->willReturnCallback(function () use (&$now): int {
				return $now;
			});
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie', 'setLoginName'])
			->setConstructorArgs([$manager, $session, $timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();
		$this->mockRememberMeLifetime();
		$token = $this->createMock(IToken::class);
		$token->method('getUID')
			->willReturn('foo');
		$this->tokenProvider->method('getToken')
			->willReturn($token);
		$this->random->method('generate')
			->willReturn('abcdefg123456');

		/** @var list<string> $steps */
		$steps = [];
		if ($legacy) {
			$this->rememberLoginTokenMapper->method('findByToken')
				->willThrowException(new DoesNotExistException(''));
			$this->config->method('getUserKeys')
				->willReturn(['goodToken']);
			$this->config->method('getUserValue')
				->willReturn('10000');
			$this->config->method('setUserValue')
				->with('foo', 'login_token', 'goodToken', (string)(10050 - self::REMEMBER_ME_LIFETIME + IProvider::SUPERSEDED_GRACE_PERIOD))
				->willReturnCallback(function () use (&$steps): void {
					$steps[] = 'replace';
				});
		} else {
			$storedToken = new RememberLoginToken();
			$storedToken->uid = 'foo';
			$this->rememberLoginTokenMapper->method('findByToken')
				->willReturn($storedToken);
			$this->rememberLoginTokenMapper->method('getIssuedAt')
				->willReturn(10000);
			$this->rememberLoginTokenMapper->method('markSuperseded')
				->with($storedToken, 10050)
				->willReturnCallback(function () use (&$steps): void {
					$steps[] = 'replace';
				});
		}
		$this->rememberLoginTokenMapper->method('insert')
			->willReturnCallback(function (RememberLoginToken $newToken) use (&$steps): RememberLoginToken {
				$steps[] = 'store the new token';
				return $newToken;
			});
		$this->tokenProvider->method('renewSessionTokenWithGracePeriod')
			->willReturnCallback(function (string $oldSessionId, string $sessionId, \Closure $store) use (&$steps, &$now, $token): IToken {
				$store();
				$steps[] = 'renew the session token';
				// Waited for another request that had locked the session token
				$now += 50;
				return $token;
			});
		$userSession->method('setMagicInCookie')
			->willReturnCallback(function () use (&$steps): void {
				$steps[] = 'set the cookies';
			});

		$this->assertTrue($userSession->loginWithCookie('foo', 'goodToken', 'sess321'));
		$this->assertSame(['store the new token', 'renew the session token', 'set the cookies', 'replace'], $steps);
	}

	public function testRememberLoginInvalidSessionToken(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie'])
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();

		$user = $this->createMock(IUser::class);
		$token = 'goodToken';
		$oldSessionId = 'sess321';
		$sessionId = 'sess123';

		$session->expects($this->once())
			->method('regenerateId');
		$manager->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($user);

		$storedRememberLoginToken = new RememberLoginToken();
		$storedRememberLoginToken->uid = 'foo';
		$storedRememberLoginToken->token = $token;

		$this->rememberLoginTokenMapper->expects($this->once())
			->method('findByToken')
			->with($token)
			->willReturn($storedRememberLoginToken);
		$this->rememberLoginTokenMapper->method('getIssuedAt')
			->with($storedRememberLoginToken)
			->willReturn(10000);
		$this->mockRememberMeLifetime();
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('markSuperseded');
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('deleteByToken');
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('insert');

		$session->expects($this->once())
			->method('getId')
			->willReturn($sessionId);
		$this->tokenProvider->expects($this->once())
			->method('renewSessionTokenWithGracePeriod')
			->with($oldSessionId, $sessionId)
			->willThrowException(new InvalidTokenException());

		$oldTokenObject = $this->createMock(IToken::class);
		$oldTokenObject->expects($this->once())
			->method('getUID')
			->willReturn('foo');

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->willReturn($oldTokenObject);

		$user->expects($this->once())
			->method('getUID')
			->willReturn('foo');
		$userSession->expects($this->never())
			->method('setMagicInCookie');
		$user->expects($this->never())
			->method('updateLastLoginTimestamp');
		$session->expects($this->never())
			->method('set')
			->with('user_id', 'foo');

		$granted = $userSession->loginWithCookie('foo', $token, $oldSessionId);

		$this->assertFalse($granted);
	}

	public function testRememberLoginMissingSessionToken(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie'])
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();

		$user = $this->createMock(IUser::class);
		$token = 'goodToken';
		$oldSessionId = 'sess321';

		$session->expects($this->never())
			->method('regenerateId');
		$manager->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($user);

		$storedRememberLoginToken = new RememberLoginToken();
		$storedRememberLoginToken->uid = 'foo';
		$storedRememberLoginToken->token = $token;

		$this->rememberLoginTokenMapper->expects($this->once())
			->method('findByToken')
			->with($token)
			->willReturn($storedRememberLoginToken);
		$this->rememberLoginTokenMapper->method('getIssuedAt')
			->with($storedRememberLoginToken)
			->willReturn(10000);
		$this->mockRememberMeLifetime();
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with($oldSessionId)
			->willThrowException(new InvalidTokenException());

		$this->rememberLoginTokenMapper->expects($this->once())
			->method('deleteByToken')
			->with($token);
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('markSuperseded');
		$this->config->expects($this->never())
			->method('deleteUserValue');
		$this->tokenProvider->expects($this->never())
			->method('renewSessionTokenWithGracePeriod');
		$userSession->expects($this->never())
			->method('setMagicInCookie');
		$session->expects($this->never())
			->method('set')
			->with('user_id', 'foo');

		$granted = $userSession->loginWithCookie('foo', $token, $oldSessionId);

		$this->assertFalse($granted);
	}

	public static function rememberLoginInvalidTokenData(): array {
		return [
			'token not stored' => ['legacyTokens' => ['anothertoken' => '10000']],
			'token older than its lifetime' => ['issuedAt' => 10000 - self::REMEMBER_ME_LIFETIME - 1],
			'token whose grace period ended' => ['issuedAt' => 10000, 'supersededAt' => 10000 - IProvider::SUPERSEDED_GRACE_PERIOD - 1],
			'legacy token older than its lifetime' => ['legacyTokens' => ['goodToken' => (string)(10000 - self::REMEMBER_ME_LIFETIME - 1)]],
		];
	}

	#[DataProvider(methodName: 'rememberLoginInvalidTokenData')]
	public function testRememberLoginInvalidToken(?int $issuedAt = null, ?int $supersededAt = null, array $legacyTokens = []): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie'])
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();

		$user = $this->createMock(IUser::class);
		$token = 'goodToken';
		$oldSessionId = 'sess321';

		$session->expects($this->never())
			->method('regenerateId');
		$manager->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($user);
		$findByToken = $this->rememberLoginTokenMapper->expects($this->once())
			->method('findByToken')
			->with($token);
		if ($issuedAt === null) {
			$findByToken->willThrowException(new DoesNotExistException(''));
		} else {
			$storedRememberLoginToken = new RememberLoginToken();
			$storedRememberLoginToken->uid = 'foo';
			$storedRememberLoginToken->supersededAt = $supersededAt;
			$findByToken->willReturn($storedRememberLoginToken);
			$this->rememberLoginTokenMapper->method('getIssuedAt')
				->willReturn($issuedAt);
		}
		$this->config->expects($issuedAt === null ? $this->once() : $this->never())
			->method('getUserKeys')
			->with('foo', 'login_token')
			->willReturn(array_keys($legacyTokens));
		$this->config->method('getUserValue')
			->willReturnCallback(fn (string $uid, string $app, string $key): string => $legacyTokens[$key]);
		$this->mockRememberMeLifetime();
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('markSuperseded');
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('deleteByToken');
		$this->config->expects($this->never())
			->method('setUserValue');
		$this->tokenProvider->expects($this->never())
			->method('getToken');
		$this->tokenProvider->expects($this->never())
			->method('renewSessionTokenWithGracePeriod');
		$userSession->expects($this->never())
			->method('setMagicInCookie');
		$user->expects($this->never())
			->method('updateLastLoginTimestamp');
		$session->expects($this->never())
			->method('set')
			->with('user_id', 'foo');

		$granted = $userSession->loginWithCookie('foo', $token, $oldSessionId);

		$this->assertFalse($granted);
	}

	public function testRememberLoginTokenFromDifferentUser(): void {
		$session = $this->createMock(Memory::class);
		$manager = $this->createMock(Manager::class);
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie'])
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();
		$token = 'goodToken';
		$oldSessionId = 'sess321';

		$manager->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($this->createMock(IUser::class));

		$storedRememberLoginToken = new RememberLoginToken();
		$storedRememberLoginToken->uid = 'bar';
		$storedRememberLoginToken->token = $token;
		$this->rememberLoginTokenMapper->expects($this->once())
			->method('findByToken')
			->with($token)
			->willReturn($storedRememberLoginToken);
		$this->logger->expects($this->once())
			->method('warning')
			->with('Tried to login using remember-me token from a different user');

		$this->config->expects($this->never())
			->method('getUserKeys');
		$this->tokenProvider->expects($this->never())
			->method('getToken');
		$session->expects($this->never())
			->method('regenerateId');
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('deleteByToken');
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('insert');
		$userSession->expects($this->never())
			->method('setMagicInCookie');

		$this->assertFalse($userSession->loginWithCookie('foo', $token, $oldSessionId));
	}

	public static function rememberLoginLegacyTokenData(): array {
		// The clock of the tests says 10000, a remember-me token lives 15 days, a replaced one until its grace period ends
		$movedBackIssuedAt = (string)(10000 - self::REMEMBER_ME_LIFETIME + IProvider::SUPERSEDED_GRACE_PERIOD);
		return [
			'token issued now' => ['storedValue' => '10000', 'movedBackIssuedAt' => $movedBackIssuedAt],
			'token replaced by a concurrent request' => ['storedValue' => $movedBackIssuedAt, 'movedBackIssuedAt' => null],
		];
	}

	#[DataProvider(methodName: 'rememberLoginLegacyTokenData')]
	public function testRememberLoginLegacyToken(string $storedValue, ?string $movedBackIssuedAt): void {
		$session = $this->createMock(Memory::class);
		$manager = $this->createMock(Manager::class);
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie', 'setLoginName'])
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();
		$token = 'legacyToken';
		$oldSessionId = 'sess321';
		$sessionId = 'sess123';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('foo');
		$manager->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn($user);

		$this->rememberLoginTokenMapper->expects($this->once())
			->method('findByToken')
			->with($token)
			->willThrowException(new DoesNotExistException(''));
		$this->config->expects($this->once())
			->method('getUserKeys')
			->with('foo', 'login_token')
			->willReturn(['otherToken', $token]);
		$this->config->expects($this->once())
			->method('getUserValue')
			->with('foo', 'login_token', $token)
			->willReturn($storedValue);
		$this->mockRememberMeLifetime();
		$this->config->expects($movedBackIssuedAt === null ? $this->never() : $this->once())
			->method('setUserValue')
			->with('foo', 'login_token', $token, $movedBackIssuedAt);
		$this->config->expects($this->never())
			->method('deleteUserValue');

		$oldTokenObject = $this->createMock(IToken::class);
		$oldTokenObject->method('getUID')
			->willReturn('foo');
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with($oldSessionId)
			->willReturn($oldTokenObject);

		$session->expects($this->once())
			->method('regenerateId');
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('deleteByToken');
		$this->random->expects($this->once())
			->method('generate')
			->with(32)
			->willReturn('abcdefg123456');
		$this->rememberLoginTokenMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (RememberLoginToken $newToken): bool => $newToken->uid === 'foo' && $newToken->token === 'abcdefg123456'));

		$tokenObject = $this->createMock(IToken::class);
		$tokenObject->method('getLoginName')
			->willReturn('foobar');
		$tokenObject->method('getId')
			->willReturn(42);
		$session->method('getId')
			->willReturn($sessionId);
		$this->tokenProvider->expects($this->once())
			->method('renewSessionTokenWithGracePeriod')
			->with($oldSessionId, $sessionId)
			->willReturnCallback(function (string $oldSessionId, string $sessionId, \Closure $store) use ($tokenObject): IToken {
				$store();
				return $tokenObject;
			});
		$userSession->expects($this->once())
			->method('setMagicInCookie')
			->with('foo', 'abcdefg123456');

		$this->assertTrue($userSession->loginWithCookie('foo', $token, $oldSessionId));
	}

	public function testRememberLoginLegacyTokenMissingSessionToken(): void {
		$this->manager->method('get')
			->willReturn($this->createMock(IUser::class));
		$this->rememberLoginTokenMapper->method('findByToken')
			->willThrowException(new DoesNotExistException(''));
		$this->config->method('getUserKeys')
			->willReturn(['legacyToken']);
		$this->config->method('getUserValue')
			->willReturn('10000');
		$this->mockRememberMeLifetime();
		$this->tokenProvider->method('getToken')
			->willThrowException(new InvalidTokenException());

		$this->config->expects($this->once())
			->method('deleteUserValue')
			->with('foo', 'login_token', 'legacyToken');
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('deleteByToken');
		$this->session->expects($this->never())
			->method('regenerateId');

		$this->assertFalse($this->userSession->loginWithCookie('foo', 'legacyToken', 'sess321'));
	}

	public function testRememberLoginLegacyTokenIsComparedStrictly(): void {
		$this->manager->method('get')
			->willReturn($this->createMock(IUser::class));
		$this->rememberLoginTokenMapper->method('findByToken')
			->willThrowException(new DoesNotExistException(''));
		$this->config->method('getUserKeys')
			->willReturn(['10']);
		$this->mockRememberMeLifetime();
		$this->config->expects($this->never())
			->method('getUserValue');
		$this->tokenProvider->expects($this->never())
			->method('getToken');

		$this->assertFalse($this->userSession->loginWithCookie('foo', '1e1', 'sess321'));
	}

	public function testRememberLoginInvalidUser(): void {
		$session = $this->createMock(Memory::class);
		$managerMethods = get_class_methods(Manager::class);
		//keep following methods intact in order to ensure hooks are working
		$mockedManagerMethods = array_diff($managerMethods, ['__construct', 'emit', 'listen']);
		$manager = $this->getMockBuilder(Manager::class)
			->onlyMethods($mockedManagerMethods)
			->setConstructorArgs([
				$this->config,
				$this->createMock(ICacheFactory::class),
				$this->createMock(IEventDispatcher::class),
				$this->createMock(LoggerInterface::class),
			])
			->getMock();
		$userSession = $this->getMockBuilder(Session::class)
			//override, otherwise tests will fail because of setcookie()
			->onlyMethods(['setMagicInCookie'])
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->getMock();
		$token = 'goodToken';
		$oldSessionId = 'sess321';

		$session->expects($this->never())
			->method('regenerateId');
		$manager->expects($this->once())
			->method('get')
			->with('foo')
			->willReturn(null);
		$this->rememberLoginTokenMapper->expects($this->never())
			->method('findByToken');

		$this->tokenProvider->expects($this->never())
			->method('renewSessionTokenWithGracePeriod');
		$userSession->expects($this->never())
			->method('setMagicInCookie');
		$session->expects($this->never())
			->method('set')
			->with('user_id', 'foo');

		$granted = $userSession->loginWithCookie('foo', $token, $oldSessionId);

		$this->assertFalse($granted);
	}

	public function testActiveUserAfterSetSession(): void {
		$users = [
			'foo' => new User('foo', null, $this->createMock(IEventDispatcher::class)),
			'bar' => new User('bar', null, $this->createMock(IEventDispatcher::class))
		];

		$manager = $this->getMockBuilder(Manager::class)
			->disableOriginalConstructor()
			->getMock();

		$manager->expects($this->any())
			->method('get')
			->willReturnCallback(function ($uid) use ($users) {
				return $users[$uid];
			});

		$session = new Memory();
		$session->set('user_id', 'foo');
		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods([
				'validateSession'
			])
			->getMock();
		$userSession->expects($this->any())
			->method('validateSession');

		$this->assertEquals($users['foo'], $userSession->getUser());

		$session2 = new Memory();
		$session2->set('user_id', 'bar');
		$userSession->setSession($session2);
		$this->assertEquals($users['bar'], $userSession->getUser());
	}

	public static function dataValidateSessionTokenOwner(): array {
		return [
			'own token' => ['bob', null, true],
			'token of another user' => ['alice', null, false],
			'token of the impersonating user' => ['alice', 'alice', true],
		];
	}

	#[DataProvider(methodName: 'dataValidateSessionTokenOwner')]
	public function testValidateSessionTokenOwner(string $tokenUid, ?string $impersonatingUid, bool $expectLoggedIn): void {
		$session = $this->getMockBuilder(Memory::class)
			->onlyMethods(['getId'])
			->getMock();
		$session->method('getId')
			->willReturn('sessionid');
		$session->set('user_id', 'bob');
		if ($impersonatingUid !== null) {
			$session->set('oldUserId', $impersonatingUid);
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('bob');
		$user->method('isEnabled')
			->willReturn(true);
		$this->manager->method('get')
			->with('bob')
			->willReturn($user);

		$dbToken = new PublicKeyToken();
		$dbToken->setId(42);
		$dbToken->setUid($tokenUid);
		$dbToken->setLoginName($tokenUid);
		$dbToken->setLastCheck(10000);
		$dbToken->setType(IToken::TEMPORARY_TOKEN);
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('sessionid')
			->willReturn($dbToken);
		$this->tokenProvider->expects($expectLoggedIn ? $this->never() : $this->once())
			->method('invalidateToken')
			->with('sessionid');

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$this->manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods([
				'unsetMagicInCookie'
			])
			->getMock();

		if ($expectLoggedIn) {
			$this->assertSame($user, $userSession->getUser());
			$this->assertSame('bob', $session->get('user_id'));
		} else {
			$this->assertNull($userSession->getUser());
			$this->assertNull($session->get('user_id'));
		}
	}

	public function testCreateSessionToken(): void {
		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$user = $this->createMock(IUser::class);
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$requestId = $this->createMock(IRequestId::class);
		$config = $this->createMock(IConfig::class);
		$csrf = $this->getMockBuilder(CsrfTokenManager::class)
			->disableOriginalConstructor()
			->getMock();
		$request = new Request([
			'server' => [
				'HTTP_USER_AGENT' => 'Firefox',
			]
		], $requestId, $config, $csrf);

		$uid = 'user123';
		$loginName = 'User123';
		$password = 'passme';
		$sessionId = 'abcxyz';

		$manager->expects($this->once())
			->method('get')
			->with($uid)
			->willReturn($user);
		$session->expects($this->once())
			->method('getId')
			->willReturn($sessionId);
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with($password)
			->willThrowException(new InvalidTokenException());

		$this->tokenProvider->expects($this->once())
			->method('generateToken')
			->with($sessionId, $uid, $loginName, $password, 'Firefox', IToken::TEMPORARY_TOKEN, IToken::DO_NOT_REMEMBER);

		$this->assertTrue($userSession->createSessionToken($request, $uid, $loginName, $password));
	}

	public static function dataCreateSessionTokenConflict(): array {
		return [
			'same user' => ['user123', true],
			'other user' => ['otheruser', false],
		];
	}

	#[DataProvider(methodName: 'dataCreateSessionTokenConflict')]
	public function testCreateSessionTokenConflict(string $existingUid, bool $expectSuccess): void {
		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$user = $this->createMock(IUser::class);
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$request = new Request([
			'server' => [
				'HTTP_USER_AGENT' => 'Firefox',
			]
		], $this->createMock(IRequestId::class), $this->createMock(IConfig::class), $this->createMock(CsrfTokenManager::class));

		$uid = 'user123';
		$sessionId = 'abcxyz';

		$manager->method('get')
			->with($uid)
			->willReturn($user);
		$session->method('getId')
			->willReturn($sessionId);

		$exception = $this->createMock(DbException::class);
		$exception->method('getReason')->willReturn(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->tokenProvider->expects($this->once())
			->method('generateToken')
			->willThrowException($exception);

		$existing = new PublicKeyToken();
		$existing->setUid($existingUid);
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with($sessionId)
			->willReturn($existing);

		if (!$expectSuccess) {
			$this->expectExceptionMessage('Token conflict handled, but UIDs do not match');
		}
		$this->assertTrue($userSession->createSessionToken($request, $uid, $uid));
	}

	public function testCreateRememberedSessionToken(): void {
		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$user = $this->createMock(IUser::class);
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$requestId = $this->createMock(IRequestId::class);
		$config = $this->createMock(IConfig::class);
		$csrf = $this->getMockBuilder(CsrfTokenManager::class)
			->disableOriginalConstructor()
			->getMock();
		$request = new Request([
			'server' => [
				'HTTP_USER_AGENT' => 'Firefox',
			]
		], $requestId, $config, $csrf);

		$uid = 'user123';
		$loginName = 'User123';
		$password = 'passme';
		$sessionId = 'abcxyz';

		$manager->expects($this->once())
			->method('get')
			->with($uid)
			->willReturn($user);
		$session->expects($this->once())
			->method('getId')
			->willReturn($sessionId);
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with($password)
			->willThrowException(new InvalidTokenException());

		$this->tokenProvider->expects($this->once())
			->method('generateToken')
			->with($sessionId, $uid, $loginName, $password, 'Firefox', IToken::TEMPORARY_TOKEN, IToken::REMEMBER);

		$this->assertTrue($userSession->createSessionToken($request, $uid, $loginName, $password, IToken::REMEMBER));
	}

	public function testCreateSessionTokenWithTokenPassword(): void {
		$manager = $this->getMockBuilder(Manager::class)
			->disableOriginalConstructor()
			->getMock();
		$session = $this->createMock(ISession::class);
		$token = $this->createMock(IToken::class);
		$user = $this->createMock(IUser::class);
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);

		$requestId = $this->createMock(IRequestId::class);
		$config = $this->createMock(IConfig::class);
		$csrf = $this->getMockBuilder(CsrfTokenManager::class)
			->disableOriginalConstructor()
			->getMock();
		$request = new Request([
			'server' => [
				'HTTP_USER_AGENT' => 'Firefox',
			]
		], $requestId, $config, $csrf);

		$uid = 'user123';
		$loginName = 'User123';
		$password = 'iamatoken';
		$realPassword = 'passme';
		$sessionId = 'abcxyz';

		$manager->expects($this->once())
			->method('get')
			->with($uid)
			->willReturn($user);
		$session->expects($this->once())
			->method('getId')
			->willReturn($sessionId);
		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with($password)
			->willReturn($token);
		$this->tokenProvider->expects($this->once())
			->method('getPassword')
			->with($token, $password)
			->willReturn($realPassword);

		$this->tokenProvider->expects($this->once())
			->method('generateToken')
			->with($sessionId, $uid, $loginName, $realPassword, 'Firefox', IToken::TEMPORARY_TOKEN, IToken::DO_NOT_REMEMBER);

		$this->assertTrue($userSession->createSessionToken($request, $uid, $loginName, $password));
	}

	public function testCreateSessionTokenWithNonExistentUser(): void {
		$manager = $this->getMockBuilder(Manager::class)
			->disableOriginalConstructor()
			->getMock();
		$session = $this->createMock(ISession::class);
		$userSession = new Session($manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);
		$request = $this->createMock(IRequest::class);

		$uid = 'user123';
		$loginName = 'User123';
		$password = 'passme';

		$manager->expects($this->once())
			->method('get')
			->with($uid)
			->willReturn(null);

		$this->assertFalse($userSession->createSessionToken($request, $uid, $loginName, $password));
	}

	public function testCreateRememberMeToken(): void {
		$user = $this->createMock(IUser::class);
		$user
			->expects($this->exactly(2))
			->method('getUID')
			->willReturn('UserUid');
		$this->random
			->expects($this->once())
			->method('generate')
			->with(32)
			->willReturn('LongRandomToken');
		$this->rememberLoginTokenMapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (RememberLoginToken $rememberLoginToken): bool {
				return $rememberLoginToken->uid === 'UserUid'
					&& $rememberLoginToken->token === 'LongRandomToken';
			}));
		$this->userSession
			->expects($this->once())
			->method('setMagicInCookie')
			->with('UserUid', 'LongRandomToken');

		$this->userSession->createRememberMeToken($user);
	}

	public function testCreateRememberMeTokenWithAutoLogout(): void {
		$user = $this->createMock(IUser::class);
		$this->config
			->expects($this->once())
			->method('getSystemValueBool')
			->with('auto_logout', false)
			->willReturn(true);
		$this->random
			->expects($this->never())
			->method('generate');
		$this->rememberLoginTokenMapper
			->expects($this->never())
			->method('insert');
		$this->userSession
			->expects($this->never())
			->method('setMagicInCookie');

		$this->userSession->createRememberMeToken($user);
	}

	public static function renewMagicSessionIdData(): array {
		return [
			'cookie holds the old session id' => ['cookies' => ['nc_username' => 'u', 'nc_token' => 't', 'nc_session_id' => 'old'], 'expectRenewal' => true],
			'cookie holds another session id' => ['cookies' => ['nc_username' => 'u', 'nc_token' => 't', 'nc_session_id' => 'other'], 'expectRenewal' => false],
			'no remember-me cookies' => ['cookies' => [], 'expectRenewal' => false],
			'username cookie is an array' => ['cookies' => ['nc_username' => ['u'], 'nc_token' => 't', 'nc_session_id' => 'old'], 'expectRenewal' => false],
			'token cookie is an array' => ['cookies' => ['nc_username' => 'u', 'nc_token' => ['t'], 'nc_session_id' => 'old'], 'expectRenewal' => false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'renewMagicSessionIdData')]
	public function testRenewMagicSessionId(array $cookies, bool $expectRenewal): void {
		$this->userSession->expects($expectRenewal ? $this->once() : $this->never())
			->method('setMagicInCookie')
			->with('u', 't');
		$this->mockRequestCookies($cookies);

		$this->userSession->followRegeneratedSessionId('old', 'new');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(enabled: false)]
	public function testRenewMagicSessionIdFollowsTheCookiesThisRequestSet(): void {
		// The request came with cookies for sess123, then a remember-me login moved its session to sess456
		$this->mockRequestCookies(['nc_username' => 'foo', 'nc_token' => 'oldToken', 'nc_session_id' => 'sess123']);
		/** @var string $sessionId */
		$sessionId = 'sess456';
		/** @var list<string> $issuedFor */
		$issuedFor = [];
		// Read once for every nc_session_id cookie
		$this->session->method('getId')->willReturnCallback(function () use (&$sessionId, &$issuedFor): string {
			$issuedFor[] = $sessionId;
			return $sessionId;
		});
		$userSession = $this->createUserSessionWithRealCookies();
		$userSession->setMagicInCookie('foo', 'newToken');

		// Unlocking a password-protected share in the same request moves the session again
		$sessionId = 'sess789';
		$userSession->followRegeneratedSessionId('sess456', 'sess789');

		$this->assertSame(['sess456', 'sess789'], $issuedFor);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(enabled: false)]
	public function testRenewMagicSessionIdAfterTheCookiesWereRemoved(): void {
		$this->mockRequestCookies(['nc_username' => 'foo', 'nc_token' => 'fooToken', 'nc_session_id' => 'sess123']);
		$userSession = $this->createUserSessionWithRealCookies();

		// Issuing an nc_session_id cookie reads the session id
		$this->session->expects($this->never())
			->method('getId');

		$userSession->unsetMagicInCookie();
		$userSession->followRegeneratedSessionId('sess123', 'sess456');

		$this->assertNull($userSession->getRememberMeCookies());
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(enabled: false)]
	public function testGetRememberMeCookiesThisRequestSetWithoutASession(): void {
		$this->mockRequestCookies(['nc_username' => 'foo', 'nc_token' => 'oldToken', 'nc_session_id' => 'sess123']);
		$this->session->method('getId')->willThrowException(new SessionNotAvailableException());
		$userSession = $this->createUserSessionWithRealCookies();

		$userSession->setMagicInCookie('foo', 'newToken');

		$this->assertNull($userSession->getRememberMeCookies());
	}

	public static function rememberMeCookiesData(): array {
		$cookies = ['nc_username' => 'foo', 'nc_token' => 'fooToken', 'nc_session_id' => 'sess123'];
		return [
			'all three are strings' => ['cookies' => $cookies, 'expected' => $cookies],
			'no session id cookie' => ['cookies' => ['nc_username' => 'foo', 'nc_token' => 'fooToken'], 'expected' => null],
			'token cookie is an array' => ['cookies' => ['nc_token' => ['fooToken']] + $cookies, 'expected' => null],
		];
	}

	#[DataProvider(methodName: 'rememberMeCookiesData')]
	public function testGetRememberMeCookiesTheRequestCameWith(array $cookies, ?array $expected): void {
		$this->mockRequestCookies($cookies);

		$this->assertSame($expected, $this->userSession->getRememberMeCookies());
	}

	public function testEndInactiveSessionKeepsTheRememberMeCookies(): void {
		$this->mockRequestCookies(['nc_username' => 'foo', 'nc_token' => 'fooToken', 'nc_session_id' => 'sess123']);
		$this->userSession->setVolatileActiveUser($this->createMock(IUser::class));

		$this->session->expects($this->once())
			->method('clear');
		$this->userSession->expects($this->never())
			->method('unsetMagicInCookie');
		$this->tokenProvider->expects($this->never())
			->method($this->anything());
		$this->dispatcher->expects($this->never())
			->method('dispatchTyped');

		$this->userSession->endInactiveSession();

		$this->assertNull($this->userSession->getUser());
	}

	public static function endInactiveSessionLogsOutData(): array {
		$cookies = ['nc_username' => 'foo', 'nc_token' => 'fooToken', 'nc_session_id' => 'sess123'];
		return [
			'no remember-me cookies' => ['cookies' => []],
			'no username cookie' => ['cookies' => ['nc_token' => 'fooToken', 'nc_session_id' => 'sess123']],
			'no token cookie' => ['cookies' => ['nc_username' => 'foo', 'nc_session_id' => 'sess123']],
			'no session id cookie' => ['cookies' => ['nc_username' => 'foo', 'nc_token' => 'fooToken']],
			'username cookie is an array' => ['cookies' => ['nc_username' => ['foo']] + $cookies],
			'token cookie is an array' => ['cookies' => ['nc_token' => ['fooToken']] + $cookies],
			'session id cookie is an array' => ['cookies' => ['nc_session_id' => ['sess123']] + $cookies],
		];
	}

	#[DataProvider(methodName: 'endInactiveSessionLogsOutData')]
	public function testEndInactiveSessionLogsOut(array $cookies): void {
		$this->mockRequestCookies($cookies);

		$this->userSession->expects($this->once())
			->method('unsetMagicInCookie');
		$this->session->expects($this->once())
			->method('clear');

		$this->userSession->endInactiveSession();
	}

	public function testFollowRegeneratedSessionIdWithoutTheSessionTokenLogsOut(): void {
		$session = new Memory();
		$session->set('user_id', 'foo');
		$session->set('loginname', 'foo');
		$session->set('token-id', 42);
		$userSession = $this->createUserSessionWithRealCookies($session);
		// A concurrent request moved it first
		$this->tokenProvider->method('renewSessionToken')
			->willThrowException(new InvalidTokenException());

		$userSession->followRegeneratedSessionId('oldId', 'newId');

		$this->assertFalse($session->exists('user_id'));
		$this->assertFalse($session->exists('loginname'));
		$this->assertFalse($session->exists('token-id'));
	}

	public function testFollowRegeneratedSessionIdWithoutTheSessionTokenKeepsTheRememberMeCookies(): void {
		$this->mockRequestCookies(['nc_username' => 'foo', 'nc_token' => 'fooToken', 'nc_session_id' => 'oldId']);
		$this->session->method('exists')->with('app_password')->willReturn(false);
		$this->session->method('get')->willReturnMap([['user_id', 'foo']]);
		$this->tokenProvider->method('renewSessionToken')
			->willThrowException(new InvalidTokenException());

		$this->userSession->expects($this->never())
			->method('unsetMagicInCookie');
		$this->userSession->expects($this->never())
			->method('setMagicInCookie');
		$this->tokenProvider->expects($this->never())
			->method('invalidateToken');

		$this->userSession->followRegeneratedSessionId('oldId', 'newId');
	}

	public function testFollowRegeneratedSessionIdKeepsAppPasswordSessions(): void {
		$session = new Memory();
		$session->set('app_password', 'appPasswordToken');
		$session->set('user_id', 'foo');
		$userSession = $this->createUserSessionWithRealCookies($session);
		// Their session id has no session token
		$this->tokenProvider->method('renewSessionToken')
			->willThrowException(new InvalidTokenException());

		$userSession->followRegeneratedSessionId('oldId', 'newId');

		$this->assertSame('foo', $session->get('user_id'));
	}

	private function createUserSessionWithRealCookies(?ISession $session = null): Session {
		return new Session($this->manager, $session ?? $this->session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher);
	}

	private function mockRememberMeLifetime(): void {
		$this->config->method('getSystemValueInt')
			->willReturnMap([['remember_login_cookie_lifetime', self::REMEMBER_ME_LIFETIME, self::REMEMBER_ME_LIFETIME]]);
	}

	private function mockRequestCookies(array $cookies): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getCookie')->willReturnCallback(fn (string $key) => $cookies[$key] ?? null);
		$this->overwriteService(IRequest::class, $request);
	}

	public function testTryBasicAuthLoginValid(): void {
		$request = $this->createMock(Request::class);
		$request->method('__get')
			->willReturn([
				'PHP_AUTH_USER' => 'username',
				'PHP_AUTH_PW' => 'password',
			]);
		$request->method('__isset')
			->with('server')
			->willReturn(true);

		$davAuthenticatedSet = false;

		$this->session
			->method('set')
			->willReturnCallback(function (string $k, $v) use (&$davAuthenticatedSet): void {
				switch ($k) {
					case Auth::DAV_AUTHENTICATED:
						$davAuthenticatedSet = $v;
						return;
					default:
						throw new \Exception();
				}
			});

		/** @var Session&MockObject $userSession */
		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([
				$this->manager,
				$this->session,
				$this->timeFactory,
				$this->tokenProvider,
				$this->config,
				$this->random,
				$this->lockdownManager,
				$this->logger,
				$this->dispatcher
			])
			->onlyMethods([
				'logClientIn',
				'getUser',
			])
			->getMock();

		$userSession->expects($this->once())
			->method('logClientIn')
			->with(
				$this->equalTo('username'),
				$this->equalTo('password'),
				$this->equalTo($request),
				$this->equalTo($this->throttler)
			)->willReturn(true);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('username');

		$userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$this->assertTrue($userSession->tryBasicAuthLogin($request, $this->throttler));

		/** @var string|false $davAuthenticatedSet */
		$this->assertSame('username', $davAuthenticatedSet);
	}

	public function testTryBasicAuthLoginNoLogin(): void {
		$request = $this->createMock(Request::class);
		$request->method('__get')
			->willReturn([]);
		$request->method('__isset')
			->with('server')
			->willReturn(true);

		$this->session->expects($this->never())
			->method($this->anything());

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([
				$this->manager,
				$this->session,
				$this->timeFactory,
				$this->tokenProvider,
				$this->config,
				$this->random,
				$this->lockdownManager,
				$this->logger,
				$this->dispatcher
			])
			->onlyMethods([
				'logClientIn',
			])
			->getMock();

		$userSession->expects($this->never())
			->method('logClientIn');

		$this->assertFalse($userSession->tryBasicAuthLogin($request, $this->throttler));
	}

	public function testUpdateTokens(): void {
		$this->tokenProvider->expects($this->once())
			->method('updatePasswords')
			->with('uid', 'pass');

		$this->userSession->updateTokens('uid', 'pass');
	}

	public function testLogClientInThrottlerUsername(): void {
		$manager = $this->createMock(Manager::class);
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['loginWithCredentials', 'supportsCookies', 'createSessionToken', 'getUser'])
			->getMock();

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('I-AM-A-PASSWORD')
			->willReturn($this->createMock(IToken::class));
		$userSession->expects($this->once())
			->method('loginWithCredentials')
			->with('john', 'I-AM-A-PASSWORD')
			->willReturn(false);

		$session->expects($this->never())
			->method('set');
		$request
			->method('getRemoteAddress')
			->willReturn('192.168.0.1');
		$this->throttler
			->expects($this->exactly(2))
			->method('sleepDelayOrThrowOnMax')
			->with('192.168.0.1');
		$this->throttler
			->expects($this->any())
			->method('getDelay')
			->with('192.168.0.1')
			->willReturn(0);

		$this->throttler
			->expects($this->once())
			->method('registerUniqueAttempt')
			->with('login', '192.168.0.1', ['john','I-AM-A-PASSWORD'], ['user' => 'john']);
		$this->dispatcher
			->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event): void {
					if ($event instanceof LoginFailed) {
						$this->assertEquals($event, new LoginFailed('john', 'I-AM-A-PASSWORD'));
					} elseif ($event instanceof BeforeUserLoggedInEvent) {
						$this->assertEquals($event, new BeforeUserLoggedInEvent('john', 'I-AM-A-PASSWORD'));
					} else {
						$this->fail('Unexpected event');
					}
				}
			);

		$this->assertFalse($userSession->logClientIn('john', 'I-AM-A-PASSWORD', $request, $this->throttler));
	}

	public function testLogClientInThrottlerEmail(): void {
		$manager = $this->createMock(Manager::class);
		$manager
			->method('getUserNameFromLoginName')
			->willReturnArgument(0);
		$session = $this->createMock(ISession::class);
		$request = $this->createMock(IRequest::class);

		$userSession = $this->getMockBuilder(Session::class)
			->setConstructorArgs([$manager, $session, $this->timeFactory, $this->tokenProvider, $this->config, $this->random, $this->lockdownManager, $this->logger, $this->dispatcher])
			->onlyMethods(['loginWithCredentials', 'supportsCookies', 'createSessionToken', 'getUser'])
			->getMock();

		$this->tokenProvider->expects($this->once())
			->method('getToken')
			->with('I-AM-A-PASSWORD')
			->willThrowException(new InvalidTokenException());
		$userSession->expects($this->once())
			->method('loginWithCredentials')
			->with('john@foo.bar', 'I-AM-A-PASSWORD')
			->willReturn(false);
		$manager
			->method('getByEmail')
			->with('john@foo.bar')
			->willReturn([]);

		$session->expects($this->never())
			->method('set');
		$request
			->method('getRemoteAddress')
			->willReturn('192.168.0.1');
		$this->throttler
			->expects($this->exactly(2))
			->method('sleepDelayOrThrowOnMax')
			->with('192.168.0.1');
		$this->throttler
			->expects($this->any())
			->method('getDelay')
			->with('192.168.0.1')
			->willReturn(0);

		$this->throttler
			->expects($this->once())
			->method('registerUniqueAttempt')
			->with('login', '192.168.0.1', ['john@foo.bar','I-AM-A-PASSWORD'], ['user' => 'john@foo.bar']);
		$this->dispatcher
			->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(
				function (Event $event): void {
					if ($event instanceof LoginFailed) {
						$this->assertEquals($event, new LoginFailed('john@foo.bar', 'I-AM-A-PASSWORD'));
					} elseif ($event instanceof BeforeUserLoggedInEvent) {
						$this->assertEquals($event, new BeforeUserLoggedInEvent('john@foo.bar', 'I-AM-A-PASSWORD'));
					} else {
						$this->fail('Unexpected event');
					}
				}
			);

		$this->assertFalse($userSession->logClientIn('john@foo.bar', 'I-AM-A-PASSWORD', $request, $this->throttler));
	}

}
