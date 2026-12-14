<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace lib\AppFramework\Db;

use Doctrine\DBAL\Driver\Exception as TheDriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OC\DB\Exceptions\DbalException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Test\TestCase;

class TransactionalTest extends TestCase {
	private IDBConnection&MockObject $db;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->db = $this->createMock(IDBConnection::class);
	}

	public function testAtomicRollback(): void {
		$test = new class($this->db) {
			use TTransactional;

			public function __construct(
				private IDBConnection $db,
			) {
			}

			public function fail(): void {
				$this->atomic(function (): void {
					throw new RuntimeException('nope');
				}, $this->db);
			}
		};
		$this->db->expects(self::once())
			->method('beginTransaction');
		$this->db->expects(self::once())
			->method('rollback');
		$this->db->expects(self::never())
			->method('commit');
		$this->expectException(RuntimeException::class);

		$test->fail();
	}

	public function testAtomicCommit(): void {
		$test = new class($this->db) {
			use TTransactional;

			public function __construct(
				private IDBConnection $db,
			) {
			}

			public function succeed(): int {
				return $this->atomic(function () {
					return 3;
				}, $this->db);
			}
		};
		$this->db->expects(self::once())
			->method('beginTransaction');
		$this->db->expects(self::never())
			->method('rollback');
		$this->db->expects(self::once())
			->method('commit');

		$result = $test->succeed();

		self::assertEquals(3, $result);
	}

	public function testAtomicNoRollbackAfterFailedCommit(): void {
		$exception = new RuntimeException('The commit failed');
		$this->db->expects(self::once())
			->method('commit')
			->willThrowException($exception);
		$this->db->expects(self::never())
			->method('rollBack');

		$this->expectExceptionObject($exception);
		$this->createTest()->run(static fn (): int => 3);
	}

	public function testAtomicKeepsTheErrorIfRollbackFails(): void {
		$exception = new RuntimeException('nope');
		$this->db->expects(self::once())
			->method('rollBack')
			->willThrowException(new RuntimeException('The rollback failed'));

		$this->expectExceptionObject($exception);
		$this->createTest()->run(static function () use ($exception): void {
			throw $exception;
		});
	}

	public static function dataAtomicRetry(): array {
		return [
			'deadlock' => [
				'exceptionClass' => DeadlockException::class,
				'inTransaction' => false,
				'expectedAttempts' => 3,
			],
			'error that can not be retried' => [
				'exceptionClass' => DriverException::class,
				'inTransaction' => false,
				'expectedAttempts' => 1,
			],
			'lock wait timeout' => [
				'exceptionClass' => LockWaitTimeoutException::class,
				'inTransaction' => false,
				'expectedAttempts' => 1,
			],
			'lock wait timeout on SQLite' => [
				'exceptionClass' => LockWaitTimeoutException::class,
				'inTransaction' => false,
				'expectedAttempts' => 3,
				'databaseProvider' => IDBConnection::PLATFORM_SQLITE,
			],
			'deadlock in an enclosing transaction' => [
				'exceptionClass' => DeadlockException::class,
				'inTransaction' => true,
				'expectedAttempts' => 1,
			],
			'lock wait timeout in an enclosing transaction' => [
				'exceptionClass' => LockWaitTimeoutException::class,
				'inTransaction' => true,
				'expectedAttempts' => 1,
				'databaseProvider' => IDBConnection::PLATFORM_SQLITE,
			],
		];
	}

	/** @param class-string<DriverException> $exceptionClass */
	#[DataProvider('dataAtomicRetry')]
	public function testAtomicRetryFails(string $exceptionClass, bool $inTransaction, int $expectedAttempts, string $databaseProvider = IDBConnection::PLATFORM_MYSQL): void {
		$this->db->method('inTransaction')
			->willReturn($inTransaction);
		$this->db->method('getDatabaseProvider')
			->willReturn($databaseProvider);
		$this->db->expects(self::exactly($expectedAttempts))
			->method('beginTransaction');

		$exception = $this->createException($exceptionClass);

		$this->expectExceptionObject($exception);
		$this->createTest()->retry(static function () use ($exception): void {
			throw $exception;
		});
	}

	public function testAtomicRetrySucceeds(): void {
		$exception = $this->createException(DeadlockException::class);
		$attempts = 0;

		$result = $this->createTest()->retry(static function () use ($exception, &$attempts): int {
			if (++$attempts < 3) {
				throw $exception;
			}
			return $attempts;
		});

		self::assertSame(3, $result);
	}

	public function testAtomicRetryWaitsLongerBeforeEveryAttempt(): void {
		$exception = $this->createException(DeadlockException::class);
		$attempts = 0;
		$start = hrtime(true);

		$this->createTest()->retry(static function () use ($exception, &$attempts): void {
			if (++$attempts < 11) {
				throw $exception;
			}
		}, 11);

		// With a wait that doesn't grow, ten retries take 500 ms at most
		self::assertGreaterThanOrEqual(550, (hrtime(true) - $start) / 1_000_000);
	}

	/** @param class-string<DriverException> $class */
	private function createException(string $class): DbalException {
		return DbalException::wrap(new $class($this->createMock(TheDriverException::class), null));
	}

	private function createTest(): object {
		return new class($this->db) {
			use TTransactional;

			public function __construct(
				private IDBConnection $db,
			) {
			}

			public function run(callable $fn): mixed {
				return $this->atomic($fn, $this->db);
			}

			public function retry(callable $fn, int $maxRetries = 3): mixed {
				return $this->atomicRetry($fn, $this->db, $maxRetries);
			}
		};
	}
}
