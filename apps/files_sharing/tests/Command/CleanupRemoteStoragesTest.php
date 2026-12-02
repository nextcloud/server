<?php

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud GmbH.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\Tests\Command;

use OC\Files\Cache\Storage as StorageCache;
use OCA\Files_Sharing\BackgroundJob\CleanupReSharesJob;
use OCA\Files_Sharing\Command\CleanupRemoteStorages;
use OCA\Files_Sharing\External\ExternalShare;
use OCA\Files_Sharing\External\ExternalShareMapper;
use OCP\BackgroundJob\IJobList;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Test\TestCase;

#[Group(name: 'DB')]
class CleanupRemoteStoragesTest extends TestCase {

	protected IDBConnection $connection;
	protected ExternalShareMapper $mapper;
	protected CleanupRemoteStorages $command;
	private ICloudIdManager&MockObject $cloudIdManager;
	private IJobList&MockObject $jobList;
	/** @var list<ExternalShare> */
	private array $sharesWithoutToken = [];

	private $storages = [
		['id' => 'shared::7b4a322b22f9d0047c38d77d471ce3cf', 'refresh_token' => 'f2c69dad1dc0649f26976fd210fc62e1', 'remote' => 'https://hostname.tld/owncloud1', 'user' => 'user1'],
		['id' => 'shared::efe3b456112c3780da6155d3a9b9141c', 'refresh_token' => 'f2c69dad1dc0649f26976fd210fc62e2', 'remote' => 'https://hostname.tld/owncloud2', 'user' => 'user2'],
		['notExistingId' => 'shared::33323d9f4ca416a9e3525b435354bc6f', 'refresh_token' => 'f2c69dad1dc0649f26976fd210fc62e3', 'remote' => 'https://hostname.tld/owncloud3', 'user' => 'user3'],
		['id' => 'shared::7fe41a07d3f517a923f4b2b599e72cbb', 'files_count' => 2],
		['id' => 'shared::de4aeb2f378d222b6d2c5fd8f4e42f8e', 'refresh_token' => 'f2c69dad1dc0649f26976fd210fc62e5', 'remote' => 'https://hostname.tld/owncloud5', 'user' => 'user5'],
		['id' => 'shared::af712293ab5eb9e6a1745a13818b99fe', 'files_count' => 3],
		['notExistingId' => 'shared::c34568c143cdac7d2f06e0800b5280f9', 'refresh_token' => 'f2c69dad1dc0649f26976fd210fc62e7', 'remote' => 'https://hostname.tld/owncloud7', 'user' => 'user7'],
	];

	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);
		$this->mapper = Server::get(ExternalShareMapper::class);

		$storageQuery = Server::get(IDBConnection::class)->getQueryBuilder();
		$storageQuery->insert('storages')
			->setValue('id', $storageQuery->createParameter('id'));

		$filesQuery = Server::get(IDBConnection::class)->getQueryBuilder();
		$filesQuery->insert('filecache')
			->setValue('storage', $filesQuery->createParameter('storage'))
			->setValue('path', $filesQuery->createParameter('path'))
			->setValue('path_hash', $filesQuery->createParameter('path_hash'));

		foreach ($this->storages as &$storage) {
			if (isset($storage['id'])) {
				$storageQuery->setParameter('id', $storage['id']);
				$storageQuery->executeStatement();
				$storage['numeric_id'] = $storageQuery->getLastInsertId();
			}

			if (isset($storage['refresh_token'])) {
				$externalShare = new ExternalShare();
				$externalShare->generateId();
				$externalShare->setRefreshToken($storage['refresh_token']);
				$externalShare->setRemote($storage['remote']);
				$externalShare->setName('irrelevant');
				$externalShare->setOwner('irrelevant');
				$externalShare->setUser($storage['user']);
				$externalShare->setMountpoint('irrelevant');
				$this->mapper->insert($externalShare);
			}

			if (isset($storage['files_count'])) {
				for ($i = 0; $i < $storage['files_count']; $i++) {
					$filesQuery->setParameter('storage', $storage['numeric_id']);
					$filesQuery->setParameter('path', 'file' . $i);
					$filesQuery->setParameter('path_hash', md5('file' . $i));
					$filesQuery->executeStatement();
				}
			}
		}

		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->cloudIdManager
			->expects($this->any())
			->method('getCloudId')
			->willReturnCallback(function (string $user, string $remote) {
				$cloudIdMock = $this->createMock(ICloudId::class);

				// The remotes are already sanitized in the original data, so
				// they can be directly returned.
				$cloudIdMock
					->expects($this->any())
					->method('getRemote')
					->willReturn($remote);

				return $cloudIdMock;
			});
		$this->jobList = $this->createMock(IJobList::class);

		$this->command = new CleanupRemoteStorages($this->connection, $this->cloudIdManager, $this->jobList);
	}

	protected function tearDown(): void {
		foreach ($this->sharesWithoutToken as $share) {
			$this->mapper->delete($share);
		}

		$storageQuery = Server::get(IDBConnection::class)->getQueryBuilder();
		$storageQuery->delete('storages')
			->where($storageQuery->expr()->eq('id', $storageQuery->createParameter('id')));

		$shareExternalQuery = Server::get(IDBConnection::class)->getQueryBuilder();
		$shareExternalQuery->delete('share_external')
			->where($shareExternalQuery->expr()->eq('refresh_token', $shareExternalQuery->createParameter('refresh_token')))
			->andWhere($shareExternalQuery->expr()->eq('remote', $shareExternalQuery->createParameter('remote')));

		foreach ($this->storages as $storage) {
			if (isset($storage['files_count'])) {
				StorageCache::removeFileCacheEntries($storage['numeric_id']);
			}

			if (isset($storage['id'])) {
				$storageQuery->setParameter('id', $storage['id']);
				$storageQuery->executeStatement();
			}

			if (isset($storage['refresh_token'])) {
				$shareExternalQuery->setParameter('refresh_token', $storage['refresh_token']);
				$shareExternalQuery->setParameter('remote', $storage['remote']);
				$shareExternalQuery->executeStatement();
			}
		}

		parent::tearDown();
	}

	private function doesStorageExist($numericId) {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('*')
			->from('storages')
			->where($qb->expr()->eq('numeric_id', $qb->createNamedParameter($numericId)));

		$qResult = $qb->executeQuery();
		$result = $qResult->fetch();
		$qResult->closeCursor();
		if (!empty($result)) {
			return true;
		}

		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('*')
			->from('filecache')
			->where($qb->expr()->eq('storage', $qb->createNamedParameter($numericId)));

		$qResult = $qb->executeQuery();
		$result = $qResult->fetch();
		$qResult->closeCursor();
		if (!empty($result)) {
			return true;
		}

		return false;
	}

	/**
	 * Test cleanup of orphaned storages
	 */
	public function testCleanup(): void {
		$input = $this->getMockBuilder(InputInterface::class)
			->disableOriginalConstructor()
			->getMock();
		$output = $this->getMockBuilder(OutputInterface::class)
			->disableOriginalConstructor()
			->getMock();

		// parent folder, `files`, ´test` and `welcome.txt` => 4 elements
		$outputCalls = [];
		$output
			->expects($this->any())
			->method('writeln')
			->willReturnCallback(function (string $text) use (&$outputCalls): void {
				$outputCalls[] = $text;
			});

		$this->command->execute($input, $output);

		$this->assertTrue($this->doesStorageExist($this->storages[0]['numeric_id']));
		$this->assertTrue($this->doesStorageExist($this->storages[1]['numeric_id']));
		$this->assertFalse($this->doesStorageExist($this->storages[3]['numeric_id']));
		$this->assertTrue($this->doesStorageExist($this->storages[4]['numeric_id']));
		$this->assertFalse($this->doesStorageExist($this->storages[5]['numeric_id']));

		$this->assertEquals([
			'5 remote storage(s) need(s) to be checked',
			'5 remote share(s) exist',
		], array_slice($outputCalls, 0, 2));
	}

	public function testCleanupKeepsStoragesWithQueuedReShareCleanup(): void {
		$this->jobList->method('has')
			->willReturnCallback(fn (string $job, array $argument): bool => $job === CleanupReSharesJob::class
				&& $argument === ['storage' => $this->storages[3]['numeric_id']]);

		$this->command->execute($this->createMock(InputInterface::class), $this->createMock(OutputInterface::class));

		$this->assertTrue($this->doesStorageExist($this->storages[3]['numeric_id']));
		$this->assertFalse($this->doesStorageExist($this->storages[5]['numeric_id']));
	}

	public function testCleanupWithRemoteShareWithoutToken(): void {
		$externalShare = new ExternalShare();
		$externalShare->generateId();
		$externalShare->setRemote('https://hostname.tld/owncloud8');
		$externalShare->setName('irrelevant');
		$externalShare->setOwner('irrelevant');
		$externalShare->setUser('user8');
		$externalShare->setMountpoint('irrelevant');
		$this->mapper->insert($externalShare);
		$this->sharesWithoutToken[] = $externalShare;

		$this->command->execute($this->createMock(InputInterface::class), $this->createMock(OutputInterface::class));

		$this->assertTrue($this->doesStorageExist($this->storages[0]['numeric_id']));
		$this->assertFalse($this->doesStorageExist($this->storages[3]['numeric_id']));
	}
}
