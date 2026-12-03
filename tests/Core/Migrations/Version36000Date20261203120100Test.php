<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use Doctrine\DBAL\Schema\Table as DBALTable;
use OC\Core\Migrations\Version36000Date20261203120100;
use OC\DB\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class Version36000Date20261203120100Test extends TestCase {
	public static function dataAutoincrement(): array {
		return [
			'auto-increment id' => [true],
			'already migrated' => [false],
		];
	}

	#[DataProvider('dataAutoincrement')]
	public function testDropsAutoincrementOnlyOnce(bool $autoincrement): void {
		$table = new Table(new DBALTable('systemtag'));
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => $autoincrement]);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->with('systemtag')->willReturn($table);
		$schema->expects($autoincrement ? $this->once() : $this->never())
			->method('dropAutoincrementColumn')
			->with('systemtag', 'id');

		$result = (new Version36000Date20261203120100())->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertSame($autoincrement ? $schema : null, $result);
	}
}
