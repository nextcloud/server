<?php

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud GmbH.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\Command;

use OCA\Files_Sharing\BackgroundJob\CleanupReSharesJob;
use OCA\Files_Sharing\External\Storage;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Federation\ICloudIdManager;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cleanup 'shared::' storage entries that have no matching entries in the
 * shares_external table.
 */
class CleanupRemoteStorages extends Command {

	public function __construct(
		protected readonly IDBConnection $connection,
		private readonly ICloudIdManager $cloudIdManager,
		private readonly IJobList $jobList,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('sharing:cleanup-remote-storages')
			->setDescription('Cleanup shared storage entries that have no matching entry in the shares_external table')
			->addOption(
				'dry-run',
				null,
				InputOption::VALUE_NONE,
				'only show which storages would be deleted'
			);
	}

	#[\Override]
	public function execute(InputInterface $input, OutputInterface $output): int {
		$remoteStorages = $this->getRemoteStorages();

		$output->writeln(count($remoteStorages) . ' remote storage(s) need(s) to be checked');

		$remoteShareIds = $this->getRemoteShareIds();

		$output->writeln(count($remoteShareIds) . ' remote share(s) exist');

		foreach ($remoteShareIds as $id => $remoteShareId) {
			if (isset($remoteStorages[$remoteShareId])) {
				if ($input->getOption('dry-run') || $output->isVerbose()) {
					$output->writeln("<info>$remoteShareId belongs to remote share $id</info>");
				}

				unset($remoteStorages[$remoteShareId]);
			} else {
				$output->writeln("<comment>$remoteShareId for share $id has no matching storage, yet</comment>");
			}
		}

		foreach ($remoteStorages as $id => $numericId) {
			// The files of the storage are needed to find the shares that are left of its removed remote share
			if ($this->jobList->has(CleanupReSharesJob::class, ['storage' => (int)$numericId])) {
				$output->writeln("<comment>$id [$numericId] is kept until the shares of its removed remote share are deleted</comment>");
				unset($remoteStorages[$id]);
			}
		}

		if (empty($remoteStorages)) {
			$output->writeln('<info>no storages deleted</info>');
		} else {
			$dryRun = $input->getOption('dry-run');
			foreach ($remoteStorages as $id => $numericId) {
				if ($dryRun) {
					$output->writeln("<error>$id [$numericId] can be deleted</error>");
					$this->countFiles($numericId, $output);
				} else {
					$this->deleteStorage($id, $numericId, $output);
				}
			}
		}

		return Command::SUCCESS;
	}

	public function countFiles($numericId, OutputInterface $output): void {
		$queryBuilder = $this->connection->getQueryBuilder();
		$queryBuilder->select($queryBuilder->func()->count('fileid'))
			->from('filecache')
			->where($queryBuilder->expr()->eq(
				'storage',
				$queryBuilder->createNamedParameter($numericId, IQueryBuilder::PARAM_STR),
				IQueryBuilder::PARAM_STR)
			);
		$result = $queryBuilder->executeQuery();
		$count = $result->fetchOne();
		$result->closeCursor();
		$output->writeln("$count files can be deleted for storage $numericId");
	}

	public function deleteStorage($id, $numericId, OutputInterface $output): void {
		$queryBuilder = $this->connection->getQueryBuilder();
		$queryBuilder->delete('storages')
			->where($queryBuilder->expr()->eq(
				'id',
				$queryBuilder->createNamedParameter($id, IQueryBuilder::PARAM_STR),
				IQueryBuilder::PARAM_STR)
			);
		$output->write("deleting $id [$numericId] ... ");
		$count = $queryBuilder->executeStatement();
		$output->writeln("deleted $count storage");
		$this->deleteFiles($numericId, $output);
	}

	public function deleteFiles($numericId, OutputInterface $output): void {
		$queryBuilder = $this->connection->getQueryBuilder();
		$queryBuilder->delete('filecache')
			->where($queryBuilder->expr()->eq(
				'storage',
				$queryBuilder->createNamedParameter($numericId, IQueryBuilder::PARAM_STR),
				IQueryBuilder::PARAM_STR)
			);
		$output->write("deleting files for storage $numericId ... ");
		$count = $queryBuilder->executeStatement();
		$output->writeln("deleted $count files");
	}

	/**
	 * @return array<string, int>
	 * @throws \OCP\DB\Exception
	 */
	private function getRemoteStorages(): array {
		$queryBuilder = $this->connection->getQueryBuilder();
		$queryBuilder->select(['id', 'numeric_id'])
			->from('storages')
			->where($queryBuilder->expr()->like(
				'id',
				// match all 'shared::' + 32 characters storages
				$queryBuilder->createNamedParameter($this->connection->escapeLikeParameter('shared::') . str_repeat('_', 32)),
				IQueryBuilder::PARAM_STR)
			)
			->andWhere($queryBuilder->expr()->notLike(
				'id',
				// but not the ones starting with a '/', they are for normal shares
				$queryBuilder->createNamedParameter($this->connection->escapeLikeParameter('shared::/') . '%'),
				IQueryBuilder::PARAM_STR)
			)
			->orderBy('numeric_id');
		$result = $queryBuilder->executeQuery();

		$remoteStorages = [];

		while ($row = $result->fetchAssociative()) {
			$remoteStorages[$row['id']] = $row['numeric_id'];
		}
		$result->closeCursor();

		return $remoteStorages;
	}

	/**
	 * @return array<string, string>
	 */
	private function getRemoteShareIds(): array {
		$queryBuilder = $this->connection->getQueryBuilder();
		$queryBuilder->select(['id', 'refresh_token', 'owner', 'remote'])
			->from('share_external');
		$result = $queryBuilder->executeQuery();

		$remoteShareIds = [];

		while ($row = $result->fetchAssociative()) {
			$cloudId = $this->cloudIdManager->getCloudId($row['owner'], $row['remote']);
			$remoteShareIds[$row['id']] = Storage::getIdForShare((string)$row['refresh_token'], $cloudId);
		}
		$result->closeCursor();

		return $remoteShareIds;
	}
}
