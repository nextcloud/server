<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\DB\Middleware;

use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

final class SqliteImmediateTransactionDriver extends AbstractDriverMiddleware {
	#[\Override]
	public function connect(
		#[\SensitiveParameter]
		array $params,
	) {
		return new SqliteImmediateTransactionConnection(parent::connect($params));
	}
}
