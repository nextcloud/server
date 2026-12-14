<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Log;

use Error;
use OCP\ILogger;
use Psr\Log\LoggerInterface;
use Throwable;

class ErrorHandler {
	public function __construct(
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Remove password in URLs
	 */
	private static function removePassword(string $msg): string {
		return preg_replace('#//(.*):(.*)@#', '//xxx:xxx@', $msg);
	}

	/**
	 * Shutdown error handler, registered in both normal and debug modes.
	 *
	 * Logs the last recorded PHP error as critical if it has a fatal-class error type.
	 * Ignores warnings, notices and other non-fatal error types.
	 */
	public function onShutdown(): void {
		$error = error_get_last();
		$fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

		if ($error === null || ($error['type'] & $fatalTypes) === 0) {
			return;
		}

		$msg = $error['message'] . ' at ' . $error['file'] . '#' . $error['line'];
		$this->logger->critical(self::removePassword($msg), ['app' => 'PHP']);
	}

	/**
	 * Uncaught exception handler, registered except in CLI debug mode, which uses the template manager.
	 *
	 * Logs uncaught exceptions as critical.
	 */
	public function onException(Throwable $exception): void {
		$class = get_class($exception);
		$msg = $exception->getMessage();
		$msg = "$class: $msg at " . $exception->getFile() . '#' . $exception->getLine();
		$this->logger->critical(self::removePassword($msg), ['app' => 'PHP']);
	}

	/**
	 * Recoverable error handler, registered as the PHP error handler when debug mode is disabled.
	 *
	 * Logs errors enabled by error_reporting(); respects the @ suppression mask.
	 */
	public function onError(int $number, string $message, string $file, int $line): bool {
		if (!(error_reporting() & $number)) {
			return true;
		}

		$msg = $message . ' at ' . $file . '#' . $line;
		$e = new Error(self::removePassword($msg));
		$this->logger->log(self::errnoToLogLevel($number), $e->getMessage(), ['app' => 'PHP']);
		return true;
	}

	/**
	 * Debug-mode error handler.
	 *
	 * Registered as the PHP error handler when debug mode is enabled.
	 * Logs handled errors without checking error_reporting(), including
	 * errors suppressed with @.
	 */
	public function onAll(int $number, string $message, string $file, int $line): bool {
		$msg = $message . ' at ' . $file . '#' . $line;
		$e = new Error(self::removePassword($msg));
		$this->logger->log(self::errnoToLogLevel($number), $e->getMessage(), ['app' => 'PHP']);
		return true;
	}

	private static function errnoToLogLevel(int $errno): int {
		return match ($errno) {
			E_WARNING, E_USER_WARNING => ILogger::WARN,
			E_DEPRECATED, E_USER_DEPRECATED => ILogger::DEBUG,
			E_NOTICE, E_USER_NOTICE => ILogger::INFO,
			default => ILogger::ERROR,
		};
	}
}
