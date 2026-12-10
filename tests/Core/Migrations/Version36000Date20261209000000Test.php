<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use Doctrine\DBAL\Schema\Table as DBALTable;
use OC\Core\Migrations\Version36000Date20261209000000;
use OC\DB\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use Test\TestCase;

class Version36000Date20261209000000Test extends TestCase {
	public function testAddsNullableOriginAndSkipsExistingColumn(): void {
		$table = new Table(new DBALTable('authtoken'));
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->with('authtoken')->willReturn($table);
		$output = $this->createMock(IOutput::class);
		$migration = new Version36000Date20261209000000();

		$this->assertSame($schema, $migration->changeSchema($output, fn () => $schema, []));
		$column = $table->getColumn('origin');
		$this->assertFalse($column->getNotnull());
		$this->assertNull($column->getDefault());
		$this->assertSame(32, $column->getLength());
		$this->assertNull($migration->changeSchema($output, fn () => $schema, []));
	}
}
