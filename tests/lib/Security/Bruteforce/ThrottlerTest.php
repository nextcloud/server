<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Security\Bruteforce;

use OC\Security\Bruteforce\Backend\IBackend;
use OC\Security\Bruteforce\Throttler;
use OC\Security\Ip\BruteforceAllowList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\ICrypto;
use Test\TestCase;

class ThrottlerTest extends TestCase {
	private Throttler $throttler;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->throttler = $this->createInstanceWithMocks(Throttler::class);
	}

	public function testRegisterAttemptFromAllowListedIp(): void {
		$this->getAutoMock(IConfig::class)->method('getSystemValueBool')
			->with('auth.bruteforce.protection.enabled', true)
			->willReturn(true);
		$this->getAutoMock(BruteforceAllowList::class)->method('isBypassListed')
			->with('10.10.10.10')
			->willReturn(true);

		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatchTyped')
			->with(new CriticalActionPerformedEvent(
				'Bruteforce attempt from "{ip}" detected for action "{action}" not throttled due to allow-list.',
				['ip' => '10.10.10.10', 'action' => 'login'],
				false,
				'auth.bruteforce.bypassed',
			));
		$this->getAutoMock(IBackend::class)->expects($this->never())
			->method('registerAttempt');

		$this->throttler->registerAttempt('login', '10.10.10.10');
	}

	public function testRegisterAttempt(): void {
		$this->getAutoMock(IConfig::class)->method('getSystemValueBool')
			->with('auth.bruteforce.protection.enabled', true)
			->willReturn(true);
		$this->getAutoMock(BruteforceAllowList::class)->method('isBypassListed')
			->with('10.10.10.10')
			->willReturn(false);

		$this->getAutoMock(IEventDispatcher::class)->expects($this->never())
			->method('dispatchTyped');
		$this->getAutoMock(IBackend::class)->expects($this->once())
			->method('registerAttempt')
			->with('10.10.10.10', '10.10.10.10/32', $this->anything(), 'login', []);

		$this->throttler->registerAttempt('login', '10.10.10.10');
	}

	public function testRegisterAttemptWithProtectionDisabled(): void {
		$this->getAutoMock(IConfig::class)->method('getSystemValueBool')
			->with('auth.bruteforce.protection.enabled', true)
			->willReturn(false);

		$this->getAutoMock(IEventDispatcher::class)->expects($this->never())
			->method('dispatchTyped');
		$this->getAutoMock(IBackend::class)->expects($this->never())
			->method('registerAttempt');

		$this->throttler->registerAttempt('login', '10.10.10.10');
	}

	public function testGetAttemptsAfterResetDelay(): void {
		$this->getAutoMock(IConfig::class)->method('getSystemValueBool')
			->with('auth.bruteforce.protection.enabled', true)
			->willReturn(true);
		$this->getAutoMock(BruteforceAllowList::class)->method('isBypassListed')
			->with('10.10.10.10')
			->willReturn(false);

		$this->getAutoMock(IBackend::class)->expects($this->once())
			->method('resetAttempts')
			->with('10.10.10.10/32', 'login', ['user' => 'bob']);
		$this->getAutoMock(IBackend::class)->expects($this->once())
			->method('getAttempts')
			->with('10.10.10.10/32', $this->anything(), 'login')
			->willReturn(11);

		$this->throttler->resetDelay('10.10.10.10', 'login', ['user' => 'bob']);
		$this->assertSame(11, $this->throttler->getAttempts('10.10.10.10', 'login'));
	}

	public function testResetDelayMatchesUniqueAttempt(): void {
		$this->getAutoMock(IConfig::class)->method('getSystemValueBool')
			->with('auth.bruteforce.protection.enabled', true)
			->willReturn(true);
		$this->getAutoMock(ICrypto::class)->method('calculateHMAC')
			->with('token')
			->willReturn('hmac');

		$metadata = ['token' => 'token', IThrottler::UNIQUE_ATTEMPT_IDENTIFIER => 'token'];
		$stored = ['token' => 'token', 'unique_hash' => bin2hex('hmac')];

		$this->getAutoMock(IBackend::class)->method('getAttempts')->willReturn(0);
		$this->getAutoMock(IBackend::class)->expects($this->once())
			->method('registerAttempt')
			->with('10.10.10.10', '10.10.10.10/32', $this->anything(), 'talk', $stored);
		$this->getAutoMock(IBackend::class)->expects($this->once())
			->method('resetAttempts')
			->with('10.10.10.10/32', 'talk', $stored);

		$this->throttler->registerUniqueAttempt('talk', '10.10.10.10', 'token', $metadata);
		$this->throttler->resetDelay('10.10.10.10', 'talk', $metadata);
	}
}
