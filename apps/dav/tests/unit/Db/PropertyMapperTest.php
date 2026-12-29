<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Db;

use OCA\DAV\Db\Property;
use OCA\DAV\Db\PropertyMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class PropertyMapperTest extends TestCase {
	#[\Override]
	protected function tearDown(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('properties')
			->where($qb->expr()->in('userid', $qb->createNamedParameter(['property_test', 'property-test'], IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();

		parent::tearDown();
	}

	public function testDeleteByUserId(): void {
		$mapper = Server::get(PropertyMapper::class);
		foreach (['property_test', 'property-test'] as $userId) {
			$property = new Property();
			$property->setUserid($userId);
			$property->setPropertypath('calendars/shared/inbox');
			$property->setPropertyname('{DAV:}test');
			$property->setPropertyvalue('value');
			$property->setValuetype(1);
			$mapper->insert($property);
		}

		$mapper->deleteByUserId('property_test');

		$this->assertCount(0, $mapper->findPropertyByPathAndName('property_test', 'calendars/shared/inbox', '{DAV:}test'));
		$this->assertCount(1, $mapper->findPropertyByPathAndName('property-test', 'calendars/shared/inbox', '{DAV:}test'));
	}
}
