<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Setup;

use Doctrine\DBAL\Result;
use Doctrine\DBAL\Statement;
use OC\DB\Connection;
use OC\DB\ConnectionFactory;
use OC\Setup\PostgreSQL;
use OC\SystemConfig;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PostgreSQLTest extends TestCase {
	private const PGSQL_SSL = [
		'mode' => 'verify-full',
		'rootcert' => '/rootCA.crt',
		'cert' => '/client.crt',
		'key' => '/client.key',
	];

	private SystemConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;
	private PostgreSQL $database;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(SystemConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')
			->willReturnCallback(fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$this->database = new PostgreSQL(
			$l10n,
			$this->config,
			$this->logger,
			$this->createMock(ISecureRandom::class),
		);
	}

	/**
	 * PostgreSQL is configured through its own set of connection parameters instead of PDO
	 * driver options. They are only read from the system config, so they have to be
	 * persisted by initialize() - before any connection is opened by setupDatabase().
	 */
	public function testInitializePersistsPgsqlSsl(): void {
		$this->config->expects($this->once())
			->method('setValues')
			->with([
				'dbname' => 'nextcloud',
				'dbhost' => 'db.example.org',
				'dbtableprefix' => 'oc_',
				'pgsql_ssl' => self::PGSQL_SSL,
			]);

		$this->database->initialize($this->options(['pgsql_ssl' => self::PGSQL_SSL]));
	}

	/**
	 * The database independent options provided by the web installer and the CLI have to
	 * end up in the `pgsql_ssl` connection parameters.
	 */
	public function testInitializeMapsEncryptionOptions(): void {
		$this->config->expects($this->once())
			->method('setValues')
			->with([
				'dbname' => 'nextcloud',
				'dbhost' => 'db.example.org',
				'dbtableprefix' => 'oc_',
				'pgsql_ssl' => self::PGSQL_SSL + ['crl' => '/client.crl'],
			]);

		$this->database->initialize($this->options([
			'dbsslmode' => 'verify-full',
			'dbsslca' => '/rootCA.crt',
			'dbsslcert' => '/client.crt',
			'dbsslkey' => '/client.key',
			'dbsslcrl' => '/client.crl',
		]));
	}

	/**
	 * A `pgsql_ssl` value provided as raw config value, e.g. through an autoconfig file,
	 * must survive the mapped options.
	 */
	public function testInitializeMergesWithRawPgsqlSsl(): void {
		$this->config->expects($this->once())
			->method('setValues')
			->with([
				'dbname' => 'nextcloud',
				'dbhost' => 'db.example.org',
				'dbtableprefix' => 'oc_',
				'pgsql_ssl' => ['rootcert' => '/rootCA.crt', 'mode' => 'verify-full'],
			]);

		$this->database->initialize($this->options([
			'pgsql_ssl' => ['rootcert' => '/rootCA.crt'],
			'dbsslmode' => 'verify-full',
		]));
	}

	public function testValidateRejectsUnsupportedEncryptionOptions(): void {
		// There is no PDO attribute to skip the host verification for PostgreSQL,
		// the sslmode covers it
		$errors = $this->database->validate($this->options(['dbsslnoverify' => true]));

		$this->assertEquals([
			'The database option "dbsslnoverify" is not supported by PostgreSQL',
		], $errors);
	}

	public function testValidateRejectsIncompleteClientCertificate(): void {
		$errors = $this->database->validate($this->options(['dbsslkey' => '/client.key']));

		$this->assertEquals([
			'The database options "dbsslcert" and "dbsslkey" have to be provided together',
		], $errors);
	}

	public function testValidateAcceptsEncryptionOptions(): void {
		$errors = $this->database->validate($this->options([
			'dbsslmode' => 'verify-full',
			'dbsslca' => '/rootCA.crt',
			'dbsslcert' => '/client.crt',
			'dbsslkey' => '/client.key',
			'dbsslcrl' => '/client.crl',
		]));

		$this->assertEquals([], $errors);
	}

	public static function emptyPgsqlSsl(): array {
		return [
			'not provided' => [[]],
			'empty array' => [['pgsql_ssl' => []]],
			'null' => [['pgsql_ssl' => null]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('emptyPgsqlSsl')]
	public function testInitializeSkipsEmptyPgsqlSsl(array $additional): void {
		$this->config->expects($this->once())
			->method('setValues')
			->with([
				'dbname' => 'nextcloud',
				'dbhost' => 'db.example.org',
				'dbtableprefix' => 'oc_',
			]);

		$this->database->initialize($this->options($additional));
	}

	/**
	 * A malformed option must never be persisted, as that would end up configuring an
	 * unencrypted connection while the admin expects an encrypted one.
	 */
	public function testInitializeRejectsMalformedPgsqlSsl(): void {
		$this->config->expects($this->once())
			->method('setValues')
			->with([
				'dbname' => 'nextcloud',
				'dbhost' => 'db.example.org',
				'dbtableprefix' => 'oc_',
			]);
		$this->logger->expects($this->once())
			->method('error');

		$this->database->initialize($this->options(['pgsql_ssl' => 'verify-full']));
	}

	public function testValidateRejectsMalformedPgsqlSsl(): void {
		$errors = $this->database->validate($this->options(['pgsql_ssl' => 'verify-full']));

		$this->assertEquals([
			'The database option "pgsql_ssl" for PostgreSQL has to be a list of values',
		], $errors);
	}

	public function testValidateAcceptsPgsqlSsl(): void {
		$errors = $this->database->validate($this->options(['pgsql_ssl' => self::PGSQL_SSL]));

		$this->assertEquals([], $errors);
	}

	/**
	 * Connections are opened right away, so the new database has to exist before
	 * connecting to it. Granting the permissions still needs the admin login data.
	 */
	public function testSetupCreatesDatabaseBeforeConnectingToIt(): void {
		$steps = [];

		$result = $this->createMock(IResult::class);
		// the admin can create roles, neither the new user nor the database exist yet
		$result->method('rowCount')->willReturnOnConsecutiveCalls(1, 0, 0, 0);
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'andWhere'] as $method) {
			$queryBuilder->method($method)->willReturnSelf();
		}
		$queryBuilder->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$queryBuilder->method('executeQuery')->willReturn($result);

		$connection = $this->createMock(Connection::class);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);
		$connection->method('prepare')
			->willReturnCallback(function (string $sql) use (&$steps): Statement {
				$steps[] = implode(' ', array_slice(explode(' ', $sql), 0, 2));
				return $this->createMock(Statement::class);
			});
		$connection->method('executeQuery')
			->willReturnCallback(function (string $sql) use (&$steps): Result {
				$steps[] = implode(' ', array_slice(explode(' ', $sql), 0, 2));
				return $this->createMock(Result::class);
			});

		$connectionFactory = $this->createMock(ConnectionFactory::class);
		$connectionFactory->method('getConnection')
			->willReturnCallback(function (string $type, array $params) use (&$steps, $connection): Connection {
				$steps[] = 'connect to ' . ($params['dbname'] ?? 'nextcloud') . ' as ' . $params['user'] . ':' . $params['password'];
				return $connection;
			});

		$values = [];
		$this->config->method('setValues')
			->willReturnCallback(function (array $configs) use (&$values): void {
				$values = array_merge($values, $configs);
			});
		$this->config->method('getValue')
			->willReturnCallback(function (string $key, mixed $default = '') use (&$values): mixed {
				return $values[$key] ?? $default;
			});
		$this->logger->expects($this->never())->method('warning');

		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn('generated-password');
		$database = new class($this->createMock(IL10N::class), $this->config, $this->logger, $random, $connectionFactory) extends PostgreSQL {
			public function __construct(
				IL10N $trans,
				SystemConfig $config,
				LoggerInterface $logger,
				ISecureRandom $random,
				private ConnectionFactory $connectionFactory,
			) {
				parent::__construct($trans, $config, $logger, $random);
			}

			#[\Override]
			protected function createConnectionFactory(): ConnectionFactory {
				return $this->connectionFactory;
			}
		};
		$database->initialize($this->options());
		$database->setupDatabase();

		$this->assertSame('oc_admin', $values['dbuser']);
		$this->assertNotSame('admin-password', $values['dbpassword']);
		$this->assertSame([
			'connect to postgres as admin:admin-password',
			'CREATE USER',
			'CREATE DATABASE',
			'connect to nextcloud as admin:admin-password',
			'GRANT CREATE',
			'connect to nextcloud as oc_admin:' . $values['dbpassword'],
		], $steps);
	}

	private function options(array $additional = []): array {
		return array_merge([
			'dbuser' => 'admin',
			'dbpass' => 'admin-password',
			'dbname' => 'nextcloud',
			'dbhost' => 'db.example.org',
		], $additional);
	}
}
