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
use Symfony\Component\Process\Process;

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

	public function testShutdownIgnoresRecordedSuppressedWarning(): void {
		$this->getAutoMock(LoggerInterface::class)->expects(self::never())
			->method('critical');

		error_clear_last();
		// Let PHP record the warning instead of having PHPUnit handle it.
		set_error_handler(static fn (): bool => false, E_USER_WARNING);
		try {
			@trigger_error('Suppressed warning', E_USER_WARNING);
			$error = error_get_last();
			self::assertNotNull($error);
			self::assertSame(E_USER_WARNING, $error['type']);

			$this->errorHandler->onShutdown();
		} finally {
			restore_error_handler();
			error_clear_last();
		}
	}

	public function testShutdownLogsFatalErrorAsCritical(): void {
		$root = dirname(__DIR__, 2);
		$process = new Process([
			PHP_BINARY,
			'-d', 'display_errors=stderr',
			'-d', 'log_errors=0',
			'-r',
			<<<'PHP'
			require $argv[1] . '/3rdparty/autoload.php';
			require $argv[1] . '/lib/private/Log/ErrorHandler.php';

			$logger = new class extends \Psr\Log\AbstractLogger {
				public function log($level, string|\Stringable $message, array $context = []): void {
					echo $level . ': ' . $message;
				}
			};
			$handler = new \OC\Log\ErrorHandler($logger);
			register_shutdown_function($handler->onShutdown(...));
			nextcloud_test_undefined_function();
			PHP,
			$root,
		]);

		self::assertNotSame(0, $process->run());
		self::assertStringStartsWith(
			'critical: Uncaught Error: Call to undefined function nextcloud_test_undefined_function()',
			$process->getOutput(),
		);
	}

	public function testShutdownDoesNothingWithoutRecordedError(): void {
		$this->getAutoMock(LoggerInterface::class)->expects(self::never())
			->method('critical');

		error_clear_last();
		$this->errorHandler->onShutdown();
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
}
