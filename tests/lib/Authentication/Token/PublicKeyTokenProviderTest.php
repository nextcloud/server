<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Authentication\Token;

use Doctrine\DBAL\Exception\DeadlockException;
use OC\Authentication\Exceptions\ExpiredTokenException;
use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Exceptions\PasswordlessTokenException;
use OC\Authentication\Exceptions\TokenMaxLifetimeExpiredException;
use OC\Authentication\Exceptions\WipeTokenException;
use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\PublicKeyTokenMapper;
use OC\Authentication\Token\PublicKeyTokenProvider;
use OC\Authentication\Token\TokenOrigin;
use OC\DB\Exceptions\DbalException;
use OC\Memcache\ArrayCache;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Events\TokenInvalidatedEvent;
use OCP\Authentication\Exceptions\InvalidTokenException as OCPInvalidTokenException;
use OCP\Authentication\Token\IToken;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Security\IHasher;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PublicKeyTokenProviderTest extends TestCase {
	private PublicKeyTokenProvider $tokenProvider;

	private PublicKeyTokenMapper&MockObject $mapper;
	private IConfig&MockObject $config;
	private IDBConnection&MockObject $db;
	private LoggerInterface&MockObject $logger;
	private ITimeFactory&MockObject $timeFactory;
	private ICacheFactory&MockObject $cacheFactory;
	private ICache&MockObject $cache;

	private int $time;
	private IHasher $hasher;
	private ICrypto $crypto;
	private IEventDispatcher&MockObject $eventDispatcher;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->mapper = $this->createMock(PublicKeyTokenMapper::class);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getSystemValue')
			->willReturnMap([
				['openssl', [], []],
			]);
		$this->config->method('getSystemValueString')
			->willReturnMap([
				['secret', '', '1f4h9s'],
			]);
		$this->db = $this->createMock(IDBConnection::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->time = 1313131;
		$this->timeFactory->method('getTime')
			->willReturnCallback(fn () => $this->time);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cache = $this->createMock(ICache::class);
		$this->cacheFactory->method('createInMemory')->willReturn($this->cache);

		$this->hasher = Server::get(IHasher::class);
		$this->crypto = Server::get(ICrypto::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);

		$this->tokenProvider = new PublicKeyTokenProvider(
			$this->mapper,
			$this->crypto,
			$this->config,
			$this->db,
			$this->logger,
			$this->timeFactory,
			$this->hasher,
			$this->cacheFactory,
			$this->eventDispatcher,
		);
	}

	public function testGenerateToken(): void {
		$token = 'tokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'passme';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);

		$this->assertInstanceOf(PublicKeyToken::class, $actual);
		$this->assertSame($uid, $actual->getUID());
		$this->assertSame($user, $actual->getLoginName());
		$this->assertSame($name, $actual->getName());
		$this->assertSame(IToken::DO_NOT_REMEMBER, $actual->getRemember());
		$this->assertSame($password, $this->tokenProvider->getPassword($actual, $token));
	}

	public function testGenerateTokenStoresOrigin(): void {
		$withOrigin = $this->tokenProvider->generateToken('tokentokentokentokentoken', 'user', 'User', null, 'Test token', IToken::PERMANENT_TOKEN, origin: TokenOrigin::OAuth2);
		$withoutOrigin = $this->tokenProvider->generateToken('othertokentokentokentoken', 'user', 'User', null, 'Test token', IToken::PERMANENT_TOKEN);

		$this->assertSame('oauth2', $withOrigin->getOrigin());
		$this->assertNull($withoutOrigin->getOrigin());
	}

	public static function maxLifetimeData(): array {
		return [
			'permanent, no limit' => [IToken::PERMANENT_TOKEN, 0, null, null],
			'permanent, limited' => [IToken::PERMANENT_TOKEN, 3600, null, 3600],
			'permanent, limited, explicit no expiry' => [IToken::PERMANENT_TOKEN, 3600, 0, 3600],
			'permanent, limited, explicit shorter' => [IToken::PERMANENT_TOKEN, 3600, 60, 60],
			'permanent, limited, explicit longer' => [IToken::PERMANENT_TOKEN, 3600, 7200, 3600],
			'temporary, limited' => [IToken::TEMPORARY_TOKEN, 3600, null, null],
			'one-time, limited' => [IToken::ONETIME_TOKEN, 3600, null, 120],
		];
	}

	/**
	 * @param ?int $expiresIn explicit expiration passed to generateToken(), relative to now (0 stays 0)
	 * @param ?int $expectedExpiresIn expected expiration, relative to now
	 */
	#[DataProvider('maxLifetimeData')]
	public function testGenerateTokenMaxLifetime(int $type, int $maxLifetime, ?int $expiresIn, ?int $expectedExpiresIn): void {
		$this->config->method('getSystemValueInt')
			->willReturnCallback(fn (string $key, int $default) => $key === 'token_auth_max_lifetime' ? $maxLifetime : $default);

		$expires = $expiresIn ? $this->time + $expiresIn : $expiresIn;
		$actual = $this->tokenProvider->generateToken('tokentokentokentokentoken', 'user', 'User', 'passme', 'Test token', $type, IToken::DO_NOT_REMEMBER, null, $expires);

		$this->assertSame($expectedExpiresIn === null ? null : $this->time + $expectedExpiresIn, $actual->getExpires());
		$this->assertSame($type === IToken::PERMANENT_TOKEN && $maxLifetime > 0 ? $this->time + $maxLifetime : null, $actual->getMaxExpires());
	}

	public function testGetTokenAfterMaxLifetime(): void {
		$this->config->method('getSystemValueInt')
			->willReturnCallback(fn (string $key, int $default) => $key === 'token_auth_max_lifetime' ? 3600 : $default);
		$actual = $this->tokenProvider->generateToken('tokentokentokentokentoken', 'user', 'User', 'passme', 'Test token', IToken::PERMANENT_TOKEN);
		$this->mapper->method('getToken')
			->willReturn($actual);

		$this->time += 3600;
		$this->assertSame($actual, $this->tokenProvider->getToken('tokentokentokentokentoken'));

		$this->time += 1;
		$this->expectException(TokenMaxLifetimeExpiredException::class);
		$this->tokenProvider->getToken('tokentokentokentokentoken');
	}

	public function testGetTokenAfterMaxLifetimeWithRenewedExpires(): void {
		$this->config->method('getSystemValueInt')
			->willReturnCallback(fn (string $key, int $default) => $key === 'token_auth_max_lifetime' ? 3600 : $default);
		$actual = $this->tokenProvider->generateToken('tokentokentokentokentoken', 'user', 'User', 'passme', 'Test token', IToken::PERMANENT_TOKEN);
		$this->mapper->method('getToken')
			->willReturn($actual);

		$this->time += 3601;
		$actual->setExpires($this->time + 3600);

		$this->expectException(TokenMaxLifetimeExpiredException::class);
		$this->tokenProvider->getToken('tokentokentokentokentoken');
	}

	public function testGenerateTokenNoPassword(): void {
		$token = 'tokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'passme';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, false],
			]);
		$this->expectException(PasswordlessTokenException::class);

		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);

		$this->assertInstanceOf(PublicKeyToken::class, $actual);
		$this->assertSame($uid, $actual->getUID());
		$this->assertSame($user, $actual->getLoginName());
		$this->assertSame($name, $actual->getName());
		$this->assertSame(IToken::DO_NOT_REMEMBER, $actual->getRemember());
		$this->tokenProvider->getPassword($actual, $token);
	}

	public function testGenerateTokenRejectsPasswordAboveStorageLimit(): void {
		$password = str_repeat('e', IUserManager::MAX_PASSWORD_LENGTH + 1);
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$this->mapper->expects($this->never())
			->method('insert');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage(sprintf(
			'Storing an encrypted password longer than %d bytes in an authentication token is not supported.',
			IUserManager::MAX_PASSWORD_LENGTH,
		));

		$this->tokenProvider->generateToken(
			'tokentokentokentokentoken',
			'user',
			'User',
			$password,
			$name,
			IToken::PERMANENT_TOKEN,
			IToken::DO_NOT_REMEMBER,
		);
	}

	public function testGenerateTokenDoesNotStoreLongPasswordWhenStorageIsDisabled(): void {
		$password = str_repeat('a', IUserManager::MAX_PASSWORD_LENGTH + 1);

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, false],
			]);

		$actual = $this->tokenProvider->generateToken(
			'tokentokentokentokentoken',
			'user',
			'User',
			$password,
			'Test token',
			IToken::PERMANENT_TOKEN,
			IToken::DO_NOT_REMEMBER,
		);

		$this->assertSame(2048, $this->getPublicKeyBits($actual));
		$this->assertNull($actual->getPassword());
		$this->assertNull($actual->getPasswordHash());
	}

	private function getPublicKeyBits(PublicKeyToken $token): int {
		$publicKey = openssl_pkey_get_public($token->getPublicKey());
		$this->assertNotFalse($publicKey);

		$details = openssl_pkey_get_details($publicKey);
		$this->assertIsArray($details);

		return $details['bits'];
	}

	public function testGenerateTokenUses2048BitKeyAtOaepLimit(): void {
		// 214 = PublicKeyTokenProvider::RSA_2048_OAEP_MAX_PLAINTEXT_LENGTH
		$password = str_repeat('a', 214);

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$actual = $this->tokenProvider->generateToken(
			'tokentokentokentokentoken',
			'user',
			'User',
			$password,
			'Test token',
			IToken::PERMANENT_TOKEN,
			IToken::DO_NOT_REMEMBER,
		);

		$this->assertSame(2048, $this->getPublicKeyBits($actual));
		$this->assertSame(
			$password,
			$this->tokenProvider->getPassword($actual, 'tokentokentokentokentoken'),
		);
	}

	public function testGenerateTokenUses4096BitKeyAboveOaepLimit(): void {
		// 215 = PublicKeyTokenProvider::RSA_2048_OAEP_MAX_PLAINTEXT_LENGTH + 1
		$password = str_repeat('a', 215);

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$actual = $this->tokenProvider->generateToken(
			'tokentokentokentokentoken',
			'user',
			'User',
			$password,
			'Test token',
			IToken::PERMANENT_TOKEN,
			IToken::DO_NOT_REMEMBER,
		);

		$this->assertSame(4096, $this->getPublicKeyBits($actual));
		$this->assertSame(
			$password,
			$this->tokenProvider->getPassword($actual, 'tokentokentokentokentoken'),
		);
	}

	public function testGenerateTokenInvalidName(): void {
		$token = 'tokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'passme';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12'
			. 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12'
			. 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12'
			. 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);

		$this->assertInstanceOf(PublicKeyToken::class, $actual);
		$this->assertSame($uid, $actual->getUID());
		$this->assertSame($user, $actual->getLoginName());
		$this->assertSame('User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12User-Agent: Mozill…', $actual->getName());
		$this->assertSame(IToken::DO_NOT_REMEMBER, $actual->getRemember());
		$this->assertSame($password, $this->tokenProvider->getPassword($actual, $token));
	}

	public function testUpdateToken(): void {
		$tk = new PublicKeyToken();
		$this->mapper->expects($this->once())
			->method('updateActivity')
			->with($tk, $this->time);
		$tk->setLastActivity($this->time - 200);
		$tk->setToken('token');
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$this->tokenProvider->updateTokenActivity($tk);

		$this->assertEquals($this->time, $tk->getLastActivity());
	}

	public function testUpdateTokenDebounce(): void {
		$tk = new PublicKeyToken();
		$this->config->method('getSystemValueInt')
			->willReturnCallback(function ($value, $default) {
				return $default;
			});
		$tk->setLastActivity($this->time - 30);

		$this->mapper->expects($this->never())
			->method('updateActivity')
			->with($tk, $this->time);

		$this->tokenProvider->updateTokenActivity($tk);
	}

	public function testGetTokenByUser(): void {
		$this->mapper->expects($this->once())
			->method('getTokenByUser')
			->with('uid')
			->willReturn(['token']);

		$this->assertEquals(['token'], $this->tokenProvider->getTokenByUser('uid'));
	}

	public function testGetAllTokensByUser(): void {
		$tokens = (fn () => yield new PublicKeyToken())();
		$this->mapper->expects($this->once())
			->method('getAllTokensByUser')
			->with('uid')
			->willReturn($tokens);

		$this->assertSame($tokens, $this->tokenProvider->getAllTokensByUser('uid'));
	}

	public function testGetPassword(): void {
		$token = 'tokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'passme';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);

		$this->assertSame($password, $this->tokenProvider->getPassword($actual, $token));
	}

	public function testGetPasswordPasswordLessToken(): void {
		$this->expectException(PasswordlessTokenException::class);

		$token = 'token1234';
		$tk = new PublicKeyToken();
		$tk->setPassword(null);

		$this->tokenProvider->getPassword($tk, $token);
	}

	public function testGetPasswordInvalidToken(): void {
		$this->expectException(InvalidTokenException::class);

		$token = 'tokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'passme';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);

		$this->mapper->expects($this->once())
			->method('invalidate')
			->with(hash('sha512', 'wrongtoken'));

		$this->tokenProvider->getPassword($actual, 'wrongtoken');
	}

	public function testSetPassword(): void {
		$token = 'tokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'passme';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);

		$this->mapper->method('getTokenByUser')
			->with('user')
			->willReturn([$actual]);

		$newpass = 'newpass';
		$this->mapper->expects($this->once())
			->method('update')
			->with($this->callback(function ($token) use ($newpass) {
				return $newpass === $this->tokenProvider->getPassword($token, 'tokentokentokentokentoken');
			}));

		$this->tokenProvider->setPassword($actual, $token, $newpass);

		$this->assertSame($newpass, $this->tokenProvider->getPassword($actual, 'tokentokentokentokentoken'));
		$this->assertTrue($this->hasher->verify(sha1($newpass) . $newpass, $actual->getPasswordHash()));
	}

	public function testSetPasswordFailsWhenExistingKeyIsTooSmall(): void {
		$tokenId = 'tokentokentokentokentoken';

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$token = $this->tokenProvider->generateToken(
			$tokenId,
			'user',
			'User',
			'short-password',
			'Test token',
			IToken::PERMANENT_TOKEN,
			IToken::DO_NOT_REMEMBER,
		);

		$this->assertSame(2048, $this->getPublicKeyBits($token));

		$this->mapper->method('getTokenByUser')
			->with('user')
			->willReturn([$token]);

		$this->logger->expects($this->once())
			->method('critical')
			->with($this->stringStartsWith('Something is wrong with your openssl setup:'));

		$this->mapper->expects($this->never())
			->method('update');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('OpenSSL reported a problem');

		$this->tokenProvider->setPassword(
			$token,
			$tokenId,
			// 215 = PublicKeyTokenProvider::RSA_2048_OAEP_MAX_PLAINTEXT_LENGTH + 1
			str_repeat('a', 215),
		);
	}

	public function testSetPasswordInvalidToken(): void {
		$this->expectException(InvalidTokenException::class);

		$token = $this->createMock(IToken::class);
		$tokenId = 'token123';
		$password = '123456';

		$this->tokenProvider->setPassword($token, $tokenId, $password);
	}

	public function testInvalidateToken(): void {
		$token = $this->loginToken(42, null);
		$sibling = $this->loginToken(43, 42);
		$this->mapper->method('getToken')
			->with(hash('sha512', 'token7' . '1f4h9s'))
			->willReturn($token);
		$this->mockLogin($token, $sibling);
		$deleted = $this->recordDeletedTokens();
		// A token stored while the instance had no secret
		$this->mapper->expects($this->once())
			->method('invalidate')
			->with(hash('sha512', 'token7'));

		$this->tokenProvider->invalidateToken('token7');

		$this->assertSame([42, 43], $deleted->getArrayCopy());
	}

	public function testInvalidateTokenThatIsNotStored(): void {
		$this->mapper->method('getToken')
			->willThrowException(new DoesNotExistException('nope'));
		$this->mapper->expects($this->never())
			->method('getTokensOfLogin');
		$this->mapper->expects($this->once())
			->method('invalidate')
			->with(hash('sha512', 'token7'));

		$this->tokenProvider->invalidateToken('token7');
	}

	public function testInvalidateTokenById(): void {
		$this->mockLogin($this->loginToken(42, null), $this->loginToken(43, 42));
		$deleted = $this->recordDeletedTokens();
		$this->eventDispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->with($this->isInstanceOf(TokenInvalidatedEvent::class));

		$this->assertTrue($this->tokenProvider->invalidateTokenById('user', 43));

		$this->assertSame([42, 43], $deleted->getArrayCopy());
	}

	public function testInvalidateTokenByIdOfALoginWhoseFirstTokenIsGone(): void {
		$this->mockLogin($this->loginToken(43, 42));
		$deleted = $this->recordDeletedTokens();

		$this->assertTrue($this->tokenProvider->invalidateTokenById('user', 42));

		$this->assertSame([43], $deleted->getArrayCopy());
	}

	public function testInvalidateTokenByIdOfAnInvalidatedLogin(): void {
		$this->mapper->method('getTokenById')
			->willThrowException(new DoesNotExistException('nope'));
		$this->mapper->method('getTokensOfLogin')
			->willReturn([]);
		$this->mapper->expects($this->never())
			->method('delete');

		$this->assertFalse($this->tokenProvider->invalidateTokenById('user', 42));
	}

	public function testInvalidateTokenByIdOfALoginInvalidatedWhileWaitingForTheLock(): void {
		$this->mapper->method('getTokensOfLogin')
			->willReturnOnConsecutiveCalls([$this->loginToken(42, null)], []);
		$this->mapper->method('getTokenById')
			->willReturnCallback(fn (int $id, bool $forUpdate = false): PublicKeyToken => $forUpdate
				? throw new DoesNotExistException('nope')
				: $this->loginToken($id, null));
		$this->mapper->expects($this->never())
			->method('delete');
		$this->eventDispatcher->expects($this->never())
			->method('dispatchTyped');

		$this->assertFalse($this->tokenProvider->invalidateTokenById('user', 42));
	}

	public function testInvalidateTokenByIdAlsoInvalidatesTokensRenewedTwiceWhileWaitingForTheLocks(): void {
		// Token 42 is renewed into 43 while this request waits for its lock, and 43 into 44
		$this->mapper->expects($this->exactly(4))
			->method('getTokensOfLogin')
			->with('user', 42)
			->willReturnOnConsecutiveCalls(
				[$this->loginToken(42, null)],
				[$this->loginToken(43, 42)],
				[$this->loginToken(44, 42)],
				[$this->loginToken(44, 42)],
			);
		$locked = [];
		$this->mapper->method('getTokenById')
			->willReturnCallback(function (int $id, bool $forUpdate = false) use (&$locked): PublicKeyToken {
				if ($forUpdate) {
					$locked[] = $id;
					if ($id !== 44) {
						throw new DoesNotExistException('nope');
					}
				}
				return $this->loginToken($id, $id === 42 ? null : 42);
			});
		$deleted = $this->recordDeletedTokens();

		$this->tokenProvider->invalidateTokenById('user', 42);

		$this->assertSame([42, 43, 44], $locked);
		$this->assertSame([44], $deleted->getArrayCopy());
	}

	public function testUpdateLoginKeepsWhatWasChangedWhileWaitingForTheLock(): void {
		$scanned = $this->loginToken(42, null);
		$scanned->setName('Firefox');
		$locked = $this->loginToken(42, null);
		$locked->setName('Laptop');
		$this->mapper->method('getTokensOfLogin')
			->willReturn([$scanned]);
		$this->mapper->method('getTokenById')
			->willReturnCallback(fn (int $id, bool $forUpdate = false): PublicKeyToken => $forUpdate ? $locked : $scanned);
		$this->mapper->expects($this->once())
			->method('update')
			->with($locked);

		$this->tokenProvider->updateLogin('user', 42, null, [IToken::SCOPE_FILESYSTEM => false]);

		$this->assertSame('Laptop', $locked->getName());
		$this->assertSame([IToken::SCOPE_FILESYSTEM => false], $locked->getScopeAsArray());
	}

	public static function retriedTransactionData(): array {
		// Each with what every attempt has to run again
		$cases = [
			'renewal' => [
				'transaction' => static fn (PublicKeyTokenProvider $provider) => $provider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken'),
				'repeated' => ['getTokenById', 'deleteSessionToken', 'insert'],
			],
			'change of a login' => [
				'transaction' => static fn (PublicKeyTokenProvider $provider) => $provider->invalidateTokenById('user', 9),
				'repeated' => ['getTokensOfLogin', 'delete'],
			],
			'password change' => [
				'transaction' => static fn (PublicKeyTokenProvider $provider, PublicKeyToken $token) => $provider->setPassword($token, 'sourceIdtokentokentokentoken', 'password'),
				'repeated' => ['deleteTempToken', 'getTokenByUser', 'update'],
			],
			'password update' => [
				'transaction' => static fn (PublicKeyTokenProvider $provider) => $provider->updatePasswords('user', 'password'),
				'repeated' => ['getTokenByUser', 'invalidate'],
			],
			'invalidation of unused tokens' => [
				'transaction' => static fn (PublicKeyTokenProvider $provider) => $provider->invalidateLastUsedBefore('user', 1000),
				'repeated' => ['invalidateLastUsedBefore'],
			],
		];
		$data = [];
		foreach ($cases as $name => $case) {
			$data[$name] = [...$case, 'nested' => false];
			$data[$name . ' inside another transaction'] = [...$case, 'nested' => true];
		}
		return $data;
	}

	#[DataProvider(methodName: 'retriedTransactionData')]
	public function testOnlyTheOutermostTransactionIsRetriedAfterADeadlock(\Closure $transaction, array $repeated, bool $nested): void {
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$token = $this->sessionToken();
		$token->setPasswordHash('outdated');
		/** @var array<string, array<int, true>> $calls The attempts that called the method */
		$calls = [];
		$attempt = 0;
		$this->db->method('beginTransaction')->willReturnCallback(function () use (&$attempt): void {
			$attempt++;
		});
		$results = [
			'getToken' => $token,
			'getTokenById' => $token,
			'getTokensOfLogin' => [$token],
			'getTokenByUser' => [$token],
			'deleteSessionToken' => true,
			'invalidateLastUsedBefore' => 1,
			'insert' => $token,
			'update' => $token,
			'delete' => $token,
			'deleteTempToken' => null,
			'invalidate' => null,
		];
		foreach ($results as $method => $result) {
			$this->mapper->method($method)->willReturnCallback(function () use (&$calls, &$attempt, $method, $result): mixed {
				$calls[$method][$attempt] = true;
				// Every attempt reads rows of its own
				return is_array($result) ? array_map(static fn (PublicKeyToken $token): PublicKeyToken => clone $token, $result) : $result;
			});
		}
		$this->db->method('inTransaction')->willReturn($nested);
		$attempts = $nested ? 1 : 2;
		$this->db->expects($this->exactly($attempts))
			->method('commit')
			->willReturnCallback(function () use (&$attempt): void {
				if ($attempt === 1) {
					throw DbalException::wrap($this->createMock(DeadlockException::class));
				}
			});

		try {
			$transaction($this->tokenProvider, $token);
			$this->assertFalse($nested);
		} catch (DbalException) {
			$this->assertTrue($nested);
		}

		foreach ($repeated as $method) {
			$this->assertSame(range(1, $attempts), array_keys($calls[$method]), $method . ' must run in every attempt and only inside the transaction');
		}
	}

	public static function secretsData(): array {
		return [
			'password change' => [
				'call' => static fn (PublicKeyTokenProvider $provider, PublicKeyToken $token) => $provider->setPassword($token, 'sessionIdtokentokentokentoken', 'secret password'),
				'hidden' => ['setPassword' => [1, 2]],
			],
			'renewal' => [
				'call' => static fn (PublicKeyTokenProvider $provider) => $provider->renewSessionToken('sessionIdtokentokentokentoken', 'newIdtokentokentokentoken'),
				'hidden' => ['renew' => [0, 1], 'newSessionTokenOfLogin' => [1, 2, 3]],
			],
			'new token' => [
				'call' => static fn (PublicKeyTokenProvider $provider) => $provider->generateToken('sessionIdtokentokentokentoken', 'user', 'User', str_repeat('e', 500), 'Firefox'),
				'hidden' => ['newToken' => [0, 3]],
			],
		];
	}

	#[DataProvider(methodName: 'secretsData')]
	public function testSecretsAreKeptOutOfExceptions(\Closure $call, array $hidden): void {
		$token = $this->loginToken(42, null);
		$token->setPassword('encrypted password');
		$token->setPrivateKey('not encrypted with this session id');
		$token->setPublicKey('public key');
		$this->db->method('inTransaction')->willReturn(true);
		$this->mapper->method('getToken')->willReturn($token);
		$this->mapper->method('getTokenById')->willReturn($token);
		$this->mapper->method('deleteTempToken')->willReturnCallback(fn () => throw new \LogicException('failed'));
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$ignoreArgs = ini_set('zend.exception_ignore_args', '0');
		$frames = [];

		try {
			$call($this->tokenProvider, $token);
		} catch (\LogicException|\RuntimeException|InvalidTokenException $e) {
			$frames = $e->getTrace();
		} finally {
			ini_set('zend.exception_ignore_args', (string)$ignoreArgs);
		}

		foreach ($hidden as $function => $positions) {
			$args = array_column($frames, 'args', 'function');
			$this->assertArrayHasKey($function, $args);
			foreach ($positions as $position) {
				$this->assertInstanceOf(\SensitiveParameterValue::class, $args[$function][$position], $function . ' ' . $position);
			}
		}
	}

	public function testAChangeOfALoginReadsTheTokensAgainAfterADeadlock(): void {
		$first = $this->loginToken(42, null);
		$first->setName('Firefox');
		// Renamed by the transaction that won the deadlock
		$second = $this->loginToken(42, null);
		$second->setName('Laptop');
		$this->mapper->method('getTokensOfLogin')->willReturn([$first]);
		$locked = [$first, $second];
		$this->mapper->method('getTokenById')
			->willReturnCallback(function (int $id, bool $forUpdate = false) use (&$locked, $first): PublicKeyToken {
				return $forUpdate ? array_shift($locked) : $first;
			});
		$updated = [];
		$this->mapper->method('update')->willReturnCallback(function (PublicKeyToken $token) use (&$updated): PublicKeyToken {
			$updated[] = $token;
			if (count($updated) === 1) {
				throw DbalException::wrap($this->createMock(DeadlockException::class));
			}
			return $token;
		});

		$this->tokenProvider->updateLogin('user', 42, null, [IToken::SCOPE_FILESYSTEM => false]);

		$this->assertSame([$first, $second], $updated);
		$this->assertSame('Laptop', $second->getName());
	}

	public static function changeOfALoginData(): array {
		return [
			'invalidated by id' => [
				'change' => static fn (PublicKeyTokenProvider $provider) => $provider->invalidateTokenById('user', 43),
				'expectedSteps' => ['beginTransaction', 'read 43', 'lock 42', 'lock 43', 'delete 42', 'delete 43', 'commit', 'forget', 'event', 'forget', 'event'],
			],
			'invalidated' => [
				'change' => static fn (PublicKeyTokenProvider $provider) => $provider->invalidateToken('token43'),
				'expectedSteps' => ['beginTransaction', 'find', 'commit', 'beginTransaction', 'read 42', 'lock 42', 'lock 43', 'delete 42', 'delete 43', 'commit', 'forget', 'event', 'forget', 'event', 'forget'],
			],
			'updated' => [
				'change' => static fn (PublicKeyTokenProvider $provider) => $provider->updateLogin('user', 43, 'Laptop', null),
				'expectedSteps' => ['beginTransaction', 'read 43', 'lock 42', 'lock 43', 'update 42', 'update 43', 'commit', 'cache', 'cache'],
			],
		];
	}

	#[DataProvider(methodName: 'changeOfALoginData')]
	public function testALoginIsChangedInOneTransactionAndCachedAfterwards(\Closure $change, array $expectedSteps): void {
		/** @var list<string> $steps */
		$steps = [];
		$tokens = [42 => $this->loginToken(42, null), 43 => $this->loginToken(43, 42)];
		foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
			$this->db->method($method)->willReturnCallback(function () use (&$steps, $method): void {
				$steps[] = $method;
			});
		}
		$this->mapper->method('getToken')->willReturnCallback(function () use (&$steps, $tokens): PublicKeyToken {
			$steps[] = 'find';
			return $tokens[43];
		});
		$this->mapper->method('getTokenById')->willReturnCallback(function (int $id, bool $forUpdate = false) use (&$steps, $tokens): PublicKeyToken {
			$steps[] = ($forUpdate ? 'lock ' : 'read ') . $id;
			return $tokens[$id];
		});
		$this->mapper->method('getTokensOfLogin')->with('user', 42)->willReturn(array_values($tokens));
		foreach (['delete', 'update'] as $method) {
			$this->mapper->method($method)->willReturnCallback(function (PublicKeyToken $token) use (&$steps, $method): PublicKeyToken {
				$steps[] = $method . ' ' . $token->getId();
				return $token;
			});
		}
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function () use (&$steps): void {
			$steps[] = 'event';
		});
		$this->cache->method('set')->willReturnCallback(function (string $key, mixed $value) use (&$steps): bool {
			$steps[] = $value === false ? 'forget' : 'cache';
			return true;
		});

		$change($this->tokenProvider);

		$this->assertSame($expectedSteps, $steps);
	}

	public function testInvalidateOtherTokensOfLogin(): void {
		$current = $this->loginToken(43, 42);
		$this->mockLogin($this->loginToken(42, null), $current, $this->loginToken(44, 42));
		$deleted = $this->recordDeletedTokens();
		$this->eventDispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->with($this->isInstanceOf(TokenInvalidatedEvent::class));

		$this->tokenProvider->invalidateOtherTokensOfLogin($current);

		$this->assertSame([42, 44], $deleted->getArrayCopy());
	}

	public function testGetLoginId(): void {
		$this->assertSame(42, $this->tokenProvider->getLoginId($this->loginToken(43, 42)));
		$this->assertSame(42, $this->tokenProvider->getLoginId($this->loginToken(42, null)));
	}

	public static function methodsForPublicKeyTokensData(): array {
		return [
			'getLoginId' => ['method' => 'getLoginId'],
			'markForWipe' => ['method' => 'markForWipe'],
			'invalidateOtherTokensOfLogin' => ['method' => 'invalidateOtherTokensOfLogin'],
		];
	}

	#[DataProvider(methodName: 'methodsForPublicKeyTokensData')]
	public function testOtherTokenTypesAreRefused(string $method): void {
		$this->expectException(InvalidTokenException::class);

		$this->tokenProvider->$method($this->createMock(IToken::class));
	}

	public function testRenewalCachesTheNewTokenAndForgetsTheOldOne(): void {
		$cached = [];
		$this->cache->method('set')
			->willReturnCallback(function (string $key, mixed $value) use (&$cached): bool {
				$cached[$key] = $value;
				return true;
			});
		$source = $this->sessionToken();
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->method('getTokenById')->willReturn($source);
		$this->mapper->method('deleteSessionToken')->willReturn(true);

		$this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');

		$this->assertFalse($cached[hash('sha512', 'sourceIdtokentokentokentoken' . '1f4h9s')]);
		$this->assertArrayHasKey(hash('sha512', 'newIdtokentokentokentoken' . '1f4h9s'), $cached);
	}

	public function testGetLoginOfUserResolvesAnyTokenOfTheLogin(): void {
		$first = $this->loginToken(42, null);
		$first->setLastActivity(1000);
		$sibling = $this->loginToken(43, 42);
		$sibling->setLastActivity(1500);
		$this->mapper->method('getTokenById')
			->with(43)
			->willReturn($this->loginToken(43, 42));
		$this->mapper->expects($this->once())
			->method('getTokensOfLogin')
			->with('user', 42)
			->willReturn([$first, $sibling]);

		// The most recently used token
		$this->assertSame($sibling, $this->tokenProvider->getLoginOfUser('user', 43));
	}

	public function testGetLoginOfUserWhoseFirstTokenIsGone(): void {
		$sibling = $this->loginToken(43, 42);
		$this->mapper->method('getTokenById')
			->with(42)
			->willThrowException(new DoesNotExistException('nope'));
		$this->mapper->expects($this->once())
			->method('getTokensOfLogin')
			->with('user', 42)
			->willReturn([$sibling]);

		$this->assertSame($sibling, $this->tokenProvider->getLoginOfUser('user', 42));
	}

	public function testGetLoginOfUserWithoutSuchLogin(): void {
		$this->mapper->method('getTokenById')
			->willThrowException(new DoesNotExistException('nope'));
		$this->mapper->method('getTokensOfLogin')
			->willReturn([]);

		$this->assertNull($this->tokenProvider->getLoginOfUser('user', 42));
	}

	public function testGetLoginOfUserReturnsAnExpiredLogin(): void {
		$appPassword = $this->loginToken(50, null);
		$appPassword->setType(IToken::PERMANENT_TOKEN);
		$appPassword->setExpires($this->time - 1);
		$appPassword->setMaxExpires($this->time - 1);
		$this->mapper->method('getTokenById')
			->with(50)
			->willReturn($appPassword);
		$this->mapper->method('getTokensOfLogin')
			->with('user', 50)
			->willReturn([$appPassword]);

		$this->assertSame($appPassword, $this->tokenProvider->getLoginOfUser('user', 50));
	}

	public function testGetLoginsOfUser(): void {
		$first = $this->loginToken(42, null);
		$first->setLastActivity(1000);
		$sibling = $this->loginToken(43, 42);
		$sibling->setLastActivity(1500);
		$appPassword = $this->loginToken(50, null);
		$appPassword->setType(IToken::PERMANENT_TOKEN);
		$this->mapper->method('getTokenByUser')
			->with('user')
			->willReturn([$first, $appPassword, $sibling]);

		// Each login as its most recently used token
		$this->assertSame([42 => $sibling, 50 => $appPassword], $this->tokenProvider->getLoginsOfUser('user'));
	}

	public function testGetAllLoginsOfUser(): void {
		$first = $this->loginToken(42, null);
		$appPassword = $this->loginToken(50, null);
		$appPassword->setType(IToken::PERMANENT_TOKEN);
		$sibling = $this->loginToken(51, 42);
		$this->mapper->method('getAllTokensByUser')
			->with('user')
			->willReturnCallback(function () use ($first, $appPassword, $sibling): \Generator {
				yield $first;
				yield $appPassword;
				yield $sibling;
			});

		// Each login once, as the first of its tokens
		$this->assertSame([42 => $first, 50 => $appPassword], iterator_to_array($this->tokenProvider->getAllLoginsOfUser('user')));
	}

	public function testMarkForWipe(): void {
		$first = $this->loginToken(42, null);
		$sibling = $this->loginToken(43, 42);
		$this->mockLogin($first, $sibling);
		$updated = [];
		$this->mapper->method('update')
			->willReturnCallback(function (PublicKeyToken $token) use (&$updated): PublicKeyToken {
				$updated[$token->getId()] = $token->getType();
				return $token;
			});

		$this->assertSame([$first, $sibling], $this->tokenProvider->markForWipe($sibling));

		$this->assertSame([42 => IToken::WIPE_TOKEN, 43 => IToken::WIPE_TOKEN], $updated);
	}

	public function testInvalidateOldTokens(): void {
		$defaultSessionLifetime = 60 * 60 * 24;
		$defaultRememberMeLifetime = 60 * 60 * 24 * 15;
		$wipeTokenLifetime = 60 * 60 * 24 * 60;
		$this->config->expects($this->exactly(5))
			->method('getSystemValueInt')
			->willReturnMap([
				['session_lifetime', $defaultSessionLifetime, 150],
				['remember_login_cookie_lifetime', $defaultRememberMeLifetime, 300],
				['token_auth_wipe_token_retention', $wipeTokenLifetime, 500],
				['token_auth_token_retention', 60 * 60 * 24 * 365, 800],
				['token_auth_expired_token_retention', 60 * 60 * 24 * 7, 900],
			]);

		$calls = [
			[$this->time - 150, IToken::TEMPORARY_TOKEN, IToken::DO_NOT_REMEMBER],
			[$this->time - 300, IToken::TEMPORARY_TOKEN, IToken::REMEMBER],
			[$this->time - 500, IToken::WIPE_TOKEN, null],
			[$this->time - 800, IToken::PERMANENT_TOKEN, null],
		];
		$this->mapper->expects($this->exactly(4))
			->method('invalidateOld')
			->willReturnCallback(function () use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
			});

		$this->mapper->expects($this->once())
			->method('invalidateExpired')
			->with($this->time - 900);
		$this->mapper->expects($this->once())
			->method('deleteSuperseded')
			->with($this->time - IProvider::SUPERSEDED_GRACE_PERIOD);

		$this->tokenProvider->invalidateOldTokens();
	}

	public function testInvalidateLastUsedBefore(): void {
		$this->mapper->expects($this->once())
			->method('invalidateLastUsedBefore')
			->with('user', 946684800);

		$this->tokenProvider->invalidateLastUsedBefore('user', 946684800);
	}

	public function testRenewSessionTokenWithoutPassword(): void {
		$token = 'oldIdtokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = null;
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::TEMPORARY_TOKEN;

		$oldToken = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);
		$this->assertInstanceOf(PublicKeyToken::class, $oldToken);
		$oldToken->setId(7);
		$this->mapper->method('getTokenById')->with(7, true)->willReturn($oldToken);

		$this->mapper
			->expects($this->once())
			->method('getToken')
			->with(hash('sha512', 'oldIdtokentokentokentoken' . '1f4h9s'))
			->willReturn($oldToken);
		$this->mapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PublicKeyToken $token) use ($user, $uid, $name, $oldToken) {
				return $token->getUID() === $uid
					&& $token->getLoginName() === $user
					&& $token->getName() === $name
					&& $token->getType() === IToken::DO_NOT_REMEMBER
					&& $token->getLastActivity() === $this->time
					&& $token->getPassword() === null
					&& $token->getLoginId() === 7
					&& $token->getPublicKey() !== $oldToken->getPublicKey();
			}));
		$this->mapper
			->expects($this->once())
			->method('deleteSessionToken')
			->with(7)
			->willReturn(true);

		$this->tokenProvider->renewSessionToken('oldIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testRenewSessionTokenWithPassword(): void {
		$token = 'oldIdtokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'password';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::TEMPORARY_TOKEN;

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$oldToken = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);
		$this->assertInstanceOf(PublicKeyToken::class, $oldToken);
		$oldToken->setId(7);
		$this->mapper->method('getTokenById')->with(7, true)->willReturn($oldToken);

		$this->mapper
			->expects($this->once())
			->method('getToken')
			->with(hash('sha512', 'oldIdtokentokentokentoken' . '1f4h9s'))
			->willReturn($oldToken);
		$this->mapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PublicKeyToken $token) use ($user, $uid, $name, $oldToken): bool {
				return $token->getUID() === $uid
					&& $token->getLoginName() === $user
					&& $token->getName() === $name
					&& $token->getType() === IToken::DO_NOT_REMEMBER
					&& $token->getLastActivity() === $this->time
					&& $token->getPassword() !== null
					&& $this->tokenProvider->getPassword($token, 'newIdtokentokentokentoken') === 'password'
					&& $token->getPasswordHash() === $oldToken->getPasswordHash()
					&& $token->getLoginId() === 7;
			}));
		$this->mapper
			->expects($this->once())
			->method('deleteSessionToken')
			->with(7)
			->willReturn(true);

		$this->tokenProvider->renewSessionToken('oldIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testRenewSessionTokenThatWasRenewedOrInvalidatedMeanwhile(): void {
		$oldToken = $this->sessionToken();
		// Found by the lookup and, without row locks, by the read that follows it
		$this->mapper->method('getToken')->willReturn($oldToken);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($oldToken);
		$this->mapper->method('deleteSessionToken')->with(9)->willReturn(false);

		$this->mapper->expects($this->never())
			->method('insert');
		$this->expectException(InvalidTokenException::class);

		$this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testRenewSessionTokenThatIsGoneOnceLocked(): void {
		$oldToken = $this->sessionToken();
		$this->mapper->method('getToken')->willReturn($oldToken);
		// A concurrent renewal or an invalidation deleted it while this request waited for the lock
		$this->mapper->method('getTokenById')->with(9, true)->willThrowException(new DoesNotExistException('nope'));

		$this->mapper->expects($this->never())
			->method('insert');
		$this->expectException(InvalidTokenException::class);

		$this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testRenewSessionTokenThatWasEncryptedWithoutTheSecret(): void {
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$source = $this->sessionToken('password');
		$source->setPrivateKey($this->crypto->encrypt(
			$this->crypto->decrypt($source->getPrivateKey(), 'sourceIdtokentokentokentoken' . '1f4h9s'),
			'sourceIdtokentokentokentoken',
		));
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($source);
		$this->mapper->method('deleteSessionToken')->willReturn(true);

		$renewed = $this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');

		$this->assertSame('password', $this->tokenProvider->getPassword($renewed, 'newIdtokentokentokentoken'));
	}

	public function testARenewedSessionTokenKeepsALongPassword(): void {
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		// Doesn't fit the default key size
		$password = str_repeat('p', 300);
		$source = $this->sessionToken($password);
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($source);
		$this->mapper->method('deleteSessionToken')->willReturn(true);

		$renewed = $this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');

		$this->assertSame($password, $this->tokenProvider->getPassword($renewed, 'newIdtokentokentokentoken'));
	}

	public function testRenewalIsRetriedAfterADeadlock(): void {
		/** @var list<string> $steps */
		$steps = [];
		$this->cache->method('set')
			->willReturnCallback(function () use (&$steps): bool {
				$steps[] = 'cache';
				return true;
			});
		$source = $this->sessionToken();
		// The transaction that won the deadlock renamed and restricted the login
		$changed = clone $source;
		$changed->setName('Laptop');
		$changed->setScope([IToken::SCOPE_FILESYSTEM => false]);
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->expects($this->exactly(2))
			->method('getTokenById')
			->with(9, true)
			->willReturnOnConsecutiveCalls($source, $changed);
		$this->mapper->method('deleteSessionToken')->willReturn(true);
		$this->db->method('commit')
			->willReturnCallback(function () use (&$steps): void {
				$steps[] = 'commit';
			});
		$attempts = 0;
		$this->mapper->method('insert')->willReturnCallback(function (PublicKeyToken $token) use (&$steps, &$attempts): PublicKeyToken {
			$steps[] = 'insert';
			if (++$attempts === 1) {
				throw DbalException::wrap($this->createMock(DeadlockException::class));
			}
			return $token;
		});
		$steps = [];

		$renewed = $this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');

		$this->assertSame('Laptop', $renewed->getName());
		$this->assertSame([IToken::SCOPE_FILESYSTEM => false], $renewed->getScopeAsArray());
		// Looking up the source caches it, the result is cached after the commit
		$this->assertSame(['cache', 'insert', 'insert', 'commit', 'cache', 'cache'], $steps);
	}

	public function testRenewedSessionTokenTakesTheCurrentStateOfTheSource(): void {
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		// Renamed, restricted and given a new password by other requests after this one read it from the cache
		$current = $this->sessionToken('new password', 'Laptop');
		$current->setScope([IToken::SCOPE_FILESYSTEM => false]);
		$current->setExpires($this->time + 3600);
		$cached = $this->sessionToken('old password');
		$this->mapper->method('getToken')->willReturn($cached);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($current);
		$this->mapper->method('deleteSessionToken')->willReturn(true);

		$this->mapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (PublicKeyToken $token): bool => $token->getName() === 'Laptop'
				&& $token->getScopeAsArray() === [IToken::SCOPE_FILESYSTEM => false]
				&& $token->getRemember() === IToken::REMEMBER
				&& $token->getExpires() === $this->time + 3600
				&& $this->tokenProvider->getPassword($token, 'newIdtokentokentokentoken') === 'new password'));

		$this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testUpdateLogin(): void {
		$first = $this->loginToken(42, null);
		$first->setName('Firefox');
		$sibling = $this->loginToken(43, 42);
		$sibling->setName('Firefox');
		$this->mockLogin($first, $sibling);
		$updated = [];
		$this->mapper->method('update')
			->willReturnCallback(function (PublicKeyToken $token) use (&$updated): PublicKeyToken {
				$updated[$token->getId()] = ['name' => $token->getName(), 'scope' => $token->getScopeAsArray()];
				return $token;
			});

		// By any token of the login
		$this->tokenProvider->updateLogin('user', 43, 'Laptop', null);

		$this->assertSame([
			42 => ['name' => 'Laptop', 'scope' => [IToken::SCOPE_FILESYSTEM => true]],
			43 => ['name' => 'Laptop', 'scope' => [IToken::SCOPE_FILESYSTEM => true]],
		], $updated);
	}

	public function testRenewSessionTokenThatCannotBeDecrypted(): void {
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$oldToken = $this->sessionToken('password');
		$oldToken->setPrivateKey('not encrypted with this session id');
		$this->mapper->method('getToken')->willReturn($oldToken);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($oldToken);

		// The renewal fails as a whole, it does not invalidate the login on the side
		$this->mapper->expects($this->never())
			->method('getTokensOfLogin');
		$this->mapper->expects($this->never())
			->method('invalidate');
		$this->mapper->expects($this->never())
			->method('deleteSessionToken');
		$this->expectException(InvalidTokenException::class);

		$this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public static function refusedRenewalSourceData(): array {
		return [
			'app password' => ['type' => IToken::PERMANENT_TOKEN, 'meanwhile' => null],
			'one-time token' => ['type' => IToken::ONETIME_TOKEN, 'meanwhile' => null],
			'marked for wipe meanwhile' => ['type' => IToken::TEMPORARY_TOKEN, 'meanwhile' => static fn (PublicKeyToken $token) => $token->wipe()],
			'grace period ended meanwhile' => ['type' => IToken::TEMPORARY_TOKEN, 'meanwhile' => static fn (PublicKeyToken $token) => $token->setSupersededAt(1)],
			// As SQLite can do
			'id reused for another token meanwhile' => ['type' => IToken::TEMPORARY_TOKEN, 'meanwhile' => static fn (PublicKeyToken $token) => $token->setToken('another token')],
		];
	}

	#[DataProvider(methodName: 'refusedRenewalSourceData')]
	public function testRenewSessionTokenRefusesTheSource(int $type, ?\Closure $meanwhile): void {
		$this->mockRefusedRenewalSource($type, $meanwhile);

		$this->tokenProvider->renewSessionToken('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	#[DataProvider(methodName: 'refusedRenewalSourceData')]
	public function testRenewSessionTokenWithGracePeriodRefusesTheSource(int $type, ?\Closure $meanwhile): void {
		$this->mockRefusedRenewalSource($type, $meanwhile);
		$this->mapper->expects($this->never())
			->method('update');

		$this->tokenProvider->renewSessionTokenWithGracePeriod('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken', fn () => $this->fail('Nothing is stored with a refused renewal'));
	}

	private function mockRefusedRenewalSource(int $type, ?\Closure $meanwhile): void {
		$sourceToken = $this->sessionToken(type: $type);
		// The token as this request found it, in the cache or the database
		$this->mapper->method('getToken')->willReturn(clone $sourceToken);
		if ($meanwhile !== null) {
			$meanwhile($sourceToken);
		}
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($sourceToken);

		$this->mapper->expects($this->never())
			->method('deleteSessionToken');
		$this->mapper->expects($this->never())
			->method('insert');
		// Includes the exceptions for expired and wiped tokens
		$this->expectException(OCPInvalidTokenException::class);
	}

	public function testRenewSessionTokenWithGracePeriodKeepsTheSource(): void {
		$source = $this->sessionToken();
		$source->setLoginId(5);
		$source->setLastActivity($this->time - 30);
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($source);

		$this->mapper->expects($this->never())
			->method('deleteSessionToken');
		// Requests that still send the old session id can renew it as well during the grace period
		$this->mapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (PublicKeyToken $token): bool => $token->getId() === 9
				&& $token->getSupersededAt() === $this->time
				&& $token->getLastActivity() === $this->time));
		$this->mapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (PublicKeyToken $token): bool => $token->getLoginId() === 5 && $token->getSupersededAt() === null));

		$this->tokenProvider->renewSessionTokenWithGracePeriod('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testRenewSessionTokenWithGracePeriodStoresInItsTransaction(): void {
		/** @var list<string> $steps */
		$steps = [];
		$this->cache->method('set')
			->willReturnCallback(function () use (&$steps): bool {
				$steps[] = 'cache';
				return true;
			});
		$source = $this->sessionToken();
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($source);
		$commits = 0;
		foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
			$this->db->method($method)
				->willReturnCallback(function () use (&$steps, &$commits, $method): void {
					$steps[] = $method;
					if ($method === 'commit' && ++$commits === 1) {
						throw DbalException::wrap($this->createMock(DeadlockException::class));
					}
				});
		}

		$steps = [];
		$this->tokenProvider->renewSessionTokenWithGracePeriod('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken', function () use (&$steps): void {
			$steps[] = 'store';
		});

		// Looking up the source caches it, the result is cached after the commit
		$this->assertSame(['cache', 'beginTransaction', 'store', 'commit', 'rollBack', 'beginTransaction', 'store', 'commit', 'cache', 'cache'], $steps);
	}

	public function testRenewSessionTokenWithGracePeriodOfASupersededSource(): void {
		$source = $this->sessionToken();
		// A concurrent request renewed it already
		$source->setSupersededAt($this->time - 30);
		$source->setLastActivity($this->time - 30);
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($source);

		// Its grace period doesn't start again, but the renewal still writes it
		$this->mapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (PublicKeyToken $token): bool => $token->getSupersededAt() === $this->time - 30
				&& $token->getLastActivity() === $this->time));
		$this->mapper->expects($this->once())
			->method('insert');

		$this->tokenProvider->renewSessionTokenWithGracePeriod('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testRenewSessionTokenWithGracePeriodWritesTheSourceInTheSameSecond(): void {
		$source = $this->sessionToken();
		$source->setSupersededAt($this->time);
		$source->setLastActivity($this->time);
		$source->resetUpdatedFields();
		$this->mapper->method('getToken')->willReturn($source);
		$this->mapper->method('getTokenById')->with(9, true)->willReturn($source);

		$this->mapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (PublicKeyToken $token): bool => array_keys($token->getUpdatedFields()) === ['lastActivity']
				&& $token->getLastActivity() === $this->time + 1));

		$this->tokenProvider->renewSessionTokenWithGracePeriod('sourceIdtokentokentokentoken', 'newIdtokentokentokentoken');
	}

	public function testGetSupersededTokenMarkedForWipe(): void {
		$token = $this->sessionToken();
		$token->setSupersededAt($this->time - IProvider::SUPERSEDED_GRACE_PERIOD - 1);
		$token->wipe();
		$this->mapper->method('getToken')->willReturn($token);

		$this->expectException(WipeTokenException::class);

		$this->tokenProvider->getToken('sourceIdtokentokentokentoken');
	}

	public static function supersededTokenData(): array {
		return [
			'within the grace period' => ['supersededAgo' => IProvider::SUPERSEDED_GRACE_PERIOD, 'valid' => true],
			'after the grace period' => ['supersededAgo' => IProvider::SUPERSEDED_GRACE_PERIOD + 1, 'valid' => false],
		];
	}

	#[DataProvider(methodName: 'supersededTokenData')]
	public function testGetSupersededToken(int $supersededAgo, bool $valid): void {
		$token = $this->sessionToken();
		$token->setSupersededAt($this->time - $supersededAgo);
		$this->mapper->method('getToken')->willReturn($token);

		if (!$valid) {
			$this->expectException(InvalidTokenException::class);
		}
		$this->assertSame($token, $this->tokenProvider->getToken('sourceIdtokentokentokentoken'));
	}

	public function testGetToken(): void {
		$token = new PublicKeyToken();
		$token->setToken('token');
		$token->setType(IToken::TEMPORARY_TOKEN);

		$this->config->method('getSystemValue')
			->with('secret')
			->willReturn('mysecret');

		$this->mapper->method('getToken')
			->with(
				$this->callback(function (string $token) {
					return hash('sha512', 'unhashedTokentokentokentokentoken' . '1f4h9s') === $token;
				})
			)->willReturn($token);

		$this->assertSame($token, $this->tokenProvider->getToken('unhashedTokentokentokentokentoken'));
	}

	public function testGetInvalidToken(): void {
		$this->expectException(InvalidTokenException::class);

		$calls = [
			'unhashedTokentokentokentokentoken' . '1f4h9s',
			'unhashedTokentokentokentokentoken',
		];
		$this->mapper->expects($this->exactly(2))
			->method('getToken')
			->willReturnCallback(function (string $token) use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals(hash('sha512', $expected), $token);
				throw new DoesNotExistException('nope');
			});

		$this->tokenProvider->getToken('unhashedTokentokentokentokentoken');
	}

	public function testGetExpiredToken(): void {
		$token = 'tokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'passme';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;

		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);
		$actual->setExpires(42);

		$this->mapper->method('getToken')
			->with(
				$this->callback(function (string $token) {
					return hash('sha512', 'tokentokentokentokentoken' . '1f4h9s') === $token;
				})
			)->willReturn($actual);

		try {
			$this->tokenProvider->getToken('tokentokentokentokentoken');
			$this->fail();
		} catch (ExpiredTokenException $e) {
			$this->assertSame($actual, $e->getToken());
		}
	}

	public function testGetTokenById(): void {
		$token = $this->createMock(PublicKeyToken::class);

		$this->mapper->expects($this->once())
			->method('getTokenById')
			->with($this->equalTo(42))
			->willReturn($token);

		$this->assertSame($token, $this->tokenProvider->getTokenById(42));
	}

	public function testGetInvalidTokenById(): void {
		$this->expectException(InvalidTokenException::class);

		$this->mapper->expects($this->once())
			->method('getTokenById')
			->with($this->equalTo(42))
			->willThrowException(new DoesNotExistException('nope'));

		$this->tokenProvider->getTokenById(42);
	}

	public function testGetExpiredTokenById(): void {
		$token = new PublicKeyToken();
		$token->setExpires(42);
		$token->setType(IToken::PERMANENT_TOKEN);

		$this->mapper->expects($this->once())
			->method('getTokenById')
			->with($this->equalTo(42))
			->willReturn($token);

		try {
			$this->tokenProvider->getTokenById(42);
			$this->fail();
		} catch (ExpiredTokenException $e) {
			$this->assertSame($token, $e->getToken());
		}
	}

	public function testGetExpiredWipeTokenById(): void {
		$token = new PublicKeyToken();
		$token->setExpires(42);
		$token->setType(IToken::WIPE_TOKEN);

		$this->mapper->expects($this->once())
			->method('getTokenById')
			->with($this->equalTo(42))
			->willReturn($token);

		try {
			$this->tokenProvider->getTokenById(42);
			$this->fail();
		} catch (WipeTokenException $e) {
			$this->assertSame($token, $e->getToken());
		}
	}

	public function testRotate(): void {
		$token = 'oldtokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = 'password';
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;

		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);
		$this->mapper->method('getToken')
			->with($actual->getToken())
			->willReturn($actual);

		$new = $this->tokenProvider->rotate($actual, 'oldtokentokentokentokentoken', 'newtokentokentokentokentoken');

		$this->assertSame('password', $this->tokenProvider->getPassword($new, 'newtokentokentokentokentoken'));
	}

	public function testRotateNoPassword(): void {
		$token = 'oldtokentokentokentokentoken';
		$uid = 'user';
		$user = 'User';
		$password = null;
		$name = 'User-Agent: Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.9.2.12) Gecko/20101026 Firefox/3.6.12';
		$type = IToken::PERMANENT_TOKEN;

		$actual = $this->tokenProvider->generateToken($token, $uid, $user, $password, $name, $type, IToken::DO_NOT_REMEMBER);
		$this->mapper->method('getToken')
			->with($actual->getToken())
			->willReturn($actual);

		$oldPrivate = $actual->getPrivateKey();

		$new = $this->tokenProvider->rotate($actual, 'oldtokentokentokentokentoken', 'newtokentokentokentokentoken');

		$newPrivate = $new->getPrivateKey();

		$this->assertNotSame($newPrivate, $oldPrivate);
		$this->assertNull($new->getPassword());
	}

	public function testRotateInvalidatesOldTokenInCache(): void {
		$oldToken = 'oldtokentokentokentokentoken';
		$newToken = 'newtokentokentokentokentoken';

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createInMemory')
			->willReturn(new ArrayCache());
		$tokenProvider = new PublicKeyTokenProvider(
			$this->mapper,
			$this->crypto,
			$this->config,
			$this->db,
			$this->logger,
			$this->timeFactory,
			$this->hasher,
			$cacheFactory,
			$this->eventDispatcher,
		);

		$actual = $tokenProvider->generateToken($oldToken, 'user', 'User', null, 'name', IToken::PERMANENT_TOKEN);
		$oldHash = $actual->getToken();
		$this->assertSame($oldHash, $tokenProvider->getToken($oldToken)->getToken());

		// Only the cache knows the token after the rotation
		$stored = true;
		$this->mapper->method('getToken')
			->willReturnCallback(function (string $hash) use (&$stored, $oldHash, $actual) {
				if ($stored && $hash === $oldHash) {
					return $actual;
				}
				throw new DoesNotExistException('');
			});

		$tokenProvider->rotate($actual, $oldToken, $newToken);
		$stored = false;

		$this->assertSame($actual->getToken(), $tokenProvider->getToken($newToken)->getToken());

		$this->expectException(InvalidTokenException::class);
		$tokenProvider->getToken($oldToken);
	}

	public function testRotateStoredToken(): void {
		$oldToken = 'oldtokentokentokentokentoken';
		$newToken = 'newtokentokentokentokentoken';

		// What the caller has, e.g. from the cache, is older than what is stored
		$outdated = $this->tokenProvider->generateToken($oldToken, 'user', 'User', null, 'name', IToken::PERMANENT_TOKEN);
		$stored = clone $outdated;
		$stored->setScope([IToken::SCOPE_FILESYSTEM => false]);

		$this->mapper->expects($this->once())
			->method('getToken')
			->with($outdated->getToken())
			->willReturn($stored);
		$this->mapper->expects($this->once())
			->method('update')
			->with($stored);

		$new = $this->tokenProvider->rotate($outdated, $oldToken, $newToken);

		$this->assertSame($stored, $new);
		$this->assertSame([IToken::SCOPE_FILESYSTEM => false], $new->getScopeAsArray());
	}

	public function testRotateDeletedToken(): void {
		$oldToken = 'oldtokentokentokentokentoken';
		$newToken = 'newtokentokentokentokentoken';

		$actual = $this->tokenProvider->generateToken($oldToken, 'user', 'User', null, 'name', IToken::PERMANENT_TOKEN);

		$this->mapper->expects($this->once())
			->method('getToken')
			->with($actual->getToken())
			->willThrowException(new DoesNotExistException(''));
		$this->mapper->expects($this->never())
			->method('update');

		$this->expectException(InvalidTokenException::class);
		$this->tokenProvider->rotate($actual, $oldToken, $newToken);
	}

	public function testRotateTokenMarkedForWipe(): void {
		$oldToken = 'oldtokentokentokentokentoken';
		$newToken = 'newtokentokentokentokentoken';

		$actual = $this->tokenProvider->generateToken($oldToken, 'user', 'User', null, 'name', IToken::PERMANENT_TOKEN);

		$stored = clone $actual;
		$stored->setType(IToken::WIPE_TOKEN);
		$this->mapper->expects($this->once())
			->method('getToken')
			->with($actual->getToken())
			->willReturn($stored);
		$this->mapper->expects($this->never())
			->method('update');

		$this->expectException(WipeTokenException::class);
		$this->tokenProvider->rotate($actual, $oldToken, $newToken);
	}

	public function testMarkPasswordInvalidInvalidToken(): void {
		$token = $this->createMock(IToken::class);

		$this->expectException(InvalidTokenException::class);

		$this->tokenProvider->markPasswordInvalid($token, 'tokenId');
	}

	public function testMarkPasswordInvalid(): void {
		$token = $this->createMock(PublicKeyToken::class);
		$token->expects($this->once())
			->method('getToken')
			->willReturn('token');

		$token->expects($this->once())
			->method('setPasswordInvalid')
			->with(true);
		$this->mapper->expects($this->once())
			->method('update')
			->with($token);

		$this->tokenProvider->markPasswordInvalid($token, 'tokenId');
	}

	public function testUpdatePasswords(): void {
		$uid = 'myUID';
		$token1 = $this->tokenProvider->generateToken(
			'foobetokentokentokentoken',
			$uid,
			$uid,
			'bar',
			'random1',
			IToken::PERMANENT_TOKEN,
			IToken::REMEMBER);
		$token2 = $this->tokenProvider->generateToken(
			'foobartokentokentokentoken',
			$uid,
			$uid,
			'bar',
			'random2',
			IToken::PERMANENT_TOKEN,
			IToken::REMEMBER);
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$this->mapper->method('hasExpiredTokens')
			->with($uid)
			->willReturn(true);
		$this->mapper->expects($this->once())
			->method('getTokenByUser')
			->with($uid)
			->willReturn([$token1, $token2]);
		$this->mapper->expects($this->exactly(2))
			->method('update')
			->with($this->callback(function (PublicKeyToken $t) use ($token1, $token2) {
				return $t === $token1 || $t === $token2;
			}));

		$this->tokenProvider->updatePasswords($uid, 'bar2');
	}

	public function testUpdatePasswordsInvalidatesSessionsWithOutdatedPassword(): void {
		$uid = 'myUID';
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$generateToken = fn (string $token, ?string $password, int $type): PublicKeyToken => $this->tokenProvider->generateToken(
			$token . 'tokentokentokentoken',
			$uid,
			$uid,
			$password,
			$token,
			$type,
		);
		$currentSession1 = $generateToken('current1', 'bar2', IToken::TEMPORARY_TOKEN);
		$outdatedAppPassword = $generateToken('app', 'bar', IToken::PERMANENT_TOKEN);
		$outdatedSession1 = $generateToken('outdated1', 'bar', IToken::TEMPORARY_TOKEN);
		$currentSession2 = $generateToken('current2', 'bar2', IToken::TEMPORARY_TOKEN);
		$currentSession2->setPasswordHash($currentSession1->getPasswordHash());
		$outdatedSession2 = $generateToken('outdated2', 'bar', IToken::TEMPORARY_TOKEN);
		$outdatedSession2->setPasswordHash($outdatedSession1->getPasswordHash());
		$passwordlessSession = $generateToken('passwordless', null, IToken::TEMPORARY_TOKEN);

		$this->mapper->expects($this->once())
			->method('getTokenByUser')
			->with($uid)
			->willReturn([
				$currentSession1,
				$outdatedAppPassword,
				$outdatedSession1,
				$currentSession2,
				$outdatedSession2,
				$passwordlessSession,
			]);

		$updated = [];
		$this->mapper->method('update')
			->willReturnCallback(function (PublicKeyToken $t) use (&$updated) {
				$updated[] = $t;
				return $t;
			});
		$invalidated = [];
		$this->mapper->method('invalidate')
			->willReturnCallback(function (string $token) use (&$invalidated): void {
				$invalidated[] = $token;
			});

		$this->tokenProvider->updatePasswords($uid, 'bar2');

		$this->assertSame([$outdatedAppPassword, $passwordlessSession], $updated);
		$this->assertSame([$outdatedSession1->getToken(), $outdatedSession2->getToken()], $invalidated);
		$this->assertSame('bar2', $this->tokenProvider->getPassword($outdatedAppPassword, 'apptokentokentokentoken'));
		$this->assertSame('bar', $this->tokenProvider->getPassword($outdatedSession1, 'outdated1tokentokentokentoken'));
	}

	public function testUpdatePasswordsRevalidatesTokensWithUnchangedPassword(): void {
		$uid = 'myUID';
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);

		$generateToken = fn (string $token, int $type): PublicKeyToken => $this->tokenProvider->generateToken(
			$token . 'tokentokentokentoken',
			$uid,
			$uid,
			'bar',
			$token,
			$type,
		);
		$validAppPassword = $generateToken('valid', IToken::PERMANENT_TOKEN);
		$invalidAppPassword = $generateToken('app', IToken::PERMANENT_TOKEN);
		$invalidAppPassword->setPasswordHash($validAppPassword->getPasswordHash());
		$invalidAppPassword->setPasswordInvalid(true);
		$invalidSession = $generateToken('session', IToken::TEMPORARY_TOKEN);
		$invalidSession->setPasswordHash($validAppPassword->getPasswordHash());
		$invalidSession->setPasswordInvalid(true);

		$this->mapper->expects($this->once())
			->method('getTokenByUser')
			->with($uid)
			->willReturn([$validAppPassword, $invalidAppPassword, $invalidSession]);

		$updated = [];
		$this->mapper->method('update')
			->willReturnCallback(function (PublicKeyToken $t) use (&$updated) {
				$updated[] = $t;
				return $t;
			});
		$this->mapper->expects($this->never())
			->method('invalidate');

		$this->tokenProvider->updatePasswords($uid, 'bar');

		$this->assertSame([$invalidAppPassword, $invalidSession], $updated);
		$this->assertFalse($invalidAppPassword->getPasswordInvalid());
		$this->assertFalse($invalidSession->getPasswordInvalid());

		$this->mapper->method('getToken')
			->willReturn($invalidAppPassword);
		$this->assertSame($invalidAppPassword, $this->tokenProvider->getToken('apptokentokentokentoken', false));
	}

	public function testUpdatePasswordsForgetsInvalidatedSessionsOnceCommitted(): void {
		$this->config->method('getSystemValueBool')
			->willReturnMap([
				['auth.storeCryptedPassword', true, true],
			]);
		$session = $this->sessionToken('old password');
		$this->mapper->method('getTokenByUser')
			->with('user')
			->willReturn([$session]);
		/** @var list<string> $steps */
		$steps = [];
		foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
			$this->db->method($method)->willReturnCallback(function () use (&$steps, $method): void {
				$steps[] = $method;
			});
		}
		$this->mapper->method('invalidate')->willReturnCallback(function () use (&$steps): void {
			$steps[] = 'invalidate';
		});
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function () use (&$steps): void {
			$steps[] = 'event';
		});
		$this->cache->method('set')->willReturnCallback(function (string $key, mixed $value) use (&$steps): bool {
			$steps[] = $value === false ? 'forget' : 'cache';
			return true;
		});

		$this->tokenProvider->updatePasswords('user', 'new password');

		$this->assertSame(['beginTransaction', 'invalidate', 'commit', 'forget', 'event'], $steps);
	}

	/**
	 * A session token with the id 9 and the session id 'sourceIdtokentokentokentoken'
	 */
	private function sessionToken(?string $password = null, string $name = 'Firefox', int $type = IToken::TEMPORARY_TOKEN): PublicKeyToken {
		$token = $this->tokenProvider->generateToken('sourceIdtokentokentokentoken', 'user', 'User', $password, $name, $type, IToken::REMEMBER);
		$this->assertInstanceOf(PublicKeyToken::class, $token);
		$token->setId(9);
		return $token;
	}

	/**
	 * A session token $id that belongs to the login $loginId, or starts its own login if null
	 */
	private function loginToken(int $id, ?int $loginId): PublicKeyToken {
		$token = new PublicKeyToken();
		$token->setId($id);
		$token->setUid('user');
		$token->setLoginId($loginId);
		$token->setToken('hash' . $id);
		$token->setType(IToken::TEMPORARY_TOKEN);
		$token->setRemember(IToken::REMEMBER);
		return $token;
	}

	/**
	 * The tokens of login 42, each found by the search and locked by its id
	 */
	private function mockLogin(PublicKeyToken ...$tokens): void {
		$this->mapper->method('getTokensOfLogin')
			->with('user', 42)
			->willReturn($tokens);
		$tokensById = array_combine(array_map(fn (PublicKeyToken $token): int => $token->getId(), $tokens), $tokens);
		$this->mapper->method('getTokenById')
			->willReturnCallback(fn (int $id): PublicKeyToken => $tokensById[$id] ?? throw new DoesNotExistException('nope'));
	}

	/**
	 * @return \ArrayObject<int, int> The ids of the tokens the mapper deletes, in order
	 */
	private function recordDeletedTokens(): \ArrayObject {
		$deleted = new \ArrayObject();
		$this->mapper->method('delete')
			->willReturnCallback(function (PublicKeyToken $token) use ($deleted): PublicKeyToken {
				$deleted[] = $token->getId();
				return $token;
			});
		return $deleted;
	}
}
