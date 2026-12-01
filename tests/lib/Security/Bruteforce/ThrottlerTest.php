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
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ThrottlerTest extends TestCase {
	public function testGetAttemptsAfterResetDelay(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')
			->with('auth.bruteforce.protection.enabled', true)
			->willReturn(true);
		$allowList = $this->createMock(BruteforceAllowList::class);
		$allowList->method('isBypassListed')
			->with('10.10.10.10')
			->willReturn(false);

		// Only the attempts matching the metadata are removed,
		// so the remaining ones of the action still have to be counted
		$backend = $this->createMock(IBackend::class);
		$backend->expects($this->once())
			->method('resetAttempts')
			->with('10.10.10.10/32', 'login', ['user' => 'bob']);
		$backend->expects($this->once())
			->method('getAttempts')
			->with('10.10.10.10/32', $this->anything(), 'login')
			->willReturn(11);

		$throttler = new Throttler(
			$this->createMock(ITimeFactory::class),
			$this->createMock(LoggerInterface::class),
			$config,
			$backend,
			$allowList,
			$this->createMock(IEventDispatcher::class),
		);

		$throttler->resetDelay('10.10.10.10', 'login', ['user' => 'bob']);
		$this->assertSame(11, $throttler->getAttempts('10.10.10.10', 'login'));
	}
}
