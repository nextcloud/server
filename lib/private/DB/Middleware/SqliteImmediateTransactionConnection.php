<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\DB\Middleware;

use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;

final class SqliteImmediateTransactionConnection extends AbstractConnectionMiddleware {
	private bool $usesWriteAheadLog = false;

	/**
	 * The transaction stays deferred if the write lock isn't available, so that
	 * it can still be used to read.
	 *
	 * Before PHP 8.4, PDO only knows about the transactions it started itself.
	 * That's why it starts a deferred one, which is then replaced.
	 */
	#[\Override]
	public function beginTransaction(): bool {
		if (!$this->usesWriteAheadLog()) {
			return parent::beginTransaction();
		}

		parent::beginTransaction();

		try {
			parent::exec('COMMIT');
		} catch (Exception) {
			// A write statement is still open
			return true;
		}

		try {
			parent::exec('BEGIN IMMEDIATE');
		} catch (Exception) {
			parent::exec('BEGIN');
		}

		return true;
	}

	/**
	 * In all other journal modes, an immediate transaction needs an exclusive
	 * lock to be committed, even if it hasn't written anything.
	 */
	private function usesWriteAheadLog(): bool {
		if ($this->usesWriteAheadLog) {
			return true;
		}

		try {
			return $this->usesWriteAheadLog = parent::query('PRAGMA journal_mode')->fetchOne() === 'wal';
		} catch (Exception) {
			// The database is locked
			return false;
		}
	}
}
