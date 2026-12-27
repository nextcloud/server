<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Robin Appelman <robin@icewind.nl>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB\QueryBuilder\Sharded;

use Doctrine\DBAL\Query\QueryException;
use OC\DB\QueryBuilder\Sharded\AutoIncrementHandler;
use OC\DB\QueryBuilder\Sharded\InvalidShardedQueryException;
use OC\DB\QueryBuilder\Sharded\RoundRobinShardMapper;
use OC\DB\QueryBuilder\Sharded\ShardConnectionManager;
use OC\DB\QueryBuilder\Sharded\ShardDefinition;
use OC\DB\QueryBuilder\Sharded\ShardedQueryBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class SharedQueryBuilderTest extends TestCase {
	private IDBConnection $connection;
	private AutoIncrementHandler $autoIncrementHandler;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		if (PHP_INT_SIZE < 8) {
			$this->markTestSkipped('Test requires 64bit');
		}
		$this->connection = Server::get(IDBConnection::class);
		$this->autoIncrementHandler = Server::get(AutoIncrementHandler::class);
	}

	private function getQueryBuilder(string $table, string $shardColumn, string $primaryColumn, array $companionTables = []): ShardedQueryBuilder {
		return new ShardedQueryBuilder(
			$this->connection->getQueryBuilder(),
			[
				new ShardDefinition($table, $primaryColumn, [], $shardColumn, new RoundRobinShardMapper(), $companionTables, [], 0, 0),
			],
			$this->createMock(ShardConnectionManager::class),
			$this->autoIncrementHandler,
		);
	}

	public function testGetShardKeySingleParam(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->select('fileid', 'path')
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter(10, IQueryBuilder::PARAM_INT)));

		$this->assertEquals([], $query->getPrimaryKeys());
		$this->assertEquals([10], $query->getShardKeys());
	}

	public function testGetPrimaryKeyParam(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->select('fileid', 'path')
			->from('filecache')
			->where($query->expr()->in('fileid', $query->createNamedParameter([10, 11], IQueryBuilder::PARAM_INT)));

		$this->assertEquals([10, 11], $query->getPrimaryKeys());
		$this->assertEquals([], $query->getShardKeys());
	}

	#[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
	public function testValidateWithShardKey(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->select('fileid', 'path')
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter(10)));

		$query->validate();
	}

	#[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
	public function testValidateWithPrimaryKey(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->select('fileid', 'path')
			->from('filecache')
			->where($query->expr()->in('fileid', $query->createNamedParameter([10, 11], IQueryBuilder::PARAM_INT)));

		$query->validate();
	}

	public function testValidateWithNoKey(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->select('fileid', 'path')
			->from('filecache')
			->where($query->expr()->lt('size', $query->createNamedParameter(0)));

		$this->expectException(InvalidShardedQueryException::class);
		$query->validate();
		$this->fail('exception expected');
	}

	public function testAddValuesOnShardedTableInsertsPerShard(): void {
		$usedShards = [];
		$shardConnectionManager = $this->createMock(ShardConnectionManager::class);
		$shardConnectionManager->method('getConnection')
			->willReturnCallback(function (ShardDefinition $definition, int $shard) use (&$usedShards) {
				$usedShards[] = $shard;
				return $this->connection;
			});
		$query = new ShardedQueryBuilder(
			$this->connection->getQueryBuilder(),
			[
				new ShardDefinition('storages', 'numeric_id', [], 'numeric_id', new RoundRobinShardMapper(), [], [[], []], 0, 0),
			],
			$shardConnectionManager,
			$this->autoIncrementHandler,
		);

		$ids = [9990001, 9990002, 9990003];
		$query->insert('storages');
		foreach ($ids as $id) {
			$query->addValues([
				'numeric_id' => $query->createNamedParameter($id, IQueryBuilder::PARAM_INT),
				'id' => $query->createNamedParameter('bulk_insert::' . $id),
			]);
		}

		try {
			$this->assertSame(3, $query->executeStatement());
			$this->assertSame([1, 0, 1], $usedShards);

			$select = $this->connection->getQueryBuilder();
			$result = $select->select('numeric_id', 'id')
				->from('storages')
				->where($select->expr()->in('numeric_id', $select->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('numeric_id')
				->executeQuery();
			$this->assertEquals(array_map(static fn (int $id) => ['numeric_id' => $id, 'id' => 'bulk_insert::' . $id], $ids), $result->fetchAllAssociative());
			$result->closeCursor();
		} finally {
			$delete = $this->connection->getQueryBuilder();
			$delete->delete('storages')
				->where($delete->expr()->in('numeric_id', $delete->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
	}

	public function testAddValuesOnShardedTableRejectsMismatchedColumnsBeforeWriting(): void {
		$shardConnectionManager = $this->createMock(ShardConnectionManager::class);
		$shardConnectionManager->expects($this->never())->method('getConnection');
		$query = new ShardedQueryBuilder(
			$this->connection->getQueryBuilder(),
			[
				new ShardDefinition('storages', 'numeric_id', [], 'numeric_id', new RoundRobinShardMapper(), [], [[], []], 0, 0),
			],
			$shardConnectionManager,
			$this->autoIncrementHandler,
		);
		$query->insert('storages')
			->addValues([
				'numeric_id' => $query->createNamedParameter(9990001, IQueryBuilder::PARAM_INT),
				'id' => $query->createNamedParameter('bulk_insert::9990001'),
			])
			->addValues(['numeric_id' => $query->createNamedParameter(9990002, IQueryBuilder::PARAM_INT)]);

		$this->expectException(QueryException::class);
		$this->expectExceptionMessage('All rows of a bulk insert must set the same columns');
		$query->executeStatement();
	}

	public function testAddValuesOnShardedTableTwoBatchesOnSameBuilder(): void {
		$shardConnectionManager = $this->createMock(ShardConnectionManager::class);
		$shardConnectionManager->method('getConnection')
			->willReturn($this->connection);
		$query = new ShardedQueryBuilder(
			$this->connection->getQueryBuilder(),
			[
				new ShardDefinition('storages', 'numeric_id', [], 'numeric_id', new RoundRobinShardMapper(), [], [[], []], 0, 0),
			],
			$shardConnectionManager,
			$this->autoIncrementHandler,
		);

		$batches = [[9990001, 9990002], [9990003, 9990004]];
		$ids = array_merge(...$batches);
		$query->insert('storages');
		try {
			foreach ($batches as $batch) {
				foreach ($batch as $id) {
					$query->addValues([
						'numeric_id' => $query->createNamedParameter($id, IQueryBuilder::PARAM_INT),
						'id' => $query->createNamedParameter('bulk_insert::' . $id),
					]);
				}
				$this->assertSame(2, $query->executeStatement());
			}

			$select = $this->connection->getQueryBuilder();
			$result = $select->select('numeric_id')
				->from('storages')
				->where($select->expr()->in('numeric_id', $select->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('numeric_id')
				->executeQuery();
			$this->assertEquals($ids, $result->fetchFirstColumn());
			$result->closeCursor();
		} finally {
			$delete = $this->connection->getQueryBuilder();
			$delete->delete('storages')
				->where($delete->expr()->in('numeric_id', $delete->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
	}

	public function testValuesAfterBulkInsertOnNonShardedTable(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->insert('appconfig')
			->addValues(['configkey' => $query->createNamedParameter('a')])
			->addValues(['configkey' => $query->createNamedParameter('b')]);
		$query->insert('appconfig')
			->values(['configkey' => $query->createNamedParameter('c')]);

		$this->assertSame(1, substr_count($query->getSQL(), ':dcValue'));
	}

	public function testValuesRejectsAddedRowsOnNonShardedTable(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->insert('appconfig')
			->addValues(['configkey' => $query->createNamedParameter('a')])
			->addValues(['configkey' => $query->createNamedParameter('b')]);

		$this->expectException(QueryException::class);
		$query->values(['configkey' => $query->createNamedParameter('c')]);
	}

	public function testAddValuesOnNonShardedTable(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->insert('appconfig')
			->addValues(['configkey' => $query->createNamedParameter('a')])
			->addValues(['configkey' => $query->createNamedParameter('b')]);

		$this->assertMatchesRegularExpression('/^INSERT (INTO|ALL)/', $query->getSQL());
		$this->assertSame(2, substr_count($query->getSQL(), ':dcValue'));
	}

	#[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
	public function testValidateNonSharedTable(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->select('configvalue')
			->from('appconfig')
			->where($query->expr()->eq('configkey', $query->createNamedParameter('test')));

		$query->validate();
	}

	public function testGetShardKeyMultipleSingleParam(): void {
		$query = $this->getQueryBuilder('filecache', 'storage', 'fileid');
		$query->select('fileid', 'path')
			->from('filecache')
			->where($query->expr()->andX(
				$query->expr()->gt('mtime', $query->createNamedParameter(0), IQueryBuilder::PARAM_INT),
				$query->expr()->orX(
					$query->expr()->eq('storage', $query->createNamedParameter(10, IQueryBuilder::PARAM_INT)),
					$query->expr()->andX(
						$query->expr()->eq('storage', $query->createNamedParameter(11, IQueryBuilder::PARAM_INT)),
						$query->expr()->like('path', $query->createNamedParameter('foo/%'))
					)
				)
			));

		$this->assertEquals([], $query->getPrimaryKeys());
		$this->assertEquals([10, 11], $query->getShardKeys());
	}
}
