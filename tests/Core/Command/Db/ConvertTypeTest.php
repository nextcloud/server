<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\Db;

use OC\Core\Command\Db\ConvertType;
use OC\DB\Connection;
use OC\DB\ConnectionFactory;
use OCP\App\IAppManager;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Test\TestCase;

class ConvertTypeTest extends TestCase {
	private ConnectionFactory&MockObject $connectionFactory;
	private ConvertType $command;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->connectionFactory = $this->createMock(ConnectionFactory::class);
		$this->command = new ConvertType(
			$this->createMock(IConfig::class),
			$this->connectionFactory,
			$this->createMock(IAppManager::class),
		);
	}

	private function getConnectionParams(string $hostname, ?string $port = null): array {
		$captured = [];
		$this->connectionFactory->method('createConnectionParams')->willReturn([]);
		$this->connectionFactory->method('getConnection')->willReturnCallback(function (string $type, array $params) use (&$captured) {
			$captured = $params;
			return $this->createMock(Connection::class);
		});
		$arguments = [
			'type' => 'pgsql',
			'username' => 'nextcloud',
			'hostname' => $hostname,
			'database' => 'nextcloud',
			'--password' => 'secret',
		];
		if ($port !== null) {
			$arguments['--port'] = $port;
		}
		$input = new ArrayInput($arguments, $this->command->getDefinition());
		$method = new \ReflectionMethod(ConvertType::class, 'getToDBConnection');
		$method->setAccessible(true);
		$method->invoke($this->command, $input, new NullOutput());
		return $captured;
	}

	public function testGetToDBConnectionSplitsPortFromHostname(): void {
		$params = $this->getConnectionParams('db.example:5433');
		$this->assertSame('db.example', $params['host']);
		$this->assertSame(5433, $params['port']);
		$this->assertArrayNotHasKey('unix_socket', $params);
	}

	public function testGetToDBConnectionSplitsSocketFromHostname(): void {
		$params = $this->getConnectionParams('localhost:/run/postgresql');
		$this->assertSame('localhost', $params['host']);
		$this->assertSame('/run/postgresql', $params['unix_socket']);
		$this->assertArrayNotHasKey('port', $params);
	}

	public function testGetToDBConnectionKeepsPlainHostname(): void {
		$params = $this->getConnectionParams('db.example');
		$this->assertSame('db.example', $params['host']);
		$this->assertArrayNotHasKey('port', $params);
		$this->assertArrayNotHasKey('unix_socket', $params);
	}

	public function testGetToDBConnectionKeepsExplicitPortOption(): void {
		$params = $this->getConnectionParams('db.example', '5434');
		$this->assertSame('db.example', $params['host']);
		$this->assertSame('5434', $params['port']);
	}

	public function testGetToDBConnectionHostnamePortWinsOverPortOption(): void {
		$params = $this->getConnectionParams('db.example:5433', '5434');
		$this->assertSame('db.example', $params['host']);
		$this->assertSame(5433, $params['port']);
	}
}
