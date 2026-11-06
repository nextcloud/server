<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\OpenMetrics\Exporters;

use Generator;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\Metric;
use OCP\OpenMetrics\MetricType;

class ActiveSessions implements IMetricFamily {
	public function __construct(
		private IDBConnection $connection,
	) {
	}

	#[\Override]
	public function name(): string {
		return 'active_sessions';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'sessions';
	}

	#[\Override]
	public function help(): string {
		return 'Number of active sessions';
	}

	#[\Override]
	public function metrics(): Generator {
		$now = time();
		$timeFrames = [
			'Last 5 minutes' => $now - 5 * 60,
			'Last 15 minutes' => $now - 15 * 60,
			'Last hour' => $now - 60 * 60,
			'Last day' => $now - 24 * 60 * 60,
		];
		foreach ($timeFrames as $label => $time) {
			$queryBuilder = $this->connection->getQueryBuilder();
			// The session tokens of one login are one session
			$logins = $this->connection->getQueryBuilder();
			$logins->selectDistinct($logins->func()->coalesce('login_id', 'id'))
				->from('authtoken')
				->where($logins->expr()->gte('last_activity', $queryBuilder->createNamedParameter($time)));
			$result = $queryBuilder->select($queryBuilder->func()->count('*'))
				->from($queryBuilder->createFunction('(' . $logins->getSQL() . ')'), 'logins')
				->executeQuery();

			yield new Metric((int)$result->fetchOne(), ['time' => $label]);
		}
	}
}
