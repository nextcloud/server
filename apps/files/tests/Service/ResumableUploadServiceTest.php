<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\Db\ResumableUpload;
use OCA\Files\Db\ResumableUploadMapper;
use OCA\Files\Service\ResumableUploadService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Snowflake\ISnowflakeDecoder;
use OCP\Snowflake\ISnowflakeGenerator;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
final class ResumableUploadServiceTest extends TestCase {
	private const string USER_ID = 'resumable-upload-service-test';

	private ResumableUploadMapper $mapper;

	private ResumableUploadService $service;

	private int $now;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->mapper = Server::get(ResumableUploadMapper::class);
		$this->now = time();

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory
			->method('getTime')
			->willReturnCallback(fn (): int => $this->now);
		$this->service = new ResumableUploadService(
			$this->mapper,
			Server::get(ISnowflakeDecoder::class),
			$timeFactory,
		);

		$this->deleteUploads();
	}

	#[Override]
	protected function tearDown(): void {
		$this->deleteUploads();

		parent::tearDown();
	}

	private function deleteUploads(): void {
		foreach ($this->mapper->findBy(['userId' => self::USER_ID]) as $upload) {
			$this->service->delete($upload);
		}
	}

	/**
	 * Creates an upload with data that was created the given number of seconds ago.
	 */
	private function createUpload(int $age): ResumableUpload {
		$token = $this->getUniqueID('', 32);

		$upload = new ResumableUpload();
		$upload->userId = self::USER_ID;
		$upload->token = $token;

		$path = tempnam(sys_get_temp_dir(), 'upload-');
		$this->assertNotFalse($path);
		$upload->path = $path;
		$this->mapper->insert($upload);
		file_put_contents($upload->path, 'abc');

		$id = Server::get(ISnowflakeGenerator::class)->nextId(new \DateTimeImmutable('@' . ($this->now - $age)));
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update($this->mapper->getTableName())
			->set('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($upload->id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();

		$upload = $this->mapper->findByToken(self::USER_ID, $token);
		$this->assertNotNull($upload);
		return $upload;
	}

	private function assertUploadExists(ResumableUpload $upload): void {
		$this->assertNotNull($this->mapper->findByToken(self::USER_ID, $upload->token));
		$this->assertFileExists($upload->path);
	}

	private function assertUploadDeleted(ResumableUpload $upload): void {
		$this->assertNull($this->mapper->findByToken(self::USER_ID, $upload->token));
		$this->assertFileDoesNotExist($upload->path);
	}

	public function testGetRemainingLifetime(): void {
		$this->assertEquals(ResumableUploadService::LIFETIME, $this->service->getRemainingLifetime($this->createUpload(0)));
		$this->assertEquals(ResumableUploadService::LIFETIME - 60, $this->service->getRemainingLifetime($this->createUpload(60)));
		$this->assertEquals(0, $this->service->getRemainingLifetime($this->createUpload(ResumableUploadService::LIFETIME)));
		$this->assertEquals(0, $this->service->getRemainingLifetime($this->createUpload(ResumableUploadService::LIFETIME + 60)));
	}

	public function testFind(): void {
		$upload = $this->createUpload(ResumableUploadService::LIFETIME - 1);

		$found = $this->service->find(self::USER_ID, $upload->token);
		$this->assertNotNull($found);
		$this->assertEquals($upload->id, $found->id);
		$this->assertNull($this->service->find('other-user', $upload->token));
		$this->assertNull($this->service->find(self::USER_ID, 'unknown'));
		$this->assertUploadExists($upload);
	}

	public function testFindExpired(): void {
		$upload = $this->createUpload(ResumableUploadService::LIFETIME);

		$this->assertNull($this->service->find(self::USER_ID, $upload->token));
		$this->assertUploadDeleted($upload);
	}

	public function testDelete(): void {
		$upload = $this->createUpload(0);

		$this->service->delete($upload);
		$this->assertUploadDeleted($upload);
	}

	public function testDeleteWithoutData(): void {
		$upload = $this->createUpload(0);
		unlink($upload->path);

		$this->service->delete($upload);
		$this->assertUploadDeleted($upload);
	}

	public function testDeleteExpired(): void {
		$active = [
			$this->createUpload(0),
			$this->createUpload(ResumableUploadService::LIFETIME - 1),
		];
		$expired = [];
		// More than one batch
		for ($i = 0; $i < 101; ++$i) {
			$expired[] = $this->createUpload(ResumableUploadService::LIFETIME + $i);
		}

		$this->service->deleteExpired();

		foreach ($expired as $upload) {
			$this->assertUploadDeleted($upload);
		}

		foreach ($active as $upload) {
			$this->assertUploadExists($upload);
		}
	}
}
