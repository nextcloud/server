<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Tests\Migration;

use OCA\Files_External\Migration\Version1015Date20211104103506;
use OCA\Files_External\Service\DBConfigService;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Security\ICrypto;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class Version1015Date20211104103506Test extends TestCase {
	private const BUCKET = 'files-external-migration-test';

	private IDBConnection $connection;
	private DBConfigService $dbConfig;

	private array $mounts = [];
	private ?int $storageId = null;

	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);
		$this->dbConfig = new DBConfigService($this->connection, Server::get(ICrypto::class));
	}

	protected function tearDown(): void {
		foreach ($this->mounts as $mount) {
			$this->dbConfig->removeMount($mount);
		}
		if ($this->storageId !== null) {
			$delete = $this->connection->getQueryBuilder();
			$delete->delete('storages')
				->where($delete->expr()->eq('numeric_id', $delete->createNamedParameter($this->storageId)))
				->executeStatement();
		}

		parent::tearDown();
	}

	private function addMount(string $mountPoint, array $config): void {
		$id = $this->dbConfig->addMount($mountPoint, 'amazons3', 'amazons3::accesskey', 100, DBConfigService::MOUNT_TYPE_ADMIN);
		$this->mounts[] = $id;
		foreach ($config as $key => $value) {
			$this->dbConfig->setConfig($id, $key, $value);
		}
	}

	private function addStorage(string $id): void {
		$insert = $this->connection->getQueryBuilder();
		$insert->insert('storages')
			->values(['id' => $insert->createNamedParameter($id)])
			->executeStatement();
		$this->storageId = $insert->getLastInsertId();
	}

	public static function dataPostSchemaChange(): array {
		return [
			'hostname' => [
				'config' => ['bucket' => self::BUCKET, 'hostname' => 's3.example.test', 'region' => 'us-east-1', 'key' => 'access-key'],
				'expectedId' => 'amazon::external::' . md5('s3.example.test:' . self::BUCKET . ':access-key'),
			],
			'default hostname' => [
				'config' => ['bucket' => self::BUCKET, 'hostname' => '', 'region' => '', 'key' => 'access-key'],
				'expectedId' => 'amazon::external::' . md5('s3.eu-west-1.amazonaws.com:' . self::BUCKET . ':access-key'),
			],
			'default hostname of a region' => [
				'config' => ['bucket' => self::BUCKET, 'hostname' => '', 'region' => 'us-east-1', 'key' => 'access-key'],
				'expectedId' => 'amazon::external::' . md5('s3.us-east-1.amazonaws.com:' . self::BUCKET . ':access-key'),
			],
			'no optional settings' => [
				'config' => ['bucket' => self::BUCKET],
				'expectedId' => 'amazon::external::' . md5('s3.eu-west-1.amazonaws.com:' . self::BUCKET . ':'),
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataPostSchemaChange')]
	public function testPostSchemaChangeMovesS3StoragesToTheIdOfTheirMount(array $config, string $expectedId): void {
		$this->addMount('/s3', $config);
		$this->addMount('/s3-without-bucket', []);
		$this->addStorage('amazon::' . self::BUCKET);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info');
		$migration = new Version1015Date20211104103506($this->connection, $logger);

		$migration->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		$select = $this->connection->getQueryBuilder();
		$select->select('id')
			->from('storages')
			->where($select->expr()->eq('numeric_id', $select->createNamedParameter($this->storageId)));
		$this->assertSame($expectedId, $select->executeQuery()->fetchOne());
	}
}
