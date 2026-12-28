<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Jack Arru
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Migrations;

use Doctrine\DBAL\Schema\Table as DBALTable;
use OC\Core\Migrations\Version36000Date20261225123000;
use OC\DB\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class Version36000Date20261225123000Test extends TestCase {
	public static function bucketLengths(): array {
		return [
			'original width' => [40, 63],
			'already migrated' => [63, 63],
			'wider column' => [128, 128],
			'unspecified width' => [null, null],
		];
	}

	#[DataProvider('bucketLengths')]
	public function testBucketNameLength(?int $initial, ?int $expected): void {
		$table = new Table(new DBALTable('preview_locations'));
		$column = $table->addColumn('bucket_name', Types::STRING, ['length' => $initial, 'notnull' => true]);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->with('preview_locations')->willReturn($table);
		$output = $this->createMock(IOutput::class);
		$migration = new Version36000Date20261225123000();

		$result = $migration->changeSchema($output, fn () => $schema, []);
		$this->assertSame($initial === $expected ? null : $schema, $result);
		$this->assertSame($expected, $column->getLength());
		$this->assertTrue($column->getNotnull());
		$this->assertNull($migration->changeSchema($output, fn () => $schema, []));
	}
}
