<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Robin Appelman <robin@icewind.nl>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\FilesMetadata;

use OC\BackgroundJob\JobList;
use OC\Files\Storage\Temporary;
use OC\FilesMetadata\FilesMetadataManager;
use OC\FilesMetadata\Job\UpdateSingleMetadata;
use OC\FilesMetadata\Service\IndexRequestService;
use OC\FilesMetadata\Service\MetadataRequestService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\FilesMetadata\AMetadataEvent;
use OCP\FilesMetadata\Event\MetadataLiveEvent;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Traits\MountProviderTrait;
use Test\Traits\UserTrait;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class FilesMetadataManagerTest extends TestCase {
	use UserTrait;
	use MountProviderTrait;

	private IEventDispatcher $eventDispatcher;
	private JobList $jobList;
	private IAppConfig $appConfig;
	private LoggerInterface $logger;
	private MetadataRequestService $metadataRequestService;
	private IndexRequestService $indexRequestService;
	private FilesMetadataManager $manager;
	private IDBConnection $connection;
	private Folder $userFolder;
	private array $metadata = [];
	private bool $requestBackgroundJob = false;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->jobList = $this->createMock(JobList::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event): void {
			if ($event instanceof AMetadataEvent) {
				$name = $event->getNode()->getName();
				if (isset($this->metadata[$name])) {
					$meta = $event->getMetadata();
					foreach ($this->metadata[$name] as $key => $value) {
						$meta->setString($key, $value);
					}
				}
			}
			if ($this->requestBackgroundJob && $event instanceof MetadataLiveEvent) {
				$event->requestBackgroundJob();
			}
		});
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->connection = Server::get(IDBConnection::class);
		$this->metadataRequestService = new MetadataRequestService($this->connection, $this->logger);
		$this->indexRequestService = new IndexRequestService($this->connection, $this->logger);
		$this->manager = new FilesMetadataManager(
			$this->eventDispatcher,
			$this->jobList,
			$this->appConfig,
			$this->logger,
			$this->metadataRequestService,
			$this->indexRequestService,
			Server::get(IUserManager::class),
		);

		$this->createUser('metatest', '');
		$this->registerMount('metatest', new Temporary([]), '/metatest');

		$rootFolder = Server::get(IRootFolder::class);
		$this->userFolder = $rootFolder->getUserFolder('metatest');
	}

	public function testRefreshMetadata(): void {
		$this->metadata['test.txt'] = [
			'istest' => 'yes'
		];
		$file = $this->userFolder->newFile('test.txt', 'test');
		$stored = $this->manager->refreshMetadata($file);
		$this->assertEquals($file->getId(), $stored->getFileId());
		$this->assertEquals('yes', $stored->getString('istest'));

		$retrieved = $this->manager->getMetadata($file->getId());
		$this->assertEquals($file->getId(), $retrieved->getFileId());
		$this->assertEquals('yes', $retrieved->getString('istest'));
	}

	public function testRefreshMetadataQueuesJobForLocalOwner(): void {
		$userId = self::getUniqueID('metaowner');
		$file = $this->createFileWithOwner($userId, $userId);

		$this->jobList->expects($this->once())
			->method('add')
			->with(UpdateSingleMetadata::class, [$userId, $file->getId()]);

		$this->manager->refreshMetadata($file);
	}

	public function testRefreshMetadataSkipsJobForRemoteOwner(): void {
		$file = $this->createFileWithOwner(self::getUniqueID('metaowner'), 'alice@remote.example.com');

		$this->jobList->expects($this->never())->method('add');

		$this->manager->refreshMetadata($file);
	}

	/**
	 * Creates a file for a new user on a storage that reports $ownerId as its owner
	 */
	private function createFileWithOwner(string $userId, string $ownerId): File {
		$storage = new class([]) extends Temporary {
			public string $ownerId;

			#[\Override]
			public function getOwner(string $path): string|false {
				return $this->ownerId;
			}
		};
		$storage->ownerId = $ownerId;
		$this->createUser($userId, '');
		$this->registerMount($userId, $storage, '/' . $userId);

		$this->requestBackgroundJob = true;
		return Server::get(IRootFolder::class)->getUserFolder($userId)->newFile('test.txt', 'test');
	}

	public function testDropMetadataForFilesChunking(): void {
		$connection = $this->createMock(IDBConnection::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);

		$connection->method('getQueryBuilder')->willReturn($qb);
		$qb->method('expr')->willReturn($expr);
		$qb->method('delete')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('hintShardKey')->willReturnSelf();

		$fileIds = range(1, IQueryBuilder::MAX_IN_PARAMETERS * 2 + 1);
		$expectedChunks = array_chunk($fileIds, IQueryBuilder::MAX_IN_PARAMETERS);
		$boundChunks = [];

		$qb->expects($this->exactly(count($expectedChunks)))
			->method('createNamedParameter')
			->willReturnCallback(function (array $chunk, $type) use (&$boundChunks): string {
				$this->assertSame(IQueryBuilder::PARAM_INT_ARRAY, $type);
				$boundChunks[] = $chunk;
				return ':param';
			});

		$qb->expects($this->exactly(count($expectedChunks)))
			->method('executeStatement')
			->willReturn(1);

		$service = new MetadataRequestService($connection, $this->logger);
		$service->dropMetadataForFiles(123, $fileIds);

		$this->assertSame($expectedChunks, $boundChunks);
	}

	public function testGetMetadataFromFileIdsChunking(): void {
		$connection = $this->createMock(IDBConnection::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$result = $this->createMock(IResult::class);

		$connection->method('getQueryBuilder')->willReturn($qb);
		$qb->method('expr')->willReturn($expr);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('runAcrossAllShards')->willReturnSelf();
		$qb->method('executeQuery')->willReturn($result);
		$result->method('fetchAssociative')->willReturn(false);

		$fileIds = range(1, IQueryBuilder::MAX_IN_PARAMETERS * 2 + 1);
		$expectedChunks = array_chunk($fileIds, IQueryBuilder::MAX_IN_PARAMETERS);
		$boundChunks = [];

		$qb->expects($this->exactly(count($expectedChunks)))
			->method('createNamedParameter')
			->willReturnCallback(function (array $chunk, $type) use (&$boundChunks): string {
				$this->assertSame(IQueryBuilder::PARAM_INT_ARRAY, $type);
				$boundChunks[] = $chunk;
				return ':param';
			});

		$service = new MetadataRequestService($connection, $this->logger);
		$service->getMetadataFromFileIds($fileIds);

		$this->assertSame($expectedChunks, $boundChunks);
	}

	public function testGetMetadataFromFileIdsMergesResultsAcrossChunks(): void {
		$connection = $this->createMock(IDBConnection::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$result = $this->createMock(IResult::class);

		$connection->method('getQueryBuilder')->willReturn($qb);
		$qb->method('expr')->willReturn($expr);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('runAcrossAllShards')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturn(':param');
		$qb->method('executeQuery')->willReturn($result);

		$fileIds = range(1, IQueryBuilder::MAX_IN_PARAMETERS + 2);
		$firstId = $fileIds[0];
		$lastId = end($fileIds);
		$row = static fn (int $fileId): array => [
			'file_id' => (string)$fileId,
			'json' => '{}',
			'sync_token' => 'token',
		];

		// one row then end-of-result per chunk, so both chunks contribute
		$fetches = [$row($firstId), false, $row($lastId), false];
		$result->method('fetchAssociative')
			->willReturnCallback(function () use (&$fetches) {
				return array_shift($fetches);
			});

		$service = new MetadataRequestService($connection, $this->logger);
		$metadata = $service->getMetadataFromFileIds($fileIds);

		$this->assertSame([$firstId, $lastId], array_keys($metadata));
	}
}
