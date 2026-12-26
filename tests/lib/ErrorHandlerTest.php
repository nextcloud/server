<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\Log\ErrorHandler;
use OCP\ILogger;
use Psr\Log\LoggerInterface;

class ErrorHandlerTest extends TestCase {
	private ErrorHandler $errorHandler;
	private int $errorReporting;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->errorHandler = $this->createInstanceWithMocks(ErrorHandler::class);

		$this->errorReporting = error_reporting(E_ALL);
	}

	#[\Override]
	protected function tearDown(): void {
		error_reporting($this->errorReporting);
		parent::tearDown();
	}

	/**
	 * provide username, password combinations for testRemovePassword
	 * @return array
	 */
	public static function passwordProvider(): array {
		return [
			['us:er', 'pass@word'],
			['us:er', 'password'],
			['user', '-C:R,w)@6*}'],
			['user', 'pass:word'],
			['user', 'pass@word'],
			['user', 'password'],
			['user:test@cloud', 'password'],
			['user@owncloud.org', 'password'],
			['user@test@owncloud.org', 'password'],
		];
	}

	/**
	 * @param string $username
	 * @param string $password
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('passwordProvider')]
	public function testRemovePasswordFromError($username, $password): void {
		$url = 'http://' . $username . ':' . $password . '@owncloud.org';
		$expectedResult = 'http://xxx:xxx@owncloud.org';
		$this->getAutoMock(LoggerInterface::class)->expects(self::once())
			->method('log')
			->with(
				ILogger::ERROR,
				'Could not reach ' . $expectedResult . ' at file#4',
				['app' => 'PHP'],
			);

		$result = $this->errorHandler->onError(E_USER_ERROR, 'Could not reach ' . $url, 'file', 4);

		self::assertTrue($result);
	}

	public function testOnShutdownIgnoresSuppressedWarning(): void {
		$this->getAutoMock(LoggerInterface::class)->expects(self::never())
			->method('critical');

		// Let PHP record the warning in error_get_last(), as it does before our handler is registered
		set_error_handler(static fn (): bool => false);
		try {
			@trigger_error('Suppressed warning', E_USER_WARNING);
		} finally {
			restore_error_handler();
		}
		self::assertSame(E_USER_WARNING, error_get_last()['type'] ?? null);

		$this->errorHandler->onShutdown();
		error_clear_last();
	}

	public function testOnShutdownWithoutError(): void {
		$this->getAutoMock(LoggerInterface::class)->expects(self::never())
			->method('critical');

		error_clear_last();
		$this->errorHandler->onShutdown();
	}
}
