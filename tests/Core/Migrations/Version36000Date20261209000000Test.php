<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use Doctrine\DBAL\Schema\Table as DBALTable;
use OC\Core\Migrations\Version36000Date20261209000000;
use OC\DB\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use Test\TestCase;

class Version36000Date20261209000000Test extends TestCase {
	public function testChangesDurationToBigIntAndSkipsWhenAlreadyBigInt(): void {
		$table = new Table(new DBALTable('job_runs'));
		$table->addColumn('duration', Types::INTEGER, ['notnull' => true, 'default' => 0]);

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('job_runs')->willReturn(true);
		$schema->method('getTable')->with('job_runs')->willReturn($table);
		$output = $this->createMock(IOutput::class);
		$migration = new Version36000Date20261209000000();

		$this->assertSame($schema, $migration->changeSchema($output, fn () => $schema, []));
		$column = $table->getColumn('duration');
		$this->assertSame(Types::BIGINT, $column->getType()->getName());
		$this->assertSame(20, $column->getLength());
		$this->assertNull($migration->changeSchema($output, fn () => $schema, []));
	}
}
