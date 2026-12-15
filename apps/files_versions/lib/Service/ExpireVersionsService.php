<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Service;

use OC\User\NoUserException;
use OCA\Files_Versions\Db\VersionEntity;
use OCA\Files_Versions\Db\VersionsMapper;
use OCA\Files_Versions\Events\VersionDeletionTrigger;
use OCA\Files_Versions\Expiration;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageInvalidException;
use OCP\Files\StorageNotAvailableException;
use OCP\IUserManager;
use OCP\User\Exceptions\UserNotFoundException;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * Deletes the versions that are past the retention period, or that use too much of the quota of a user
 *
 * @psalm-import-type VersionInfo from VersionsService
 * @psalm-suppress ClassMustBeFinal For unit tests
 */
class ExpireVersionsService {
	public const int DEFAULTMAXSIZE = 50; // unit: percentage; 50% of available disk space/quota

	private const array MAX_VERSIONS_PER_INTERVAL = [
		//first 10sec, one version every 2sec
		1 => ['intervalEndsAfter' => 10,      'step' => 2],
		//next minute, one version every 10sec
		2 => ['intervalEndsAfter' => 60,      'step' => 10],
		//next hour, one version every minute
		3 => ['intervalEndsAfter' => 3600,    'step' => 60],
		//next 24h, one version every hour
		4 => ['intervalEndsAfter' => 86400,   'step' => 3600],
		//next 30days, one version per day
		5 => ['intervalEndsAfter' => 2592000, 'step' => 86400],
		//until the end one version per week
		6 => ['intervalEndsAfter' => -1,      'step' => 604800],
	];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
		private readonly ISetupManager $setupManager,
		private readonly VersionsService $versionsService,
		private readonly VersionsMapper $versionsMapper,
		private readonly Expiration $expiration,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Add two file sizes, which are floats when they don't fit in an int
	 */
	private function addSize(int|float $size, int|float $add): int|float {
		return Util::numericToNumber((float)$size + (float)$add);
	}

	/**
	 * get current size of all versions from a given user
	 *
	 * @param string $user user who owns the versions
	 */
	private function getVersionsSize(string $user): int|float {
		try {
			return $this->rootFolder->get('/' . $user . '/files_versions')->getSize();
		} catch (NotFoundException) {
			return 0;
		}
	}

	/**
	 * Remove the named versions, and the versions that might be named, from a list of versions of files of a user
	 *
	 * @param array<string, VersionInfo> $versions
	 * @return array{0: array<string, VersionInfo>, 1: array<string, VersionEntity>, 2: array<string, true>} the remaining versions, their database entries by version path, and the paths of the deleted files among them
	 */
	private function withoutNamedVersions(string $uid, array $versions): array {
		$userFolder = $this->rootFolder->getUserFolder($uid);
		$entitiesByFile = [];
		$entities = [];
		$deletedFiles = [];
		foreach ($versions as $key => $version) {
			$path = $version['path'];
			if (!array_key_exists($path, $entitiesByFile)) {
				$entitiesByFile[$path] = [];
				try {
					foreach ($this->versionsMapper->findAllVersionsForFileId($userFolder->get($path)->getId()) as $entity) {
						$entitiesByFile[$path][$entity->getTimestamp()] = $entity;
					}
				} catch (NotFoundException) {
					// the versions of a deleted file can't be named
					$deletedFiles[$path] = true;
				} catch (StorageNotAvailableException|StorageInvalidException) {
					// the versions might be named, keep them until the storage is back
					$entitiesByFile[$path] = null;
				}
			}
			if ($entitiesByFile[$path] === null) {
				unset($versions[$key]);
				continue;
			}

			$entity = $entitiesByFile[$path][(int)$version['version']] ?? null;
			if ($entity === null) {
				continue;
			}
			$label = $entity->getMetadataValue('label');
			if ($label !== null && $label !== '') {
				unset($versions[$key]);
				continue;
			}
			$entities[$path . '.v' . $version['version']] = $entity;
		}
		return [$versions, $entities, $deletedFiles];
	}

	/**
	 * Delete an expired version with its database entry
	 */
	private function deleteExpiredVersion(string $uid, string $versionPath, ?VersionEntity $versionEntity, VersionDeletionTrigger $trigger): void {
		try {
			$this->versionsService->deleteVersion($uid, $versionPath, $trigger);
		} catch (NotPermittedException $notPermittedException) {
			$this->logger->error('Missing permissions to delete version for user {uid}: {path}', ['uid' => $uid, 'path' => $versionPath, 'app' => 'files_versions', 'exception' => $notPermittedException]);
			return;
		}
		if ($versionEntity instanceof VersionEntity) {
			$this->versionsMapper->delete($versionEntity);
		}
	}

