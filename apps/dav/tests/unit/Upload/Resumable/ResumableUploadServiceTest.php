<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload\Resumable;

use OCA\DAV\Upload\Resumable\ResumableUpload;
use OCA\DAV\Upload\Resumable\ResumableUploadBackend;
use OCA\DAV\Upload\Resumable\ResumableUploadMapper;
use OCA\DAV\Upload\Resumable\ResumableUploadService;
use OCA\DAV\Upload\Resumable\ResumableUploadWriterFactory;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Snowflake\ISnowflakeDecoder;
use OCP\Snowflake\ISnowflakeGenerator;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
final class ResumableUploadServiceTest extends TestCase {
	use UserTrait;

	private const string USER = 'resumable-upload-service-user';

	private ResumableUploadMapper $mapper;

	private ResumableUploadService $service;

	private int $now;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->createUser(self::USER, '');
		self::loginAsUser(self::USER);
		Server::get(IRootFolder::class)->getUserFolder(self::USER);

		$this->mapper = Server::get(ResumableUploadMapper::class);
		$this->now = time();

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory
			->method('getTime')
			->willReturnCallback(fn (): int => $this->now);
		$this->service = new ResumableUploadService(
			$this->mapper,
			Server::get(ResumableUploadWriterFactory::class),
			Server::get(ISecureRandom::class),
			Server::get(ISnowflakeDecoder::class),
			$timeFactory,
			Server::get(LoggerInterface::class),
		);

		$this->deleteUploads();
	}

	#[Override]
	protected function tearDown(): void {
		$this->deleteUploads();

		parent::tearDown();
	}

	private function deleteUploads(): void {
		foreach ($this->mapper->findBy(['userId' => self::USER]) as $upload) {
			$this->service->delete($upload);
		}
	}

	/**
	 * Creates an upload with data that was created the given number of seconds ago.
	 */
	private function createUpload(int $age): ResumableUpload {
		$upload = $this->service->create(self::USER, null, '/' . self::USER . '/files/test-' . $age . '.txt', 'files/' . self::USER . '/test-' . $age . '.txt');
		$this->assertNotNull($upload);
		$this->assertTrue($this->partFileExists($upload->partPath));
		if ($age === 0) {
			return $upload;
		}

		$id = Server::get(ISnowflakeGenerator::class)->nextId(new \DateTimeImmutable('@' . ($this->now - $age)));
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update($this->mapper->getTableName())
			->set('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($upload->id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();

		$upload = $this->mapper->findByToken(self::USER, null, $upload->token);
		$this->assertNotNull($upload);
		return $upload;
	}

	private function assertUploadExists(ResumableUpload $upload): void {
		$this->assertNotNull($this->mapper->findByToken(self::USER, null, $upload->token));
		$this->assertTrue($this->partFileExists($upload->partPath));
	}

	private function assertUploadDeleted(ResumableUpload $upload): void {
		$this->assertNull($this->mapper->findByToken(self::USER, null, $upload->token));
		$this->assertFalse($this->partFileExists($upload->partPath));
	}

	/**
	 * Part files are not in the file cache, so they are looked up on their storage.
	 *
	 * @return array{IStorage, string}
	 */
	private function getPartStorage(string $path): array {
		$mount = Server::get(IMountManager::class)->find($path);
		$this->assertNotNull($mount);
		$storage = $mount->getStorage();
		$this->assertNotNull($storage);
		return [$storage, $mount->getInternalPath($path)];
	}

	private function partFileExists(string $path): bool {
		[$storage, $internalPath] = $this->getPartStorage($path);
		return $storage->file_exists($internalPath);
	}

	public function testCreate(): void {
		$upload = $this->service->create(self::USER, null, '/' . self::USER . '/files/test.txt', 'files/' . self::USER . '/test.txt');
		$this->assertNotNull($upload);
		$this->assertEquals(self::USER, $upload->userId);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $upload->token);
		$this->assertEquals('/' . self::USER . '/files/test.txt', $upload->targetPath);
		$this->assertEquals(ResumableUploadBackend::PartFile, $upload->backend);
		$this->assertStringStartsWith('/' . self::USER . '/files/', $upload->partPath);
		$this->assertStringEndsWith('.resumable-' . $upload->token . '.part', $upload->partPath);
		$this->assertNull($upload->size);
		$this->assertFalse($upload->complete);
		$this->assertUploadExists($upload);
		$this->assertEquals(0, $this->service->getWriter($upload)->getOffset());
	}

	public function testUpdate(): void {
		$upload = $this->createUpload(0);
		$upload->size = 9;
		$upload->complete = true;

		$this->service->update($upload);

		$found = $this->service->find(self::USER, null, $upload->token);
		$this->assertNotNull($found);
		$this->assertEquals(9, $found->size);
		$this->assertTrue($found->complete);
	}

	public function testGetRemainingLifetime(): void {
		$this->assertEquals(ResumableUploadService::LIFETIME, $this->service->getRemainingLifetime($this->createUpload(0)));
		$this->assertEquals(ResumableUploadService::LIFETIME - 60, $this->service->getRemainingLifetime($this->createUpload(60)));
		$this->assertEquals(0, $this->service->getRemainingLifetime($this->createUpload(ResumableUploadService::LIFETIME)));
		$this->assertEquals(0, $this->service->getRemainingLifetime($this->createUpload(ResumableUploadService::LIFETIME + 60)));
	}

	public function testFind(): void {
		$upload = $this->createUpload(ResumableUploadService::LIFETIME - 1);

		$found = $this->service->find(self::USER, null, $upload->token);
		$this->assertNotNull($found);
		$this->assertEquals($upload->id, $found->id);
		$this->assertNull($this->service->find('other-user', null, $upload->token));
		$this->assertNull($this->service->find(self::USER, null, 'unknown'));
		$this->assertUploadExists($upload);
	}

	public function testFindOtherShare(): void {
		$upload = $this->createUpload(0);

		$this->assertNull($this->service->find(self::USER, 'share-token', $upload->token));
		$this->assertUploadExists($upload);
	}

	public function testFindExpired(): void {
		$upload = $this->createUpload(ResumableUploadService::LIFETIME);

		$this->assertNull($this->service->find(self::USER, null, $upload->token));
		$this->assertUploadDeleted($upload);
	}

	public function testDelete(): void {
		$upload = $this->createUpload(0);

		$this->service->delete($upload);
		$this->assertUploadDeleted($upload);
	}

	public function testDeleteWithoutData(): void {
		$upload = $this->createUpload(0);
		[$storage, $internalPath] = $this->getPartStorage($upload->partPath);
		$storage->unlink($internalPath);

		$this->service->delete($upload);
		$this->assertUploadDeleted($upload);
	}

	public function testDeleteWithoutStorage(): void {
		$upload = $this->createUpload(0);
		$partPath = $upload->partPath;
		$upload->partPath = '/missing-user/files/test.part';
		$this->service->update($upload);

		$this->service->delete($upload);
		$this->assertNull($this->mapper->findByToken(self::USER, null, $upload->token));

		[$storage, $internalPath] = $this->getPartStorage($partPath);
		$storage->unlink($internalPath);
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
