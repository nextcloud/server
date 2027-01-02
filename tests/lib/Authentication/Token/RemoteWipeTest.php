<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Authentication\Token;

use OC\Authentication\Events\RemoteWipeFinished;
use OC\Authentication\Events\RemoteWipeMarked;
use OC\Authentication\Events\RemoteWipeStarted;
use OC\Authentication\Exceptions\WipeTokenException;
use OC\Authentication\Token\IProvider as ITokenProvider;
use OC\Authentication\Token\IToken;
use OC\Authentication\Token\IWipeableToken;
use OC\Authentication\Token\RemoteWipe;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class RemoteWipeTest extends TestCase {
	/** @var RemoteWipe */
	private $remoteWipe;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->remoteWipe = $this->createInstanceWithMocks(RemoteWipe::class);
	}

	public function testMarkNonWipableTokenForWipe(): void {
		$token = $this->createMock(IToken::class);
		$result = $this->remoteWipe->markTokenForWipe($token);
		$this->assertFalse($result);
	}

	public function testMarkTokenForWipe(): void {
		$token = $this->createMock(IWipeableToken::class);

		// The provider marks the other tokens of its login as well
		$sibling = $this->createMock(IWipeableToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('markForWipe')
			->with($token)
			->willReturn([$token, $sibling]);
		$markedTokens = $this->recordMarkedTokens();

		$result = $this->remoteWipe->markTokenForWipe($token);

		$this->assertTrue($result);
		$this->assertSame([$token, $sibling], $markedTokens->getArrayCopy());
	}

	public function testMarkTokenForWipeOfAnInvalidatedLogin(): void {
		$this->getAutoMock(ITokenProvider::class)->method('markForWipe')
			->willReturn([]);

		$this->assertFalse($this->remoteWipe->markTokenForWipe($this->createMock(IWipeableToken::class)));
	}

	public function testMarkTokenForWipeContinuesWhenAListenerFails(): void {
		$token = $this->createMock(IWipeableToken::class);
		$sibling = $this->createMock(IWipeableToken::class);
		$this->getAutoMock(ITokenProvider::class)->method('markForWipe')
			->willReturn([$token, $sibling]);
		$this->getAutoMock(IEventDispatcher::class)->expects($this->exactly(2))
			->method('dispatchTyped')
			->willThrowException(new \Exception('listener failed'));
		$this->getAutoMock(LoggerInterface::class)->expects($this->exactly(2))
			->method('error');

		$this->assertTrue($this->remoteWipe->markTokenForWipe($token));
	}

	public function testMarkAllTokensForWipeNoWipeableToken(): void {
		/** @var IUser|MockObject $user */
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$token1 = $this->createMock(IToken::class);
		$token2 = $this->createMock(IToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('getAllLoginsOfUser')
			->with('user123')
			->willReturn([1 => $token1, 2 => $token2]);
		$this->getAutoMock(ITokenProvider::class)->expects($this->never())
			->method('markForWipe');

		$result = $this->remoteWipe->markAllTokensForWipe($user);

		$this->assertFalse($result);
	}

	public function testMarkAllTokensForWipe(): void {
		/** @var IUser|MockObject $user */
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$token1 = $this->createMock(IToken::class);
		$token2 = $this->createMock(IWipeableToken::class);
		$token3 = $this->createMock(IWipeableToken::class);
		$invalidated = $this->createMock(IWipeableToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('getAllLoginsOfUser')
			->with('user123')
			->willReturn([1 => $token1, 2 => $token2, 3 => $token3, 4 => $invalidated]);
		// Once per login, which marks the other tokens of the login as well
		$sibling = $this->createMock(IWipeableToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->exactly(3))
			->method('markForWipe')
			->willReturnMap([
				[$token2, [$token2, $sibling]],
				[$token3, [$token3]],
				[$invalidated, []],
			]);
		$markedTokens = $this->recordMarkedTokens();

		$result = $this->remoteWipe->markAllTokensForWipe($user);

		$this->assertTrue($result);
		$this->assertSame([$token2, $sibling, $token3], $markedTokens->getArrayCopy());
	}

	public function testMarkAllTokensForWipeOfInvalidatedLogins(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$this->getAutoMock(ITokenProvider::class)->method('getAllLoginsOfUser')
			->willReturn([1 => $this->createMock(IWipeableToken::class)]);
		$this->getAutoMock(ITokenProvider::class)->method('markForWipe')
			->willReturn([]);

		$this->assertFalse($this->remoteWipe->markAllTokensForWipe($user));
	}

	public function testStartWipingNotAWipeToken(): void {
		$token = $this->createMock(IToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('getToken')
			->with('tk1')
			->willReturn($token);
		$this->getAutoMock(IEventDispatcher::class)->expects($this->never())
			->method('dispatch');

		$result = $this->remoteWipe->start('tk1');

		$this->assertFalse($result);
	}

	public function testStartWiping(): void {
		$token = $this->createMock(IToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('getToken')
			->with('tk1')
			->willThrowException(new WipeTokenException($token));
		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatch');
		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatch')
			->with(RemoteWipeStarted::class, $this->equalTo(new RemoteWipeStarted($token)));

		$result = $this->remoteWipe->start('tk1');

		$this->assertTrue($result);
	}

	public function testFinishWipingNotAWipeToken(): void {
		$token = $this->createMock(IToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('getToken')
			->with('tk1')
			->willReturn($token);
		$this->getAutoMock(IEventDispatcher::class)->expects($this->never())
			->method('dispatch');

		$result = $this->remoteWipe->finish('tk1');

		$this->assertFalse($result);
	}

	public function startFinishWiping() {
		$token = $this->createMock(IToken::class);
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('getToken')
			->with('tk1')
			->willThrowException(new WipeTokenException($token));
		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatch');
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('invalidateToken')
			->with($token);
		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatch')
			->with(RemoteWipeFinished::class, $this->equalTo(new RemoteWipeFinished($token)));

		$result = $this->remoteWipe->finish('tk1');

		$this->assertTrue($result);
	}

	public function testFinishWiping(): void {
		$token = $this->createMock(IToken::class);
		$token->method('getId')->willReturn(42);
		$token->method('getUID')->willReturn('user1');
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('getToken')
			->with('tk1')
			->willThrowException(new WipeTokenException($token));
		$this->getAutoMock(ITokenProvider::class)->expects($this->once())
			->method('invalidateToken')
			->with('tk1');
		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatch')
			->with(RemoteWipeFinished::class, $this->equalTo(new RemoteWipeFinished($token)));
		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'auth.remote_wipe.finished'
				&& $event->getParameters() === ['tokenId' => 42, 'userId' => 'user1']));

		$this->assertTrue($this->remoteWipe->finish('tk1'));
	}

	/**
	 * @return \ArrayObject<int, IToken> The tokens RemoteWipeMarked is dispatched for
	 */
	private function recordMarkedTokens(): \ArrayObject {
		$tokens = new \ArrayObject();
		$this->getAutoMock(IEventDispatcher::class)->method('dispatchTyped')
			->willReturnCallback(static function (RemoteWipeMarked $event) use ($tokens): void {
				$tokens[] = $event->getToken();
			});
		return $tokens;
	}
}
