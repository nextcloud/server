<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\Db;

use OC\Core\Command\Db\ConvertType;
use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\ConnectionFactory;
use OC\DB\MySqlTools;
use OC\SystemConfig;
use OCP\App\IAppManager;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Test\TestCase;

class ConvertTypeTest extends TestCase {
	private IURLGenerator&MockObject $urlGenerator;
	private MySqlTools&MockObject $mySqlTools;
	private QuestionHelper&MockObject $questionHelper;
	private InputInterface&MockObject $input;
	private Connection&MockObject $toDB;
	private BufferedOutput $output;
	private ConvertType $command;

	protected function setUp(): void {
		parent::setUp();
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->mySqlTools = $this->createMock(MySqlTools::class);
		$this->questionHelper = $this->createMock(QuestionHelper::class);
		$this->input = $this->createMock(InputInterface::class);
		$this->toDB = $this->createMock(Connection::class);
		$this->output = new BufferedOutput();

		$this->command = new ConvertType(
			$this->createMock(IConfig::class),
			$this->createMock(ConnectionFactory::class),
			$this->createMock(IAppManager::class),
			$this->urlGenerator,
			$this->mySqlTools,
		);
		$this->command->setHelperSet(new HelperSet(['question' => $this->questionHelper]));
	}

	private function checkTarget(): bool {
		return self::invokePrivate($this->command, 'checkTargetSupports4Byte', [$this->toDB, $this->input, $this->output]);
	}

	public function testNonMysqlTargetIsNotChecked(): void {
		$this->input->method('getArgument')->with('type')->willReturn('pgsql');
		$this->input->expects($this->never())->method('getOption');
		$this->mySqlTools->expects($this->never())->method('supports4ByteCharset');
		$this->questionHelper->expects($this->never())->method('ask');

		$this->assertTrue($this->checkTarget());
		$this->assertSame('', $this->output->fetch());
	}

	public function testMysqlTargetWith4ByteSupport(): void {
		$this->input->method('getArgument')->with('type')->willReturn('mysql');
		$this->mySqlTools->expects($this->once())
			->method('supports4ByteCharset')
			->with($this->isInstanceOf(ConnectionAdapter::class))
			->willReturn(true);
		$this->questionHelper->expects($this->never())->method('ask');

		$this->assertTrue($this->checkTarget());
		$this->assertSame('', $this->output->fetch());
	}

	public function testMysqlTargetWithout4ByteSupportFails(): void {
		$this->input->method('getArgument')->with('type')->willReturn('mysql');
		$this->input->method('getOption')->with('skip-utf8mb4-check')->willReturn(false);
		$this->mySqlTools->method('supports4ByteCharset')->willReturn(false);
		$this->urlGenerator->method('linkToDocs')
			->with('admin-mysql-utf8mb4')
			->willReturn('https://docs.example.com/mysql_4byte_support');
		$this->questionHelper->expects($this->never())->method('ask');

		$this->assertFalse($this->checkTarget());
		$display = $this->output->fetch();
		$this->assertStringContainsString('does not support 4-byte characters', $display);
		$this->assertStringContainsString('https://docs.example.com/mysql_4byte_support', $display);
		$this->assertStringContainsString('--skip-utf8mb4-check', $display);
	}

	public static function hostnameProvider(): array {
		// source dbhost, target type, target hostname, --port option,
		// expected final host, port and socket after the factory merge
		return [
			'host with port' => ['source.example', 'pgsql', 'db.example:5433', null, 'db.example', 5433, null],
			'host with socket' => ['source.example', 'pgsql', 'localhost:/run/postgresql', null, 'localhost', null, '/run/postgresql'],
			'plain host' => ['source.example', 'pgsql', 'db.example', null, 'db.example', null, null],
			'port option overrides hostname port' => ['source.example', 'pgsql', 'db.example:5433', '6543', 'db.example', '6543', null],
			'target without port does not inherit source port' => ['source.example:5433', 'pgsql', 'target.example', null, 'target.example', null, null],
			'target with port does not inherit source socket' => ['localhost:/run/source.sock', 'mysql', 'target.example:3306', null, 'target.example', 3306, null],
			'port option does not keep source socket' => ['localhost:/run/source.sock', 'mysql', 'target.example', '3307', 'target.example', '3307', null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('hostnameProvider')]
	public function testHostnamePortAndSocketAreParsed(string $sourceHost, string $type, string $hostname, ?string $portOption, string $expectedHost, int|string|null $expectedPort, ?string $expectedSocket): void {
		$systemConfig = $this->createMock(SystemConfig::class);
		$systemConfig->method('getValue')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => $key === 'dbhost' ? $sourceHost : $default
		);
		$connectionFactory = $this->getMockBuilder(ConnectionFactory::class)
			->setConstructorArgs([$systemConfig, $this->createMock(ICacheFactory::class)])
			->onlyMethods(['getConnection'])
			->getMock();

		// Run the same final merge getConnection() performs, so the
		// assertions cover the parameters handed to Doctrine, including
		// any port/socket re-read from the source config.
		$finalParams = null;
		$toDB = $this->toDB;
		$connectionFactory->expects($this->once())
			->method('getConnection')
			->willReturnCallback(static function (string $connectionType, array $params) use (&$finalParams, $connectionFactory, $toDB) {
				$finalParams = $connectionFactory->createConnectionParams('', $params, $connectionType);
				return $toDB;
			});

		$command = new ConvertType(
			$this->createMock(IConfig::class),
			$connectionFactory,
			$this->createMock(IAppManager::class),
			$this->urlGenerator,
			$this->mySqlTools,
		);

		$this->input->method('getArgument')->willReturnMap([
			['type', $type],
			['hostname', $hostname],
			['username', 'nextcloud'],
			['database', 'nextcloud'],
		]);
		$this->input->method('getOption')->willReturnMap([
			['password', 'secret'],
			['port', $portOption],
		]);

		self::invokePrivate($command, 'getToDBConnection', [$this->input, $this->output]);

		foreach ([$finalParams, $finalParams['primary'], $finalParams['replica'][0]] as $params) {
			$this->assertSame($expectedHost, $params['host']);
			if ($expectedPort === null) {
				$this->assertArrayNotHasKey('port', $params);
			} else {
				$this->assertSame($expectedPort, $params['port']);
			}
			if ($expectedSocket === null) {
				$this->assertArrayNotHasKey('unix_socket', $params);
			} else {
				$this->assertSame($expectedSocket, $params['unix_socket']);
			}
		}
	}

	public function testMysqlTargetWithout4ByteSupportSkipped(): void {
		$this->input->method('getArgument')->with('type')->willReturn('mysql');
		$this->input->method('getOption')->with('skip-utf8mb4-check')->willReturn(true);
		$this->mySqlTools->method('supports4ByteCharset')->willReturn(false);
		$this->questionHelper->expects($this->never())->method('ask');

		$this->assertTrue($this->checkTarget());
		$this->assertStringContainsString('does not support 4-byte characters', $this->output->fetch());
	}
}
