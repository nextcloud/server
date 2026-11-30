<?php

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\DB;

use OC\DB\ConnectionFactory;
use OC\DB\Middleware\ConnectionActivityMiddleware;
use OC\DB\Middleware\SqliteImmediateTransactionMiddleware;
use OC\SystemConfig;
use OCP\ICacheFactory;
use Test\TestCase;

class ConnectionFactoryTest extends TestCase {
	public function splitHostFromPortAndSocketData() {
		return [
			['127.0.0.1', ['host' => '127.0.0.1']],
			['db.example.org', ['host' => 'db.example.org']],
			['unix', ['host' => 'unix']],
			['[::1]', ['host' => '[::1]']],
			['127.0.0.1:3306', ['host' => '127.0.0.1', 'port' => 3306]],
			['db.example.org:3306', ['host' => 'db.example.org', 'port' => 3306]],
			['unix:3306', ['host' => 'unix', 'port' => 3306]],
			['[::1]:3306', ['host' => '[::1]', 'port' => 3306]],
			['unix:/socket', ['host' => 'unix', 'unix_socket' => '/socket']],
		];
	}

	/**
	 * @dataProvider splitHostFromPortAndSocketData
	 * @param string $host
	 * @param array $expected
	 */
	public function testSplitHostFromPortAndSocket($host, array $expected) {
		/** @var SystemConfig $config */
		$config = $this->createMock(SystemConfig::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$factory = new ConnectionFactory($config, $cacheFactory);

		$this->assertEquals($expected, self::invokePrivate($factory, 'splitHostFromPortAndSocket', [$host]));
	}

	public function testPgsqlSslConnection(): void {
		/** @var SystemConfig|\PHPUnit\Framework\MockObject\MockObject $config */
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')
			->willReturnCallback(function ($key, $default) {
				return match ($key) {
					'dbtype' => 'pgsql',
					'pgsql_ssl' => [
						'mode' => 'verify-full',
						'cert' => 'client.crt',
						'key' => 'client.key',
						'crl' => 'client.crl',
						'rootcert' => 'rootCA.crt',
					],
					default => $default,
				};
			});
		$factory = new ConnectionFactory($config);

		$params = $factory->createConnectionParams();

		$this->assertEquals('pdo_pgsql', $params['driver']);
		$this->assertEquals('verify-full', $params['sslmode']);
		$this->assertEquals('rootCA.crt', $params['sslrootcert']);
		$this->assertEquals('client.crt', $params['sslcert']);
		$this->assertEquals('client.key', $params['sslkey']);
		$this->assertEquals('client.crl', $params['sslcrl']);
	}

	public function testSqliteBusyTimeoutDefault(): void {
		/** @var SystemConfig|\PHPUnit\Framework\MockObject\MockObject $config */
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')
			->willReturnCallback(fn ($key, $default) => match ($key) {
				'dbtype' => 'sqlite3',
				default => $default,
			});
		$factory = new ConnectionFactory($config);

		$params = $factory->createConnectionParams();

		$this->assertSame(30000, $params['sqlite.busy_timeout']);
	}

	public static function dataMiddlewares(): array {
		$default = [ConnectionActivityMiddleware::class];
		$sqlite = [SqliteImmediateTransactionMiddleware::class, ConnectionActivityMiddleware::class];

		return [
			'mysql' => ['type' => 'mysql', 'expected' => $default],
			'oci' => ['type' => 'oci', 'expected' => $default],
			'pgsql' => ['type' => 'pgsql', 'expected' => $default],
			'sqlite' => ['type' => 'sqlite', 'expected' => $sqlite],
			'sqlite3' => ['type' => 'sqlite3', 'expected' => $sqlite],
		];
	}

	/**
	 * @dataProvider dataMiddlewares
	 */
	public function testMiddlewares(string $type, array $expected): void {
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')
			->willReturnArgument(1);
		$factory = new ConnectionFactory($config, $this->createMock(ICacheFactory::class));

		$connection = $factory->getConnection($type, ['host' => 'localhost']);

		$this->assertSame($expected, array_map(get_class(...), $connection->getConfiguration()->getMiddlewares()));
	}

	public function testSqliteBusyTimeoutConfigured(): void {
		/** @var SystemConfig|\PHPUnit\Framework\MockObject\MockObject $config */
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')
			->willReturnCallback(fn ($key, $default) => match ($key) {
				'dbtype' => 'sqlite3',
				'sqlite.busy_timeout' => 5000,
				default => $default,
			});
		$factory = new ConnectionFactory($config);

		$params = $factory->createConnectionParams();

		$this->assertSame(5000, $params['sqlite.busy_timeout']);
	}
}
