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
		// Loaded first: oauth2_access_tokens.token_id has no index, so a subquery would scan it once per token
		$qb = $this->connection->getQueryBuilder();
		$tokenIds = $qb->select('token_id')
			->from('oauth2_access_tokens')
			->executeQuery()
			->fetchFirstColumn();

		$qb = $this->connection->getQueryBuilder();
		$qb->update('authtoken')
			->set('origin', $qb->createNamedParameter(TokenOrigin::OAuth2->value, IQueryBuilder::PARAM_STR))
			->where($qb->expr()->isNull('origin'))
			->andWhere($qb->expr()->in('id', $qb->createParameter('ids')));

		$updated = 0;
		foreach (array_chunk($tokenIds, IQueryBuilder::MAX_IN_PARAMETERS) as $ids) {
			$qb->setParameter('ids', $ids, IQueryBuilder::PARAM_INT_ARRAY);
			$updated += $qb->executeStatement();
		}

		$output->info("Set the origin of $updated OAuth2 app passwords");
	}
}
