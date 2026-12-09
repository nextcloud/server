<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Migration;

use Closure;
use OC\Authentication\Token\TokenOrigin;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Marks the app passwords of existing OAuth2 clients, created before the token origin was recorded
 */
#[DataCleansing(table: 'authtoken', description: 'set the origin of OAuth2 app passwords')]
final class Version030000Date20261209000000 extends SimpleMigrationStep {
	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$tokenIds = $this->connection->getQueryBuilder();
		$tokenIds->select('token_id')
			->from('oauth2_access_tokens');

		$qb = $this->connection->getQueryBuilder();
		$qb->update('authtoken')
			->set('origin', $qb->createNamedParameter(TokenOrigin::OAuth2->value, IQueryBuilder::PARAM_STR))
			->where($qb->expr()->isNull('origin'))
			->andWhere($qb->expr()->in('id', $qb->createFunction($tokenIds->getSQL())));
		$updated = $qb->executeStatement();

		$output->info("Set the origin of $updated OAuth2 app passwords");
	}
}
