<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use Doctrine\DBAL\Schema\Table as DBALTable;
use OC\Core\Migrations\Version36000Date20261208000000;
use OC\DB\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use Test\TestCase;

class Version36000Date20261208000000Test extends TestCase {
	public function testAddsIndexedNullableMaxExpiresAndSkipsExistingColumn(): void {
		$table = new Table(new DBALTable('authtoken'));
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->with('authtoken')->willReturn($table);
		$output = $this->createMock(IOutput::class);
		$migration = new Version36000Date20261208000000();

		$this->assertSame($schema, $migration->changeSchema($output, fn () => $schema, []));
		$column = $table->getColumn('max_expires');
		$this->assertFalse($column->getNotnull());
		$this->assertNull($column->getDefault());
		$this->assertTrue($column->getUnsigned());
		$this->assertTrue($table->hasIndex('authtoken_max_expires_idx'));
		$this->assertNull($migration->changeSchema($output, fn () => $schema, []));
	}
}
