<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\External;

use OC\Files\Cache\Storage as StorageCache;
use OC\Files\Filesystem;
use OC\Share20\Exception\ProviderException;
use OCA\FederatedFileSharing\Events\FederatedShareAddedEvent;
use OCA\Files_Sharing\BackgroundJob\CleanupReSharesJob;
use OCA\Files_Sharing\BackgroundJob\ExternalShareScanJob;
use OCA\Files_Sharing\Helper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudIdManager;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager;
use OCP\OCS\IDiscoveryService;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;

class Manager {
	public function __construct(
		private readonly IDBConnection $connection,
		private readonly \OC\Files\Mount\Manager $mountManager,
		private readonly IClientService $clientService,
		private readonly IManager $notificationManager,
		private readonly IDiscoveryService $discoveryService,
		private readonly ICloudFederationProviderManager $cloudFederationProviderManager,
		private readonly ICloudFederationFactory $cloudFederationFactory,
		private readonly IGroupManager $groupManager,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly LoggerInterface $logger,
		private readonly IRootFolder $rootFolder,
		private readonly ISetupManager $setupManager,
		private readonly ExternalShareMapper $externalShareMapper,
		private readonly IJobList $jobList,
		private readonly ICloudIdManager $cloudIdManager,
		private readonly IShareManager $shareManager,
		private readonly IProviderFactory $shareProviderFactory,
	) {
	}

