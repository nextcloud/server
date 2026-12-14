<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\Db;

use Doctrine\DBAL\Schema\Table;
use OC\Core\Command\Db\ConvertType;
use OC\DB\Connection;
use OC\DB\ConnectionFactory;
use OC\DB\MySqlTools;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Test\TestCase;

#[Group('DB')]
final class ConvertTypeCopyTableTest extends TestCase {
	public function testCopyTableBeginTransactionFails(): void {
		$exception = new \RuntimeException('The transaction could not be started');
		$fromConnection = Server::get(Connection::class);
		$toConnection = $this->createMock(Connection::class);
		$toConnection->method('getPrefix')
			->willReturn($fromConnection->getPrefix());
		$toConnection->method('getQueryBuilder')
			->willReturnCallback($fromConnection->getQueryBuilder(...));
		$toConnection->method('beginTransaction')
			->willThrowException($exception);
		$toConnection->expects($this->never())
			->method('rollBack');

		$command = new class(Server::get(IConfig::class), Server::get(ConnectionFactory::class), Server::get(IAppManager::class), Server::get(IURLGenerator::class), Server::get(MySqlTools::class)) extends ConvertType {
			#[\Override]
			public function copyTable(Connection $fromDB, Connection $toDB, Table $table, InputInterface $input, OutputInterface $output): void {
				parent::copyTable($fromDB, $toDB, $table, $input, $output);
			}
		};
		$input = $this->createMock(InputInterface::class);
		$input->method('getOption')
			->with('chunk-size')
			->willReturn('1000');

		$this->expectExceptionObject($exception);
		$command->copyTable($fromConnection, $toConnection, new Table($fromConnection->getPrefix() . 'appconfig'), $input, new NullOutput());
	}
}
