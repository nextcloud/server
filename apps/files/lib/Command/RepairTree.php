<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Command;

use OCP\Console\Attribute\AsCommand;
use OCP\Console\Attribute\Option;
use OCP\Console\ExitCode;
use OCP\Console\IOutput;
use OCP\Console\Verbosity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;

#[AsCommand(
	name: 'files:repair-tree',
	description: 'Try and repair malformed filesystem tree structures (may be necessary to run multiple times for nested malformations)',
)]
class RepairTree {
	public const int CHUNK_SIZE = 200;

	/** @var array<int, ?IStorage> */
	private array $storages = [];

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IUserMountCache $userMountCache,
		private readonly ISetupManager $setupManager,
		private readonly IMountManager $mountManager,
	) {
	}

	public function __invoke(
		IOutput $output,
		#[Option]
		bool $dryRun = false,
		#[Option(name: 'storage-id', description: 'If set, only repair files within the given storage numeric ID', shortcut: 's')]
		?string $storageId = null,
		#[Option(description: 'If set, only repair files within the given path', shortcut: 'p')]
		?string $path = null,
	): ExitCode {
		$rows = $this->findBrokenTreeBits($storageId, $path);
		$fix = !$dryRun;

		$output->writeln('Found ' . count($rows) . ' file entries with an invalid path');

		if ($fix) {
			$this->connection->beginTransaction();
		}

		$query = $this->connection->getQueryBuilder();
		$query->update('filecache')
			->set('path', $query->createParameter('path'))
			->set('path_hash', $query->func()->md5($query->createParameter('path')))
			->set('storage', $query->createParameter('storage'))
			->where($query->expr()->eq('fileid', $query->createParameter('fileid')));

		foreach ($rows as $row) {
			$output->writeln("Path of file {$row['fileid']} is {$row['path']} but should be {$row['parent_path']}/{$row['name']} based on its parent", Verbosity::Verbose);

			if ($fix) {
				$fileId = $this->getFileId((int)$row['parent_storage'], $row['parent_path'] . '/' . $row['name']);
				if ($fileId > 0) {
					$output->writeln("Cache entry has already be recreated with id $fileId, deleting instead");
					$this->deleteById((int)$row['fileid']);
				} else {
					$query->setParameters([
						'fileid' => $row['fileid'],
						'path' => $row['parent_path'] . '/' . $row['name'],
						'storage' => $row['parent_storage'],
					]);
					$query->executeStatement();
				}
			}
		}

		if ($fix) {
			$this->connection->commit();
		}

		$this->repairOrphans($output, $fix, $storageId, $path);

		return ExitCode::Success;
	}

	/**
	 * Entries whose parent does not exist are listed in no folder and are not removed with their folder.
	 * Delete them when their file is gone, or attach them to the folder of their path.
	 */
	private function repairOrphans(IOutput $output, bool $fix, ?string $storageId, ?string $path): void {
		$rows = $this->findOrphans($storageId, $path);

		$output->writeln('Found ' . count($rows) . ' file entries without a valid parent');

		foreach ($rows as $row) {
			$fileId = (int)$row['fileid'];
			$storage = $this->getStorage((int)$row['storage']);
			if ($storage === null) {
				$output->writeln("Storage {$row['storage']} of file $fileId is not available, skipping {$row['path']}");
				continue;
			}

			if (!$storage->file_exists($row['path'])) {
				$output->writeln("File $fileId at {$row['path']} does not exist on its storage, deleting it", Verbosity::Verbose);
				if ($fix) {
					$this->deleteById($fileId);
				}
				continue;
			}

			$parentPath = dirname($row['path']);
			$parentId = $this->getFileId((int)$row['storage'], $parentPath === '.' ? '' : $parentPath);
			if (!$parentId) {
				$output->writeln("Parent folder of file $fileId at {$row['path']} is not in the cache, run files:scan on it");
				continue;
			}

			$output->writeln("Parent of file $fileId at {$row['path']} is {$row['parent']} but should be $parentId", Verbosity::Verbose);
			if ($fix) {
				$query = $this->connection->getQueryBuilder();
				$query->update('filecache')
					->set('parent', $query->createNamedParameter((int)$parentId, IQueryBuilder::PARAM_INT))
					->where($query->expr()->eq('fileid', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
				$query->executeStatement();
			}
		}
	}

	private function getStorage(int $numericId): ?IStorage {
		if (!array_key_exists($numericId, $this->storages)) {
			$mounts = $this->mountManager->findByNumericId($numericId);
			if ($mounts === []) {
				foreach ($this->userMountCache->getMountsForStorageId($numericId) as $cachedMount) {
					$this->setupManager->setupForUser($cachedMount->getUser());
				}
				$mounts = $this->mountManager->findByNumericId($numericId);
			}
			$this->storages[$numericId] = $mounts === [] ? null : $mounts[0]->getStorage();
		}
		return $this->storages[$numericId];
	}

	private function getFileId(int $storage, string $path) {
		$query = $this->connection->getQueryBuilder();
		$query->select('fileid')
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter($storage)))
			->andWhere($query->expr()->eq('path_hash', $query->createNamedParameter(md5($path))));
		return $query->executeQuery()->fetchOne();
	}

	private function deleteById(int $fileId): void {
		$query = $this->connection->getQueryBuilder();
		$query->delete('filecache')
			->where($query->expr()->eq('fileid', $query->createNamedParameter($fileId)));
		$query->executeStatement();
	}

	private function findOrphans(?string $storageId, ?string $path): array {
		$query = $this->connection->getQueryBuilder();

		$query->select('f.fileid', 'f.storage', 'f.path', 'f.parent')
			->from('filecache', 'f')
			->leftJoin('f', 'filecache', 'p', $query->expr()->eq('f.parent', 'p.fileid'))
			->where($query->expr()->isNull('p.fileid'))
			->andWhere($query->expr()->neq('f.path_hash', $query->createNamedParameter(md5(''))));

		if ($storageId !== null) {
			$query->andWhere($query->expr()->eq('f.storage', $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)));
		}

		if ($path !== null) {
			$query->andWhere($query->expr()->like('f.path', $query->createNamedParameter($path . '%')));
		}

		return $query->executeQuery()->fetchAllAssociative();
	}

	private function findBrokenTreeBits(?string $storageId, ?string $path): array {
		$query = $this->connection->getQueryBuilder();

		$query->select('f.fileid', 'f.path', 'f.parent', 'f.name')
			->selectAlias('p.path', 'parent_path')
			->selectAlias('p.storage', 'parent_storage')
			->from('filecache', 'f')
			->innerJoin('f', 'filecache', 'p', $query->expr()->eq('f.parent', 'p.fileid'))
			->where($query->expr()->orX(
				$query->expr()->andX(
					$query->expr()->neq('p.path_hash', $query->createNamedParameter(md5(''))),
					$query->expr()->neq('f.path', $query->func()->concat('p.path', $query->func()->concat($query->createNamedParameter('/'), 'f.name')))
				),
				$query->expr()->andX(
					$query->expr()->eq('p.path_hash', $query->createNamedParameter(md5(''))),
					$query->expr()->neq('f.path', 'f.name')
				),
				$query->expr()->neq('f.storage', 'p.storage')
			));

		if ($storageId !== null) {
			$query->andWhere($query->expr()->eq('f.storage', $query->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)));
		}

		if ($path !== null) {
			$query->andWhere($query->expr()->like('f.path', $query->createNamedParameter($path . '%')));
		}

		return $query->executeQuery()->fetchAllAssociative();
	}
}
