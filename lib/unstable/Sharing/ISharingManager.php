<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace NCU\Sharing;

use NCU\Sharing\Exception\ShareInvalidException;
use NCU\Sharing\Exception\ShareNotFoundException;
use NCU\Sharing\Exception\ShareOperationForbiddenException;
use NCU\Sharing\Permission\ISharePermissionPreset;
use NCU\Sharing\Permission\SharePermission;
use NCU\Sharing\Property\ShareProperty;
use NCU\Sharing\Recipient\IShareRecipientType;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Source\IShareSourceType;
use NCU\Sharing\Source\ShareSource;
use OCP\AppFramework\Attribute\Consumable;

/**
 * @experimental 35.0.0
 */
#[Consumable(since: '35.0.0')]
interface ISharingManager {
	/**
	 * Search for recipients that can be added to a share.
	 *
	 * @param ?non-empty-list<class-string<IShareRecipientType>> $filterRecipientTypeClasses
	 * @param positive-int $limit
	 * @param non-negative-int $offset
	 * @param ?Share $forShare If provided, recipients that are already part of the share will not be returned.
	 * @return list<ShareRecipient>
	 * @throws ShareNotFoundException
	 * @experimental 35.0.0
	 */
	public function searchRecipients(ShareAccessContext $accessContext, ?array $filterRecipientTypeClasses, string $query, int $limit, int $offset, ?Share $forShare = null): array;

	/**
	 * Generate a new secret.
	 *
	 * @return non-empty-string
	 * @experimental 35.0.0
	 */
	public function generateSecret(): string;

	/**
	 * Get the current time
	 *
	 * @experimental 35.0.0
	 */
	public function getTime(): \DateTimeImmutable;

	/**
	 * @experimental 35.0.0
	 */
	public function isApiEnabled(): bool;

	/**
	 * Create a new share.
	 *
	 * @experimental 35.0.0
	 */
	public function createShare(ShareAccessContext $accessContext): Share;

	/**
	 * Create a share received from a remote owner for a local recipient.
	 *
	 * The share is created as active, because its state is controlled by the owner's instance.
	 *
	 * @param non-empty-list<ShareSource> $sources
	 * @throws ShareInvalidException
	 * @experimental 36.0.0
	 */
	public function createShareFromRemote(ShareAccessContext $accessContext, ShareUser $owner, array $sources, ShareRecipient $recipient): Share;

	/**
	 * Add a source received from the remote owner to a share.
	 *
	 * @experimental 36.0.0
	 */
	public function addShareSourceFromRemote(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share;

	/**
	 * Remove a source that the remote owner stopped sharing from a share.
	 *
	 * @experimental 36.0.0
	 */
	public function removeShareSourceFromRemote(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share;

	/**
	 * Perform all updates when the owner was deleted.
	 *
	 * @experimental 35.0.0
	 */
	public function onOwnerDeleted(ShareAccessContext $accessContext, ShareUser $owner): void;

	/**
	 * Update the state of a share.
	 *
	 * @throws ShareInvalidException
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function updateShareState(ShareAccessContext $accessContext, Share $share, ShareState $state): Share;

	/**
	 * Update the user status for a share.
	 *
	 * @experimental 35.0.0
	 */
	public function updateShareUserStatus(ShareAccessContext $accessContext, Share $share, ShareUserStatus $userStatus): Share;

	/**
	 * Add a new source to a share.
	 *
	 * @throws ShareInvalidException
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function addShareSource(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share;

	/**
	 * Remove an existing source from a share.
	 *
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function removeShareSource(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share;

	/**
	 * Perform all updates when the source was deleted.
	 *
	 * @experimental 35.0.0
	 */
	public function onSourceDeleted(ShareAccessContext $accessContext, ShareSource $source): void;

	/**
	 * Add a new recipient to a share.
	 *
	 * @throws ShareInvalidException
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function addShareRecipient(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient): Share;

	/**
	 * Remove an existing recipient from a share.
	 *
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function removeShareRecipient(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient): Share;

	/**
	 * Perform all updates when the recipient was deleted.
	 *
	 * @experimental 35.0.0
	 */
	public function onRecipientDeleted(ShareAccessContext $accessContext, ShareRecipient $recipient): void;

	/**
	 * Perform all updates when the initiator was deleted.
	 *
	 * @experimental 35.0.0
	 */
	public function onInitiatorDeleted(ShareAccessContext $accessContext, ShareUser $initiator): void;

	/**
	 * Update the secret of a recipient.
	 *
	 * @param non-empty-string $secret
	 * @throws ShareInvalidException
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function updateShareRecipientSecret(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient, string $secret): Share;

	/**
	 * Update a property of a share.
	 *
	 * @throws ShareInvalidException
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function updateShareProperty(ShareAccessContext $accessContext, Share $share, ShareProperty $property): Share;

	/**
	 * Update a permission of a share.
	 *
	 * @throws ShareInvalidException
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function updateSharePermission(ShareAccessContext $accessContext, Share $share, SharePermission $permission): Share;

	/**
	 * Update a permission for a recipient of a share.
	 *
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function updateShareRecipientPermission(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient, SharePermission $permission): Share;

	/**
	 * Select a permission preset for a share.
	 *
	 * @param class-string<ISharePermissionPreset> $permissionPresetClass
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function selectSharePermissionPreset(ShareAccessContext $accessContext, Share $share, string $permissionPresetClass): Share;

	/**
	 * Delete a share.
	 *
	 * @throws ShareNotFoundException
	 * @throws ShareOperationForbiddenException
	 * @experimental 35.0.0
	 */
	public function deleteShare(ShareAccessContext $accessContext, Share $share): void;

	/**
	 * Get a share.
	 *
	 * @param non-empty-string $id
	 * @throws ShareNotFoundException
	 * @experimental 35.0.0
	 */
	public function getShare(ShareAccessContext $accessContext, string $id): Share;

	/**
	 * Get the ID of the share that has a recipient with the secret.
	 *
	 * @return non-empty-string
	 * @throws ShareNotFoundException
	 * @experimental 36.0.0
	 */
	public function getShareIdByRecipientSecret(string $secret): string;

	/**
	 * Dispatch the events of share changes made inside a transaction.
	 *
	 * Must be called after the outermost transaction was committed, otherwise the events stay pending.
	 *
	 * @experimental 36.0.0
	 */
	public function dispatchPendingEvents(): void;

	/**
	 * Discard the events of share changes made inside a transaction that was rolled back.
	 *
	 * @experimental 36.0.0
	 */
	public function discardPendingEvents(): void;

	/**
	 * Get multiple shares.
	 *
	 * @param ?class-string<IShareSourceType> $filterSourceTypeClass
	 * @param ?non-empty-string $filterSourceTypeValue
	 * @param ?non-empty-string $lastShareID
	 * @param ?positive-int $limit
	 * @return list<Share>
	 * @experimental 35.0.0
	 */
	public function getShares(ShareAccessContext $accessContext, ?string $filterSourceTypeClass, ?string $filterSourceTypeValue, ?ShareState $filterState, ?ShareUserStatus $filterUserStatus, ?string $lastShareID, ?int $limit): array;
}
