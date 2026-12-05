<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Authentication\Token;

use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Token\IToken;
use OC\Authentication\Token\Manager;
use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\PublicKeyTokenProvider;
use Test\TestCase;

class ManagerTest extends TestCase {
	/** @var Manager */
	private $manager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->manager = $this->createInstanceWithMocks(Manager::class);
	}

	public function testGenerateToken(): void {
		$token = new PublicKeyToken();

		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('generateToken')
			->with(
				'token',
				'uid',
				'loginName',
				'password',
				'name',
				IToken::TEMPORARY_TOKEN,
				IToken::REMEMBER
			)->willReturn($token);

		$actual = $this->manager->generateToken(
			'token',
			'uid',
			'loginName',
			'password',
			'name',
			IToken::TEMPORARY_TOKEN,
			IToken::REMEMBER
		);

		$this->assertSame($token, $actual);
	}

	public function testGenerateTokenTooLongName(): void {
		$token = $this->createMock(IToken::class);
		$token->method('getName')
			->willReturn(str_repeat('a', 120) . '…');

		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('generateToken')
			->with(
				'token',
				'uid',
				'loginName',
				'password',
				str_repeat('a', 120) . '…',
				IToken::TEMPORARY_TOKEN,
				IToken::REMEMBER
			)->willReturn($token);

		$actual = $this->manager->generateToken(
			'token',
			'uid',
			'loginName',
			'password',
			str_repeat('a', 200),
			IToken::TEMPORARY_TOKEN,
			IToken::REMEMBER
		);

		$this->assertSame(121, mb_strlen($actual->getName()));
	}

	public static function tokenData(): array {
		return [
			[new PublicKeyToken()],
			[IToken::class],
		];
	}

	protected function setNoCall(IToken $token) {
		if (!($token instanceof PublicKeyToken)) {
			$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->never())
				->method($this->anything());
		}
	}

	protected function setCall(IToken $token, string $function, $return = null) {
		if ($token instanceof PublicKeyToken) {
			$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
				->method($function)
				->with($token)
				->willReturn($return);
		}
	}

	protected function setException(IToken $token) {
		if (!($token instanceof PublicKeyToken)) {
			$this->expectException(InvalidTokenException::class);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('tokenData')]
	public function testUpdateToken(IToken|string $token): void {
		if (is_string($token)) {
			$token = $this->createMock($token);
		}

		$this->setNoCall($token);
		$this->setCall($token, 'updateToken');
		$this->setException($token);

		$this->manager->updateToken($token);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('tokenData')]
	public function testUpdateTokenActivity(IToken|string $token): void {
		if (is_string($token)) {
			$token = $this->createMock($token);
		}

		$this->setNoCall($token);
		$this->setCall($token, 'updateTokenActivity');
		$this->setException($token);

		$this->manager->updateTokenActivity($token);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('tokenData')]
	public function testGetPassword(IToken|string $token): void {
		if (is_string($token)) {
			$token = $this->createMock($token);
		}

		$this->setNoCall($token);
		$this->setCall($token, 'getPassword', 'password');
		$this->setException($token);

		$result = $this->manager->getPassword($token, 'tokenId', 'password');

		$this->assertSame('password', $result);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('tokenData')]
	public function testSetPassword(IToken|string $token): void {
		if (is_string($token)) {
			$token = $this->createMock($token);
		}

		$this->setNoCall($token);
		$this->setCall($token, 'setPassword');
		$this->setException($token);

		$this->manager->setPassword($token, 'tokenId', 'password');
	}

	public function testInvalidateTokens(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('invalidateToken')
			->with('token');

		$this->manager->invalidateToken('token');
	}

	public function testInvalidateTokenById(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('invalidateTokenById')
			->with('uid', 42)
			->willReturn(false);

		$this->assertFalse($this->manager->invalidateTokenById('uid', 42));
	}

	public function testInvalidateOldTokens(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('invalidateOldTokens');

		$this->manager->invalidateOldTokens();
	}

	public function testInvalidateLastUsedBefore(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('invalidateLastUsedBefore')
			->with('user', 946684800);

		$this->manager->invalidateLastUsedBefore('user', 946684800);
	}

	public function testGetTokenByUser(): void {
		$t1 = new PublicKeyToken();
		$t2 = new PublicKeyToken();

		$this->getAutoMock(PublicKeyTokenProvider::class)
			->method('getTokenByUser')
			->willReturn([$t1, $t2]);

		$result = $this->manager->getTokenByUser('uid');

		$this->assertEquals([$t1, $t2], $result);
	}

	public function testGetAllTokensByUser(): void {
		$t1 = new PublicKeyToken();
		$t2 = new PublicKeyToken();

		$this->getAutoMock(PublicKeyTokenProvider::class)
			->method('getAllTokensByUser')
			->with('uid')
			->willReturn([$t1, $t2]);

		$this->assertEquals([$t1, $t2], $this->manager->getAllTokensByUser('uid'));
	}

	public function testRenewSessionTokenPublicKey(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('renewSessionToken')
			->with('oldId', 'newId');

		$this->manager->renewSessionToken('oldId', 'newId');
	}

	public function testRenewSessionTokenWithGracePeriodPublicKey(): void {
		$token = $this->createMock(PublicKeyToken::class);
		$store = static function (): void {
		};
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('renewSessionTokenWithGracePeriod')
			->with('oldId', 'newId', $store)
			->willReturn($token);

		$this->assertSame($token, $this->manager->renewSessionTokenWithGracePeriod('oldId', 'newId', $store));
	}

	public function testRenewSessionInvalid(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('renewSessionToken')
			->with('oldId', 'newId')
			->willThrowException(new InvalidTokenException());

		$this->expectException(InvalidTokenException::class);
		$this->manager->renewSessionToken('oldId', 'newId');
	}

	public function testGetLoginOfUserPublicKey(): void {
		$token = $this->createMock(PublicKeyToken::class);
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('getLoginOfUser')
			->with('user', 42)
			->willReturn($token);

		$this->assertSame($token, $this->manager->getLoginOfUser('user', 42));
	}

	public function testGetLoginsOfUserPublicKey(): void {
		$logins = [42 => $this->createMock(PublicKeyToken::class)];
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('getLoginsOfUser')
			->with('user')
			->willReturn($logins);

		$this->assertSame($logins, $this->manager->getLoginsOfUser('user'));
	}

	public function testGetAllLoginsOfUserPublicKey(): void {
		$logins = [42 => $this->createMock(PublicKeyToken::class)];
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('getAllLoginsOfUser')
			->with('user')
			->willReturn($logins);

		$this->assertSame($logins, $this->manager->getAllLoginsOfUser('user'));
	}

	public function testUpdateLoginPublicKey(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('updateLogin')
			->with('user', 42, 'Laptop', null);

		$this->manager->updateLogin('user', 42, 'Laptop', null);
	}

	public function testGetLoginIdPublicKey(): void {
		$token = $this->createMock(PublicKeyToken::class);
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('getLoginId')
			->with($token)
			->willReturn(42);

		$this->assertSame(42, $this->manager->getLoginId($token));
	}

	public function testInvalidateOtherTokensOfLoginPublicKey(): void {
		$token = $this->createMock(PublicKeyToken::class);
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('invalidateOtherTokensOfLogin')
			->with($token);

		$this->manager->invalidateOtherTokensOfLogin($token);
	}

	public function testMarkForWipePublicKey(): void {
		$token = $this->createMock(PublicKeyToken::class);
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('markForWipe')
			->with($token)
			->willReturn([$token]);

		$this->assertSame([$token], $this->manager->markForWipe($token));
	}

	public function testMarkForWipeInvalidToken(): void {
		$this->expectException(InvalidTokenException::class);

		$this->manager->markForWipe($this->createMock(IToken::class));
	}

	public function testGetTokenByIdPublicKey(): void {
		$token = $this->createMock(IToken::class);

		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('getTokenById')
			->with(42)
			->willReturn($token);

		$this->assertSame($token, $this->manager->getTokenById(42));
	}

	public function testGetTokenByIdInvalid(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('getTokenById')
			->with(42)
			->willThrowException(new InvalidTokenException());

		$this->expectException(InvalidTokenException::class);
		$this->manager->getTokenById(42);
	}

	public function testGetTokenPublicKey(): void {
		$token = new PublicKeyToken();

		$this->getAutoMock(PublicKeyTokenProvider::class)
			->method('getToken')
			->with('tokenId')
			->willReturn($token);

		$this->assertSame($token, $this->manager->getToken('tokenId'));
	}

	public function testGetTokenInvalid(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)
			->method('getToken')
			->with('tokenId')
			->willThrowException(new InvalidTokenException());

		$this->expectException(InvalidTokenException::class);
		$this->manager->getToken('tokenId');
	}

	public function testRotateInvalid(): void {
		$this->expectException(InvalidTokenException::class);
		$this->manager->rotate($this->createMock(IToken::class), 'oldId', 'newId');
	}

	public function testRotatePublicKey(): void {
		$token = new PublicKeyToken();

		$this->getAutoMock(PublicKeyTokenProvider::class)
			->method('rotate')
			->with($token, 'oldId', 'newId')
			->willReturn($token);

		$this->assertSame($token, $this->manager->rotate($token, 'oldId', 'newId'));
	}

	public function testMarkPasswordInvalidPublicKey(): void {
		$token = $this->createMock(PublicKeyToken::class);

		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('markPasswordInvalid')
			->with($token, 'tokenId');

		$this->manager->markPasswordInvalid($token, 'tokenId');
	}

	public function testMarkPasswordInvalidInvalidToken(): void {
		$this->expectException(InvalidTokenException::class);

		$this->manager->markPasswordInvalid($this->createMock(IToken::class), 'tokenId');
	}

	public function testUpdatePasswords(): void {
		$this->getAutoMock(PublicKeyTokenProvider::class)->expects($this->once())
			->method('updatePasswords')
			->with('uid', 'pass');

		$this->manager->updatePasswords('uid', 'pass');
	}

	public function testInvalidateTokensOfUserNoClientName(): void {
		$t1 = new PublicKeyToken();
		$t2 = new PublicKeyToken();
		$t1->setId(123);
		$t2->setId(456);

		$this->getAutoMock(PublicKeyTokenProvider::class)
			->expects($this->once())
			->method('getAllLoginsOfUser')
			->with('theUser')
			->willReturn([123 => $t1, 456 => $t2]);

		$calls = [
			['theUser', 123],
			['theUser', 456],
		];
		$this->getAutoMock(PublicKeyTokenProvider::class)
			->expects($this->exactly(2))
			->method('invalidateTokenById')
			->willReturnCallback(function () use (&$calls): bool {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				return true;
			});
		$this->manager->invalidateTokensOfUser('theUser', null);
	}

	public function testInvalidateTokensOfUserClientNameGiven(): void {
		$t1 = new PublicKeyToken();
		$t2 = new PublicKeyToken();
		$t3 = new PublicKeyToken();
		$t1->setId(123);
		$t1->setName('Firefox session');
		// The id of a login differs from the id of its token once that was renewed
		$t2->setId(460);
		$t2->setLoginId(456);
		$t2->setName('My Client Name');
		$t3->setId(789);
		$t3->setName('mobile client');

		$this->getAutoMock(PublicKeyTokenProvider::class)
			->expects($this->once())
			->method('getAllLoginsOfUser')
			->with('theUser')
			->willReturn([123 => $t1, 456 => $t2, 789 => $t3]);
		$this->getAutoMock(PublicKeyTokenProvider::class)
			->expects($this->once())
			->method('invalidateTokenById')
			->with('theUser', 456);
		$this->manager->invalidateTokensOfUser('theUser', 'My Client Name');
	}
}
