<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use Doctrine\DBAL\Schema\Table as DBALTable;
use OC\Core\Migrations\Version31000Date20261203120000;
use OC\DB\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use Test\TestCase;

class Version31000Date20261203120000Test extends TestCase {
	private function runMigration(Table $table): ?ISchemaWrapper {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->with('systemtag')->willReturn($table);
		return (new Version31000Date20261203120000())->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);
	}

	public function testAddsMissingColumns(): void {
		$table = new Table(new DBALTable('systemtag'));

		$this->assertNotNull($this->runMigration($table));

		$etag = $table->getColumn('etag');
		$this->assertFalse($etag->getNotnull());
		$this->assertSame(32, $etag->getLength());
		$color = $table->getColumn('color');
		$this->assertFalse($color->getNotnull());
		$this->assertSame(6, $color->getLength());

		$this->assertNull($this->runMigration($table));
	}

	public function testOnlyAddsColumnsThatAreMissing(): void {
		$table = new Table(new DBALTable('systemtag'));
		$table->addColumn('etag', Types::STRING, ['notnull' => false, 'length' => 32]);

		$this->assertNotNull($this->runMigration($table));
		$this->assertTrue($table->hasColumn('color'));
	}
}
