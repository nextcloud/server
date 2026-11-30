<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\DB\Middleware;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Doctrine middleware that makes SQLite transactions take the write lock when
 * they start, if the database uses the write-ahead log.
 *
 * A deferred transaction that reads first can't write anymore once another
 * connection has written. SQLite then fails right away with "database is locked"
 * without waiting for the busy timeout. An immediate transaction waits for the
 * write lock when it starts, unless the results of another query are still open.
 */
final class SqliteImmediateTransactionMiddleware implements Middleware {
	#[\Override]
	public function wrap(Driver $driver): Driver {
		return new SqliteImmediateTransactionDriver($driver);
	}
}
