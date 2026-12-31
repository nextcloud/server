<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Security\ICrypto;
use Override;

#[AddColumn(table: 'calendarsubscriptions', name: 'password', type: ColumnType::TEXT, description: 'Encrypted password extracted from the source url')]
class Version3000Date20261019000000 extends SimpleMigrationStep {
	public function __construct(
		private readonly IDBConnection $connection,
		private readonly ICrypto $crypto,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('calendarsubscriptions');
		if ($table->hasColumn('password')) {
			return null;
		}

		$table->addColumn('password', Types::TEXT, [
			'notnull' => false,
		]);

		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$select = $this->connection->getQueryBuilder();
		$select->select('id', 'source')
			->from('calendarsubscriptions')
			->where($select->expr()->like('source', $select->createNamedParameter('%@%')))
			->andWhere($select->expr()->isNull('password'));
		$result = $select->executeQuery();

		$update = $this->connection->getQueryBuilder();
		$update->update('calendarsubscriptions')
			->set('source', $update->createParameter('source'))
			->set('password', $update->createParameter('password'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		while ($row = $result->fetchAssociative()) {
			[$source, $password] = $this->extractPassword((string)$row['source']);
			if ($password === null) {
				continue;
			}

			$update->setParameter('source', $source)
				->setParameter('password', $password)
				->setParameter('id', (int)$row['id'], IQueryBuilder::PARAM_INT)
				->executeStatement();
		}
		$result->closeCursor();
	}

	/**
	 * @return array{0: string, 1: ?string} the source without password and the encrypted password
	 */
	private function extractPassword(string $source): array {
		// the greedy match stops at the last '@' of the authority
		if (preg_match('/^([a-z][a-z0-9+.\-]*:\/\/)([^:\/?#]*):([^\/?#]+)@/i', $source, $matches) !== 1) {
			return [$source, null];
		}

		[$prefix, $scheme, $username, $password] = $matches;
		$source = $scheme . ($username === '' ? '' : $username . '@') . substr($source, strlen($prefix));
		return [$source, $this->crypto->encrypt(rawurldecode($password))];
	}
}