	/**
	 * Expire the versions older than the maximum retention time, and the versions of deleted files
	 */
	public function expireOlderThanMaxForUser(string $uid): void {
		$threshold = $this->expiration->getMaxAgeAsTimestamp();
		if ($threshold === false || $threshold === 0) {
			return;
		}

		[$versions, $versionEntities, $deletedFiles] = $this->withoutNamedVersions($uid, $this->versionsService->getAllVersions($uid));
		$versions = array_filter($versions, fn (array $version): bool => (int)$version['version'] < $threshold || isset($deletedFiles[$version['path']]));

		$propagator = $this->versionsService->getUserStoragePropagator($uid);
		$propagator?->beginBatch();
		try {
			foreach (array_keys($versions) as $versionPath) {
				$this->deleteExpiredVersion($uid, $versionPath, $versionEntities[$versionPath] ?? null, VersionDeletionTrigger::Retention);
			}
		} finally {
			$propagator?->commitBatch();
		}
	}

	/**
	 * get list of files we want to expire
	 *
	 * @param array<string, VersionInfo> $versions list of versions
	 * @param bool $quotaExceeded is versions storage limit reached
	 * @return array{0: array<string, string>, 1: int|float} the paths of the versions to delete by key, and their size
	 */
	protected function getExpireList(int $time, array $versions, bool $quotaExceeded = false): array {

		if ($this->expiration->shouldAutoExpire()) {
			// Exclude versions that are newer than the minimum age from the auto expiration logic.
			$minAge = $this->expiration->getMinAgeAsTimestamp();
			if ($minAge !== false) {
				$versionsToAutoExpire = array_filter($versions, fn (array $version): bool => (int)$version['version'] < $minAge);
			} else {
				$versionsToAutoExpire = $versions;
			}

			[$toDelete, $size] = $this->getAutoExpireList($time, $versionsToAutoExpire);
		} else {
			$size = 0;
			$toDelete = [];  // versions we want to delete
		}

		foreach ($versions as $key => $version) {
			if (!is_numeric($version['version'])) {
				$this->logger->error('Found a non-numeric timestamp version', ['app' => 'files_versions', 'version' => $version]);
				continue;
			}
			if ($this->expiration->isExpired((int)($version['version']), $quotaExceeded) && !isset($toDelete[$key])) {
				$size = $this->addSize($size, $version['size']);
				$toDelete[$key] = $version['path'] . '.v' . $version['version'];
			}
		}

		return [$toDelete, $size];
	}

	/**
	 * get list of files we want to expire
	 *
	 * @param array<string, VersionInfo> $versions list of versions, newest first
	 * @return array{0: array<string, string>, 1: int|float} the paths of the versions to delete by key, and their size
	 */
	protected function getAutoExpireList(int $time, array $versions): array {
		$size = 0;
		$toDelete = [];  // versions we want to delete

		$interval = 1;
		$step = self::MAX_VERSIONS_PER_INTERVAL[$interval]['step'];
		$nextInterval = $time - self::MAX_VERSIONS_PER_INTERVAL[$interval]['intervalEndsAfter'];

		$firstKey = array_key_first($versions);
		if ($firstKey === null) {
			return [$toDelete, $size];
		}

		$prevTimestamp = (int)$versions[$firstKey]['version'];
		$nextVersion = $prevTimestamp - $step;
		unset($versions[$firstKey]);

		foreach ($versions as $key => $version) {
			$newInterval = true;
			while ($newInterval) {
				if ($nextInterval === -1 || $prevTimestamp > $nextInterval) {
					if ((int)$version['version'] > $nextVersion) {
						//distance between two version too small, mark to delete
						$toDelete[$key] = $version['path'] . '.v' . $version['version'];
						$size = $this->addSize($size, $version['size']);
						$this->logger->info('Mark to expire ' . $version['path'] . ' next version should be ' . $nextVersion . ' or smaller. (prevTimestamp: ' . $prevTimestamp . '; step: ' . $step, ['app' => 'files_versions']);
					} else {
						$prevTimestamp = (int)$version['version'];
						$nextVersion = $prevTimestamp - $step;
					}
					$newInterval = false; // version checked so we can move to the next one
				} else { // time to move on to the next interval
					$interval++;
					if ($interval > count(self::MAX_VERSIONS_PER_INTERVAL)) {
						/* Should never happen, as last interval has -1 as nextInterval */
						throw new \Exception('MAX_VERSIONS_PER_INTERVAL is malformed or there is a logic issue');
					}
					$step = self::MAX_VERSIONS_PER_INTERVAL[$interval]['step'];
					$nextVersion = $prevTimestamp - $step;
					if (self::MAX_VERSIONS_PER_INTERVAL[$interval]['intervalEndsAfter'] === -1) {
						$nextInterval = -1;
					} else {
						$nextInterval = $time - self::MAX_VERSIONS_PER_INTERVAL[$interval]['intervalEndsAfter'];
					}
					$newInterval = true; // we changed the interval -> check same version with new interval
				}
			}
		}

		return [$toDelete, $size];
	}

