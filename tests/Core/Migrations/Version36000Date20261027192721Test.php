<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use Doctrine\DBAL\Schema\Schema;
use OC\Core\Migrations\Version36000Date20261027192721;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use Test\TestCase;

class Version36000Date20261027192721Test extends TestCase {
	public function testReplacesTheIndexOnLastActivity(): void {
		$schema = new SchemaWrapper($this->createMock(Connection::class), new Schema());
		$authtoken = $schema->createTable('authtoken');
		$authtoken->addColumn('id', Types::BIGINT);
		$authtoken->addColumn('last_activity', Types::INTEGER);
		$authtoken->addIndex(['last_activity'], 'authtoken_last_activity_idx');
		$authtoken->addIndex(['last_activity'], 'authtoken_last_activity_index');
		$remember = $schema->createTable('remember_login_tokens');
		$output = $this->createMock(IOutput::class);
		$migration = new Version36000Date20261027192721();

		$migration->changeSchema($output, fn () => $schema, []);
		// An old index next to the new one is dropped as well
		$authtoken->addIndex(['last_activity'], 'authtoken_last_activity_idx');
		$migration->changeSchema($output, fn () => $schema, []);

		foreach ([$authtoken->getColumn('login_id'), $authtoken->getColumn('superseded_at'), $remember->getColumn('superseded_at')] as $column) {
			$this->assertFalse($column->getNotnull());
			$this->assertTrue($column->getUnsigned());
		}
		$this->assertSame(['last_activity', 'login_id', 'id'], $authtoken->getIndex('authtoken_activity_login_idx')->getColumns());
		$this->assertSame(['login_id'], $authtoken->getIndex('authtoken_login_id_idx')->getColumns());
		$this->assertFalse($authtoken->hasIndex('authtoken_last_activity_idx'));
		$this->assertFalse($authtoken->hasIndex('authtoken_last_activity_index'));
	}
}