	/**
	 * Add new server-to-server share.
	 *
	 * @throws Exception
	 * @throws NotPermittedException
	 * @throws UserNotFoundException
	 */
	public function addShare(ExternalShare $externalShare, IUser|IGroup $shareWith): void {
		// To avoid conflicts with the mount point generation later,
		// we only use a temporary mount point name here. The real
		// mount point name will be generated when accepting the share,
		// using the original share item name.
		$tmpMountPointName = '{{TemporaryMountPointName#' . $externalShare->getName() . '}}';
		$externalShare->setMountpoint($tmpMountPointName);
		$externalShare->setShareWith($shareWith);

		$i = 1;
		while (true) {
			try {
				$this->externalShareMapper->insert($externalShare);
				break;
			} catch (Exception $e) {
				if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					$externalShare->setMountpoint($tmpMountPointName . '-' . $i);
					$i++;
				} else {
					throw $e;
				}
			}
		}
	}

	public function getShare(string $id, IUser $user): ExternalShare|false {
		try {
			$externalShare = $this->externalShareMapper->getById($id);
		} catch (DoesNotExistException $e) {
			return false;
		}

		// check if the user is allowed to access it
		if ($this->canAccessShare($externalShare, $user)) {
			return $externalShare;
		}

		return false;
	}

	private function canAccessShare(ExternalShare $share, IUser $user): bool {
		$isValid = $share->getShareType() === null;
		if ($isValid) {
			// Invalid share type
			return false;
		}

		// If the share is a user share, check if the user is the recipient
		if ($share->getShareType() === IShare::TYPE_USER && $share->getUser() === $user->getUID()) {
			return true;
		}

		// If the share is a group share, check if the user is in the group
		if ($share->getShareType() === IShare::TYPE_GROUP) {
			$parentId = $share->getParent();
			if ($parentId !== '-1') {
				// we just retrieved a sub-share, switch to the parent entry for verification
				$groupShare = $this->externalShareMapper->getById($parentId);
			} else {
				$groupShare = $share;
			}

			if ($this->groupManager->get($groupShare->getUser())->inGroup($user)) {
				return true;
			}
		}

		return false;
	}

	public function getShareByToken(string $token): ExternalShare|false {
		try {
			return $this->externalShareMapper->getShareByToken($token);
		} catch (DoesNotExistException) {
			return false;
		}
	}

	/**
	 * @throws Exception
	 */
	private function updateSubShare(ExternalShare $externalShare, IUser $user, ?string $mountPoint, int $accepted): ExternalShare {
		$parentId = $externalShare->getParent();
		if ($parentId !== '-1') {
			// this is the sub-share
			$subShare = $externalShare;
		} else {
			try {
				$subShare = $this->externalShareMapper->getUserShare($externalShare, $user);
			} catch (DoesNotExistException) {
				$subShare = new ExternalShare();
				$subShare->generateId();
				$subShare->setRemote($externalShare->getRemote());
				$subShare->setPassword($externalShare->getPassword());
				$subShare->setAccessToken($externalShare->getAccessToken());
				$subShare->setName($externalShare->getName());
				$subShare->setOwner($externalShare->getOwner());
				$subShare->setUser($user->getUID());
				$subShare->setMountpoint($mountPoint ?? $externalShare->getMountpoint());
				$subShare->setAccepted($accepted);
				$subShare->setRemoteId($externalShare->getRemoteId());
				$subShare->setParent((string)$externalShare->getId());
				$subShare->setShareType($externalShare->getShareType());
				$subShare->setRefreshToken($externalShare->getRefreshToken());
				$this->externalShareMapper->insert($subShare);
			}
		}

		if ($subShare->getAccepted() !== $accepted) {
			$subShare->setAccepted($accepted);
			if ($mountPoint !== null) {
				$subShare->setMountpoint($mountPoint);
			}
			$this->externalShareMapper->update($subShare);
		}

		return $subShare;
	}

	/**
	 * Accept server-to-server share.
	 *
	 * @return bool True if the share could be accepted, false otherwise
	 */
	public function acceptShare(ExternalShare $externalShare, IUser $user): bool {
		$result = false;
		$this->setupManager->setupForUser($user);
		$folder = $this->rootFolder->getUserFolder($user->getUID());

		$shareFolderPath = Helper::getShareFolder(null, $user->getUID());
		$shareFolder = $folder->get($shareFolderPath);
		/** @var Folder $shareFolder */
		$mountPoint = $shareFolder->getNonExistingName($externalShare->getName());
		$mountPoint = Filesystem::normalizePath($shareFolderPath . '/' . $mountPoint);
		$userShareAccepted = false;

		if ($externalShare->getShareType() === IShare::TYPE_USER) {
			if ($externalShare->getUser() === $user->getUID()) {
				$externalShare->setAccepted(IShare::STATUS_ACCEPTED);
				$externalShare->setMountpoint($mountPoint);
				$this->externalShareMapper->update($externalShare);
				$userShareAccepted = true;
				$this->jobList->add(ExternalShareScanJob::class, [$externalShare->getUser(), $externalShare->getMountpoint()]);
			}
		} else {
			try {
				$this->updateSubShare($externalShare, $user, $mountPoint, IShare::STATUS_ACCEPTED);
				$result = true;
			} catch (Exception $e) {
				$this->logger->emergency('Could not create sub-share', ['exception' => $e]);
				$this->processNotification($externalShare, $user);
				return false;
			}
		}

		if ($userShareAccepted !== false) {
			$this->sendFeedbackToRemote($externalShare, 'accept');
			$event = new FederatedShareAddedEvent($externalShare->getRemote());
			$this->eventDispatcher->dispatchTyped($event);
			$result = true;
		}

		if ($result) {
			$this->eventDispatcher->dispatchTyped(new InvalidateMountCacheEvent($user));
			$this->logRemoteShareDecision($externalShare, $user, 'accepted', 'files_sharing.remote_share.accepted');
		}

		// Make sure the user has no notification for something that does not exist anymore.
		$this->processNotification($externalShare, $user);
		return $result;
	}

	/**
	 * Decline server-to-server share
	 *
	 * @return bool True if the share could be declined, false otherwise
	 */
	public function declineShare(ExternalShare $externalShare, Iuser $user): bool {
		$result = false;

		if ($externalShare->getShareType() === IShare::TYPE_USER) {
			if ($externalShare->getUser() === $user->getUID()) {
				$this->externalShareMapper->delete($externalShare);
				$this->sendFeedbackToRemote($externalShare, 'decline');
				$this->processNotification($externalShare, $user);
				$result = true;
			}
		} elseif ($externalShare->getShareType() === IShare::TYPE_GROUP) {
			try {
				$this->updateSubShare($externalShare, $user, null, IShare::STATUS_PENDING);
				$result = true;
			} catch (Exception $e) {
				$this->logger->emergency('Could not create sub-share', ['exception' => $e]);
				$this->processNotification($externalShare, $user);
				return false;
			}
		}

		if ($result) {
			$this->eventDispatcher->dispatchTyped(new InvalidateMountCacheEvent($user));
			$this->logRemoteShareDecision($externalShare, $user, 'declined', 'files_sharing.remote_share.declined');
		}

		// Make sure the user has no notification for something that does not exist anymore.
		$this->processNotification($externalShare, $user);
		return $result;
	}

	private function logRemoteShareDecision(ExternalShare $externalShare, IUser $user, string $action, string $operation): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'The federated share "%s" with ID "%s" from "%s" on "%s" was ' . $action . ' for user "%s"',
			[
				'name' => $externalShare->getName(),
				'id' => $externalShare->getId(),
				'owner' => $externalShare->getOwner(),
				'remote' => $externalShare->getRemote(),
				'user' => $user->getUID(),
				'remoteId' => $externalShare->getRemoteId(),
			],
			false,
			$operation,
		));
	}

	public function processNotification(ExternalShare $remoteShare, IUser $user): void {
		$filter = $this->notificationManager->createNotification();
		$filter->setApp('files_sharing')
			->setUser($user->getUID())
			->setObject('remote_share', (string)$remoteShare->getId());
		$this->notificationManager->markProcessed($filter);
	}

	/**
	 * Inform remote server whether server-to-server share was accepted/declined
	 *
	 * @param 'accept'|'decline' $feedback
	 */
	private function sendFeedbackToRemote(ExternalShare $externalShare, string $feedback): bool {
		$result = $this->tryOCMEndPoint($externalShare, $feedback);
		if (is_array($result)) {
			return true;
		}

		$federationEndpoints = $this->discoveryService->discover($externalShare->getRemote(), 'FEDERATED_SHARING');
		$endpoint = $federationEndpoints['share'] ?? '/ocs/v2.php/cloud/shares';

		$url = rtrim($externalShare->getRemote(), '/') . $endpoint . '/' . $externalShare->getRemoteId() . '/' . $feedback . '?format=json';
		$fields = ['token' => $externalShare->getRefreshToken()];

		$client = $this->clientService->newClient();

		try {
			$response = $client->post(
				$url,
				[
					'body' => $fields,
					'connect_timeout' => 10,
				]
			);
		} catch (\Exception $e) {
			return false;
		}

		$status = json_decode($response->getBody(), true);

		return ($status['ocs']['meta']['statuscode'] === 100 || $status['ocs']['meta']['statuscode'] === 200);
	}

	/**
	 * Try to send accept message to ocm end-point
	 *
	 * @param 'accept'|'decline' $feedback
	 * @return array|false
	 */
	protected function tryOCMEndPoint(ExternalShare $externalShare, string $feedback) {
		switch ($feedback) {
			case 'accept':
				$notification = $this->cloudFederationFactory->getCloudFederationNotification();
				$notification->setMessage(
					'SHARE_ACCEPTED',
					'file',
					$externalShare->getRemoteId(),
					[
						'sharedSecret' => $externalShare->getRefreshToken(),
						'message' => 'Recipient accept the share'
					]
				);
				return $this->cloudFederationProviderManager->sendNotification($externalShare->getRemote(), $notification);
			case 'decline':
				$notification = $this->cloudFederationFactory->getCloudFederationNotification();
				$notification->setMessage(
					'SHARE_DECLINED',
					'file',
					$externalShare->getRemoteId(),
					[
						'sharedSecret' => $externalShare->getRefreshToken(),
						'message' => 'Recipient declined the share'
					]
				);
				return $this->cloudFederationProviderManager->sendNotification($externalShare->getRemote(), $notification);
		}
		return false;
	}

	/**
	 * remove '/user/files' from the path and trailing slashes
	 */
	protected function stripPath(IUser $user, string $path): string {
		$prefix = '/' . $user->getUID() . '/files';
		return rtrim(substr($path, strlen($prefix)), '/');
	}

	public function getMountManager(): \OC\Files\Mount\Manager {
		return $this->mountManager;
	}

	public function setMountPoint(IUser $user, string $source, string $target): bool {
		$source = $this->stripPath($user, $source);
		$target = $this->stripPath($user, $target);
		$sourceHash = md5($source);
		$targetHash = md5($target);

		$qb = $this->connection->getQueryBuilder();
		$qb->update('share_external')
			->set('mountpoint', $qb->createNamedParameter($target))
			->set('mountpoint_hash', $qb->createNamedParameter($targetHash))
			->where($qb->expr()->eq('mountpoint_hash', $qb->createNamedParameter($sourceHash)))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($user->getUID())));

		$result = (bool)$qb->executeStatement();

		$this->eventDispatcher->dispatchTyped(new InvalidateMountCacheEvent($user));

		return $result;
	}

	public function removeShare(IUser $user, string $mountPoint): bool {
		try {
			$mountPointObj = $this->mountManager->find($mountPoint);
		} catch (NotFoundException $e) {
			$this->logger->error('Mount point to remove share not found', ['mountPoint' => $mountPoint]);
			return false;
		}
		if (!$mountPointObj instanceof Mount) {
			$this->logger->error('Mount point to remove share is not an external share, share probably doesn\'t exist', ['mountPoint' => $mountPoint]);
			return false;
		}
		$id = $mountPointObj->getStorage()->getCache()->getId('');

		$mountPoint = $this->stripPath($user, $mountPoint);

		try {
			try {
				$externalShare = $this->externalShareMapper->getByMountPointAndUser($mountPoint, $user);
			} catch (DoesNotExistException $e) {
				// ignore
				$this->removeReShares((string)$id);
				return true;
			}

			if ($externalShare->getShareType() === IShare::TYPE_USER) {
				try {
					$this->sendFeedbackToRemote($externalShare, 'decline');
				} catch (\Throwable $e) {
					// if we fail to notify the remote (probably cause the remote is down)
					// we still want the share to be gone to prevent undeletable remotes
				}

				$this->externalShareMapper->delete($externalShare);
			} elseif ($externalShare->getShareType() === IShare::TYPE_GROUP) {
				$externalShare->setAccepted(IShare::STATUS_PENDING);
				$this->externalShareMapper->update($externalShare);
			}

			$this->removeReShares((string)$id);

			$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
				'The federated share mounted at "%s" with ID "%s" from "%s" on "%s" was removed for user "%s"',
				[
					'mountPoint' => $mountPoint,
					'id' => $externalShare->getId(),
					'owner' => $externalShare->getOwner(),
					'remote' => $externalShare->getRemote(),
					'user' => $user->getUID(),
					'remoteId' => $externalShare->getRemoteId(),
				],
				false,
				'files_sharing.remote_share.removed',
			));
		} catch (Exception $ex) {
			$this->logger->emergency('Could not update share', ['exception' => $ex]);
			return false;
		}

		return true;
	}

	/**
	 * Remove re-shares from share table and mapping in the federated_reshares table
	 */
	protected function removeReShares(string $mountPointId): void {
		$selectQuery = $this->connection->getQueryBuilder();
		$query = $this->connection->getQueryBuilder();
		$selectQuery->select('id')->from('share')
			->where($selectQuery->expr()->eq('file_source', $query->createNamedParameter($mountPointId)));
		$select = $selectQuery->getSQL();

		$query->delete('federated_reshares')
			->where($query->expr()->in('share_id', $query->createFunction($select)));
		$query->executeStatement();

		$deleteReShares = $this->connection->getQueryBuilder();
		$deleteReShares->delete('share')
			->where($deleteReShares->expr()->eq('file_source', $deleteReShares->createNamedParameter($mountPointId)));
		$deleteReShares->executeStatement();
	}

	/**
	 * Queue the deletion of all shares of files received through a federated share that no
	 * longer exists, including the reshares of users who received them from the recipient
	 */
	public function scheduleReShareCleanup(ExternalShare $externalShare): void {
		$ownerCloudId = $this->cloudIdManager->getCloudId($externalShare->getOwner(), $externalShare->getRemote());
		$storage = StorageCache::getStorageById(Storage::getIdForShare($externalShare->getRefreshToken(), $ownerCloudId));
		if ($storage === null) {
			// The share was never mounted, so nothing was reshared from it
			return;
		}

		$this->jobList->add(CleanupReSharesJob::class, ['storage' => $storage['numeric_id']]);
	}

	/**
	 * Delete all shares of files in the storage of a federated share that no longer exists.
	 *
	 * The shares are deleted through the share manager, so that their own recipients are
	 * notified. Newer shares go first, so reshares are gone before the shares they were
	 * created from.
	 */
	public function removeReSharesInStorage(int $storageId): void {
		$shares = $this->connection->getQueryBuilder();
		$shares->select('id', 'share_type')
			->from('share')
			->where($shares->expr()->in('file_source', $shares->createParameter('fileIds')))
			->andWhere($shares->expr()->in('item_type', $shares->createNamedParameter(['file', 'folder'], IQueryBuilder::PARAM_STR_ARRAY)))
			// Group share entries of single members are deleted together with their group share
			->andWhere($shares->expr()->neq('share_type', $shares->createNamedParameter(IShare::TYPE_USERGROUP, IQueryBuilder::PARAM_INT)));

		/** @var array<int, int> $shareTypes share type by share id */
		$shareTypes = [];
		$lastPathHash = null;
		do {
			// Paged along the unique index on storage and path hash, so large storages need neither all file ids in memory nor a sort
			$files = $this->connection->getQueryBuilder();
			$files->select('fileid', 'path_hash')
				->from('filecache')
				->where($files->expr()->eq('storage', $files->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
				->orderBy('path_hash')
				->setMaxResults(IQueryBuilder::MAX_IN_PARAMETERS);
			if ($lastPathHash !== null) {
				$files->andWhere($files->expr()->gt('path_hash', $files->createNamedParameter($lastPathHash)));
			}

			$fileIds = [];
			$result = $files->executeQuery();
			while ($row = $result->fetchAssociative()) {
				$fileIds[] = (int)$row['fileid'];
				$lastPathHash = (string)$row['path_hash'];
			}
			$result->closeCursor();
			if ($fileIds === []) {
				break;
			}

			$shares->setParameter('fileIds', $fileIds, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $shares->executeQuery();
			while ($row = $result->fetchAssociative()) {
				$shareTypes[(int)$row['id']] = (int)$row['share_type'];
			}
			$result->closeCursor();
		} while (count($fileIds) === IQueryBuilder::MAX_IN_PARAMETERS);

		krsort($shareTypes);
		foreach ($shareTypes as $shareId => $shareType) {
			try {
				try {
					$share = $this->shareProviderFactory->getProviderForType($shareType)->getShareById((string)$shareId);
				} catch (ProviderException|ShareNotFound) {
					// The app providing the share type is disabled, or the share was deleted together with another one
					continue;
				}

				$this->shareManager->deleteShare($share);
			} catch (\Throwable $e) {
				$this->logger->error('Could not delete a share of a removed federated share', [
					'exception' => $e,
					'shareId' => $shareId,
					'storageId' => $storageId,
				]);
			}
		}
	}

	/**
	 * Remove all shares for user $uid if the user was deleted.
	 */
	public function removeUserShares(IUser $user): bool {
		try {
			$shares = $this->externalShareMapper->getUserShares($user);
			foreach ($shares as $share) {
				$this->sendFeedbackToRemote($share, 'decline');
			}

			$this->externalShareMapper->deleteUserShares($user);
		} catch (Exception $ex) {
			$this->logger->emergency('Could not delete user shares', ['exception' => $ex]);
			return false;
		}

		return true;
	}

	public function removeGroupShares(IGroup $group): bool {
		try {
			$this->externalShareMapper->deleteGroupShares($group);
		} catch (Exception $ex) {
			$this->logger->emergency('Could not delete user shares', ['exception' => $ex]);
			return false;
		}

		return true;
	}

	/**
	 * Return a list of shares which are not yet accepted by the user.
	 *
	 * @return list<ExternalShare> list of open server-to-server shares
	 */
	public function getOpenShares(IUser $user): array {
		try {
			return $this->externalShareMapper->getShares($user, IShare::STATUS_PENDING);
		} catch (Exception $e) {
			$this->logger->emergency('Error when retrieving shares', ['exception' => $e]);
			return [];
		}
	}

	/**
	 * Return a list of shares which are accepted by the user.
	 *
	 * @return list<ExternalShare> list of accepted server-to-server shares
	 */
	public function getAcceptedShares(IUser $user): array {
		try {
			return $this->externalShareMapper->getShares($user, IShare::STATUS_ACCEPTED);
		} catch (Exception $e) {
			$this->logger->emergency('Error when retrieving shares', ['exception' => $e]);
			return [];
		}
	}

	/**
	 * Update the access token for a share.
	 *
	 * @param string $refreshToken The refresh token to identify the share
	 * @param string $accessToken The new access token to store
	 */
	public function updateAccessToken(string $refreshToken, string $accessToken, int $expiresAt): void {
		try {
			$share = $this->externalShareMapper->getShareByToken($refreshToken);
			$share->setAccessToken($accessToken);
			$share->setAccessTokenExpires($expiresAt);
			$this->externalShareMapper->update($share);
			$this->logger->debug('Updated access token for share', ['shareId' => $share->getId()]);
		} catch (DoesNotExistException $e) {
			$this->logger->warning('Could not find share to update access token', ['exception' => $e]);
		} catch (Exception $e) {
			$this->logger->error('Failed to update access token', ['exception' => $e]);
		}
	}
}