	/**
	 * Expire versions which exceed the quota.
	 *
	 * This will setup the filesystem for the given user but will not
	 * tear it down afterwards.
	 *
	 * @param string $filename path to file to expire
	 * @param string $uid user for which to expire the version
	 * @return false|int|float the new size of the version history, false if the versions were not expired
	 * @throws UserNotFoundException
	 */
	public function expire(string $filename, string $uid): false|int|float {

		if ($this->expiration->isEnabled()) {
			// get available disk space for user
			$user = $this->userManager->get($uid);
			if (is_null($user)) {
				$this->logger->error('Backends provided no user object for ' . $uid, ['app' => 'files_versions']);
				throw new NoUserException('Backends provided no user object for ' . $uid);
			}

			$this->setupManager->setupForUser($user);

			try {
				if (!$this->rootFolder->getUserFolder($uid)->nodeExists($filename)) {
					return false;
				}
			} catch (StorageNotAvailableException) {
				// if we can't check that the file hasn't been deleted we can only assume that it hasn't
				// note that this `StorageNotAvailableException` is about the file the versions originate from,
				// not the storage that the versions are stored on
			}

			if (empty($filename)) {
				// file maybe renamed or deleted
				return false;
			}
			$softQuota = true;
			$quota = $user->getQuota();
			if ($quota === 'none') {
				$quota = (float)$this->rootFolder->getUserFolder($uid)->getFreeSpace();
				$softQuota = false;
			} else {
				$quota = (float)Util::computerFileSize($quota);
			}

			// make sure that we have the current size of the version history
			$versionsSize = (float)$this->getVersionsSize($uid);

			// calculate available space for version history
			// subtract size of files and current versions size from quota
			if ($quota >= 0) {
				if ($softQuota) {
					$userFolder = $this->rootFolder->getUserFolder($uid);
					$free = $quota - (float)$userFolder->getSize(false); // remaining free space for user
					if ($free > 0) {
						$availableSpace = ($free * (float)self::DEFAULTMAXSIZE / 100.0) - $versionsSize; // how much space can be used for versions
					} else {
						$availableSpace = $free - $versionsSize;
					}
				} else {
					$availableSpace = $quota;
				}
			} else {
				$availableSpace = (float)PHP_INT_MAX;
			}

			// named versions are never expired
			[$allVersions, $versionEntities] = $this->withoutNamedVersions($uid, $this->versionsService->getVersions($uid, $filename));

			$time = time();
			[$toDelete, $sizeOfDeletedVersions] = $this->getExpireList($time, $allVersions, $availableSpace <= 0);

			// if still not enough free space we rearrange the versions from all files
			if ($availableSpace + (float)$sizeOfDeletedVersions <= 0) {
				[$allVersions, $versionEntities] = $this->withoutNamedVersions($uid, $this->versionsService->getAllVersions($uid));
				$versionsByFile = [];
				foreach ($allVersions as $key => $version) {
					$versionsByFile[$version['path']][$key] = $version;
				}

				$toDelete = [];
				$sizeOfDeletedVersions = 0;
				foreach ($versionsByFile as $versions) {
					[$toDeleteNew, $size] = $this->getExpireList($time, $versions, true);
					$toDelete = array_merge($toDelete, $toDeleteNew);
					$sizeOfDeletedVersions = $this->addSize($sizeOfDeletedVersions, $size);
				}
			}
			$availableSpace += (float)$sizeOfDeletedVersions;
			$versionsSize -= (float)$sizeOfDeletedVersions;

			$propagator = $this->versionsService->getUserStoragePropagator($uid);
			$propagator?->beginBatch();
			try {
				foreach ($toDelete as $key => $path) {
					$this->deleteExpiredVersion($uid, $path, $versionEntities[$path] ?? null, VersionDeletionTrigger::Quota);
					unset($allVersions[$key]); // update array with the versions we keep
					$this->logger->info('Expire: ' . $path, ['app' => 'files_versions']);
				}

				// Check if enough space is available after versions are rearranged.
				// If not we delete the oldest versions until we meet the size limit for versions,
				// but always keep the two latest versions
				$oldestVersions = array_reverse(array_slice($allVersions, 2, null, true), true);
				foreach ($oldestVersions as $version) {
					if ($availableSpace >= 0) {
						break;
					}
					$versionPath = $version['path'] . '.v' . $version['version'];
					$this->deleteExpiredVersion($uid, $versionPath, $versionEntities[$versionPath] ?? null, VersionDeletionTrigger::Quota);
					$this->logger->info('running out of space! Delete oldest version: ' . $versionPath, ['app' => 'files_versions']);
					$versionsSize -= (float)$version['size'];
					$availableSpace += (float)$version['size'];
				}
			} finally {
				$propagator?->commitBatch();
			}

			return Util::numericToNumber($versionsSize); // finally return the new size of the version history
		}

		return false;
	}
}
