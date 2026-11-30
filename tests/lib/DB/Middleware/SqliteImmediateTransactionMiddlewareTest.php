<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB\Middleware;

use Doctrine\DBAL\Driver;
use OC\DB\Middleware\SqliteImmediateTransactionDriver;
use OC\DB\Middleware\SqliteImmediateTransactionMiddleware;
use Test\TestCase;

final class SqliteImmediateTransactionMiddlewareTest extends TestCase {
	public function testWrap(): void {
		$driver = $this->createMock(Driver::class);

		$wrappedDriver = (new SqliteImmediateTransactionMiddleware())->wrap($driver);

		$this->assertInstanceOf(SqliteImmediateTransactionDriver::class, $wrappedDriver);
	}
}
