<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Sharing;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class InstanceMapper extends AbstractStringMapper {
	public const int LOCAL_INSTANCE_ID = -1;

	public function __construct(
		IDBConnection $connection,
	) {
		parent::__construct($connection, 'sharing_instance_map', 'instance_url', 'instance_id');
	}

	/**
	 * Ensure a dummy `-1 => "_"` mapping exists for mapping to the `null` instance.
	 *   We would like to use `""` as a dummy value, but oracle won't let us :(
	 *   We would like to use `0` as the dummy id, but mariadb/mysql won't let us :(
	 *
	 * We don't actually query this mapping, we just need it to exists for foreign key constraints
	 */
	public function ensureLocalMapping(): void {
		$this->connection->beginTransaction();
		if ($this->loadFromDbById(self::LOCAL_INSTANCE_ID) === null) {
			$query = $this->connection->getQueryBuilder();
			$query->insert($this->mappingTable)
				->values([
					$this->idColumn => $query->createNamedParameter(self::LOCAL_INSTANCE_ID, IQueryBuilder::PARAM_INT),
					$this->stringColumn => $query->createNamedParameter('_'),
				]);
			$query->executeStatement();
		}
		$this->connection->commit();
	}

	public function getInstanceId(?string $value): int {
		if ($value === '') {
			throw new \ValueError('Instance cannot be an empty string');
		}

		return ($value === null) ? self::LOCAL_INSTANCE_ID : parent::getId($value);
	}

	/**
	 * @return non-empty-string|null
	 */
	public function getInstanceUrl(int|string|null $id): ?string {
		if ($id === null || (int)$id === self::LOCAL_INSTANCE_ID) {
			return null;
		}

		/** @var non-empty-string $instance */
		$instance = parent::getValue((int)$id);
		return $instance;
	}
}
