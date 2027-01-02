<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\BackgroundJobs;

use OC\Authentication\RememberLogin\RememberLoginTokenMapper;
use OC\Authentication\Token\IProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

class CleanupLoginTokens extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly IDBConnection $connection,
		private readonly RememberLoginTokenMapper $rememberLoginTokenMapper,
		private readonly IConfig $config,
	) {
		parent::__construct($time);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
		$this->setInterval(24 * 60 * 60);
	}

	#[\Override]
	protected function run($argument): void {
		$currentTime = $this->time->getTime();
		$rememberMeMaxAge = $this->config->getSystemValueInt('remember_login_cookie_lifetime', 60 * 60 * 24 * 15);

		$this->rememberLoginTokenMapper->deleteOlderThan($currentTime - $rememberMeMaxAge);
		$this->rememberLoginTokenMapper->deleteSupersededBefore($currentTime - IProvider::SUPERSEDED_GRACE_PERIOD);

		// TODO: remove in Nextcloud 37, after adding a repair step to delete legacy 'login_token' entries from the 'preferences' table
		// The timestamps are compared as text, which needs the same number of digits
		$cutoff = max($currentTime - $rememberMeMaxAge, 1_000_000_000);
		$qb = $this->connection->getQueryBuilder();
		$qb
			->delete('preferences')
			->where($qb->expr()->eq('appid', $qb->expr()->literal('login_token')))
			->andWhere($qb->expr()->lt('configvalue', $qb->createNamedParameter($cutoff), IQueryBuilder::PARAM_STR))
			->executeStatement();
	}
}
