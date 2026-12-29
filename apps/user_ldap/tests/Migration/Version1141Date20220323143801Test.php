<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Tests\Migration;

use OCA\User_LDAP\Migration\Version1141Date20220323143801;
use OCP\DB\IResult;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use Test\TestCase;

final class Version1141Date20220323143801Test extends TestCase {
	public function testPreSchemaChangeBeginTransactionFails(): void {
		$result = $this->createMock(IResult::class);
		$result->method('fetchOne')
			->willReturnOnConsecutiveCalls('cn=alice', false);
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'update', 'set'] as $method) {
			$queryBuilder->method($method)
				->willReturnSelf();
		}
		$queryBuilder->method('expr')
			->willReturn($this->createMock(IExpressionBuilder::class));
		$queryBuilder->method('func')
			->willReturn($this->createMock(IFunctionBuilder::class));
		$queryBuilder->method('executeQuery')
			->willReturn($result);

		$exception = new \RuntimeException('The transaction could not be started');
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')
			->willReturn($queryBuilder);
		$connection->method('beginTransaction')
			->willThrowException($exception);
		$connection->expects($this->never())
			->method('rollBack');
		$migration = new Version1141Date20220323143801($connection);

		$this->expectExceptionObject($exception);
		$migration->preSchemaChange($this->createMock(IOutput::class), fn (): ISchemaWrapper => $this->createMock(ISchemaWrapper::class), []);
	}
}
