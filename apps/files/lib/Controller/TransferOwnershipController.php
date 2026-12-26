<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Controller;

use NCU\AppFramework\Http\Attribute\TokenScope;
use OCA\Files\BackgroundJob\TransferOwnership;
use OCA\Files\Db\TransferOwnership as TransferOwnershipEntity;
use OCA\Files\Db\TransferOwnershipMapper;
use OCA\Files\Service\OwnershipTransferService;
use OCA\Files\TokenScopes;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IHomeStorage;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager as NotificationManager;

#[TokenScope(scope: TokenScopes::FILES_WRITE)]
final class TransferOwnershipController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly NotificationManager $notificationManager,
		private readonly ITimeFactory $timeFactory,
		private readonly IJobList $jobList,
		private readonly TransferOwnershipMapper $mapper,
		private readonly IUserManager $userManager,
		private readonly IRootFolder $rootFolder,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly OwnershipTransferService $transferService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Transfer the ownership to another user
	 *
	 * @param string $recipient Username of the recipient
	 * @param string $path Path of the file
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, list<empty>, array{}>
	 *
	 * @throws OCSForbiddenException Transferring ownership is not allowed
	 *
	 * 200: Ownership transferred successfully
	 * 400: Transferring ownership is not possible
	 * 403: Transferring ownership is not allowed
	 */
	#[NoAdminRequired]
	// Not OCA\Files_Sharing\TokenScopes::SHARES_WRITE: files_sharing can be disabled, and its classes don't load then
	#[TokenScope(scope: 'files_sharing:shares:write')]
	public function transfer(IUser $user, string $recipient, string $path): DataResponse {
		$recipientUser = $this->userManager->get($recipient);

		if (!$recipientUser instanceof IUser) {
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}

		$userRoot = $this->rootFolder->getUserFolder($user->getUID());

		try {
			$node = $userRoot->get($path);
		} catch (\Exception) {
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}

		$owner = $node->getOwner();
		if ($owner === null || $owner->getUID() !== $user->getUID() || !$node->getStorage()->instanceOfStorage(IHomeStorage::class)) {
			return new DataResponse([], Http::STATUS_FORBIDDEN);
		}

		$restriction = $this->transferService->getTransferRestriction($user, $recipientUser);
		if ($restriction !== false) {
			throw new OCSForbiddenException($restriction);
		}

		$transferOwnership = new TransferOwnershipEntity();
		$transferOwnership->sourceUser = $user->getUID();
		$transferOwnership->targetUser = $recipient;
		$transferOwnership->fileId = $node->getId();
		$transferOwnership->nodeName = $node->getName();
		$transferOwnership = $this->mapper->insert($transferOwnership);

		$notification = $this->notificationManager->createNotification();
		$notification->setUser($recipient)
			->setApp($this->appName)
			->setDateTime($this->timeFactory->getDateTime())
			->setSubject('transferownershipRequest', [
				'sourceUser' => $user->getUID(),
				'targetUser' => $recipient,
				'nodeName' => $node->getName(),
			])
			->setObject('transfer', (string)$transferOwnership->id);

		$this->notificationManager->notify($notification);

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Ownership transfer "%s" from user "%s" to user "%s" was requested for "%s" (file ID "%s")',
			[
				'transferId' => $transferOwnership->id,
				'sourceUser' => $user->getUID(),
				'targetUser' => $recipient,
				'path' => $path,
				'fileId' => $node->getId(),
			],
			false,
			'files.ownership_transfer.requested',
		));

		return new DataResponse([]);
	}

	/**
	 * Accept an ownership transfer
	 *
	 * @param positive-int $id ID of the ownership transfer
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, list<empty>, array{}>
	 *
	 * @throws OCSForbiddenException Accepting ownership transfer is not allowed
	 *
	 * 200: Ownership transfer accepted successfully
	 * 403: Accepting ownership transfer is not allowed
	 * 404: Ownership transfer not found
	 */
	#[NoAdminRequired]
	#[TokenScope(scope: 'files_sharing:shares:write')]
	public function accept(IUser $user, int $id): DataResponse {
		try {
			$transferOwnership = $this->mapper->getById($id);
		} catch (DoesNotExistException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}

		if ($transferOwnership->targetUser !== $user->getUID()) {
			return new DataResponse([], Http::STATUS_FORBIDDEN);
		}

		// The files of a disabled user are withdrawn like their shares
		$sourceUser = $this->userManager->get($transferOwnership->sourceUser);
		if (!$sourceUser instanceof IUser || !$sourceUser->isEnabled()) {
			return new DataResponse([], Http::STATUS_FORBIDDEN);
		}

		// The restrictions or group memberships may have changed since the transfer was requested
		$restriction = $this->transferService->getTransferRestriction($sourceUser, $user);
		if ($restriction !== false) {
			throw new OCSForbiddenException($restriction);
		}

		$this->jobList->add(TransferOwnership::class, [
			'id' => $transferOwnership->id,
		]);

		$notification = $this->notificationManager->createNotification();
		$notification->setApp('files')
			->setObject('transfer', (string)$id);
		$this->notificationManager->markProcessed($notification);

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Ownership transfer "%s" from user "%s" to user "%s" was accepted',
			[
				'transferId' => $transferOwnership->id,
				'sourceUser' => $transferOwnership->sourceUser,
				'targetUser' => $transferOwnership->targetUser,
			],
			false,
			'files.ownership_transfer.accepted',
		));

		return new DataResponse([], Http::STATUS_OK);
	}

	/**
	 * Reject an ownership transfer
	 *
	 * @param positive-int $id ID of the ownership transfer
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, list<empty>, array{}>
	 *
	 * 200: Ownership transfer rejected successfully
	 * 403: Rejecting ownership transfer is not allowed
	 * 404: Ownership transfer not found
	 */
	#[NoAdminRequired]
	public function reject(IUser $user, int $id): DataResponse {
		try {
			$transferOwnership = $this->mapper->getById($id);
		} catch (DoesNotExistException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}

		if ($transferOwnership->targetUser !== $user->getUID()) {
			return new DataResponse([], Http::STATUS_FORBIDDEN);
		}

		$notification = $this->notificationManager->createNotification();
		$notification->setApp('files')
			->setObject('transfer', (string)$id);
		$this->notificationManager->markProcessed($notification);

		$this->mapper->delete($transferOwnership);

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Ownership transfer "%s" from user "%s" to user "%s" was rejected',
			[
				'transferId' => $id,
				'sourceUser' => $transferOwnership->sourceUser,
				'targetUser' => $transferOwnership->targetUser,
			],
			false,
			'files.ownership_transfer.rejected',
		));

		// A "request denied" notification will be created by Notifier::dismissNotification

		return new DataResponse([], Http::STATUS_OK);
	}
}
