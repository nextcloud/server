<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Federation;

use Exception;
use NCU\Sharing\Exception\ShareNotFoundException;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareAccessContext;
use NCU\Sharing\ShareState;
use NCU\Sharing\Source\IShareSourceTypeRemote;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\ICloudIdManager;
use OCP\IDBConnection;
use OCP\Share\Exceptions\ShareNotFound;
use Psr\Log\LoggerInterface;

/**
 * OCM logic for handling requests from remote instances about unified shares
 *
 * @psalm-suppress ClassMustBeFinal For unit tests
 */
class FederationSharingHandler {
	public function __construct(
		private readonly ISharingManager $sharingManager,
		private readonly IDBConnection $connection,
		private readonly ICloudIdManager $cloudIdManager,
		private readonly LoggerInterface $logger,
		private readonly ISharingRegistry $registry,
	) {
	}

	/**
	 * Get the cloud ID of the remote recipient that the shared secret belongs to.
	 *
	 * @throws ShareNotFound
	 */
	public function getRemoteRecipientCloudId(string $sharedSecret): string {
		[, $recipient] = $this->getShareAndRemoteRecipientBySecret($sharedSecret);

		return $this->cloudIdManager->getCloudId($recipient->value, $recipient->instance)->getId();
	}

	/**
	 * @return array{Share, ShareRecipient} the active share and its remote recipient that the shared secret belongs to
	 * @throws ShareNotFound
	 */
	public function getShareAndRemoteRecipientBySecret(string $sharedSecret): array {
		try {
			$this->connection->beginTransaction();
			[$share, $recipient] = $this->findShareAndRemoteRecipient($sharedSecret);
			$this->connection->commit();
		} catch (Exception $exception) {
			$this->connection->rollBack();
			throw $exception;
		}

		return [$share, $recipient];
	}

	/**
	 * Only validates the notification for now.
	 *
	 * TODO: publish an activity for the owner, as is done for legacy shares.
	 *
	 * @see \OCA\FederatedFileSharing\OCM\CloudFederationProviderFiles::executeAcceptShare()
	 * @throws BadRequestException
	 * @throws ShareNotFound
	 * @param array<string, mixed> $notification
	 */
	public function shareAccepted(string $providerId, array $notification): array {
		if (!isset($notification['sharedSecret']) || !is_string($notification['sharedSecret'])) {
			throw new BadRequestException(['sharedSecret']);
		}
		$sharedSecret = $notification['sharedSecret'];

		try {
			$this->connection->beginTransaction();
			[$share, $recipient] = $this->findShareAndRemoteRecipient($sharedSecret);
			if (!$this->matchesProviderId($providerId, $share, $recipient)) {
				throw new ShareNotFound();
			}
			$this->connection->commit();
		} catch (Exception $exception) {
			$this->connection->rollBack();
			throw $exception;
		}

		$this->logger->info('Remote recipient {recipientId} accepted share {shareId}', ['shareId' => $share->id, 'recipientId' => $recipient->id]);

		return [];
	}

	/**
	 * Declining any source removes the recipient from the whole share.
	 *
	 * @throws BadRequestException
	 * @throws ShareNotFound
	 * @param array<string, mixed> $notification
	 */
	public function shareDeclined(string $providerId, array $notification): array {
		if (!isset($notification['sharedSecret']) || !is_string($notification['sharedSecret'])) {
			throw new BadRequestException(['sharedSecret']);
		}
		$sharedSecret = $notification['sharedSecret'];

		try {
			$this->connection->beginTransaction();
			[$share, $recipient] = $this->findShareAndRemoteRecipient($sharedSecret);
			if (!$this->matchesProviderId($providerId, $share, $recipient)) {
				throw new ShareNotFound();
			}
			$this->sharingManager->removeShareRecipient(new ShareAccessContext(overrideChecks: true), $share, $recipient);
			$this->connection->commit();
		} catch (Exception $exception) {
			$this->connection->rollBack();
			throw $exception;
		} finally {
			// discard the queued PostShareRecipientRemovedEvent, otherwise SendFederatedUnshareListener
			// would send SHARE_UNSHARED to the remote recipient, which already removed the share
			$this->sharingManager->discardPendingEvents();
		}

		$this->logger->info('Remote recipient {recipientId} declined share {shareId}', ['shareId' => $share->id, 'recipientId' => $recipient->id]);

		return [];
	}

	/**
	 * Must be called inside a transaction.
	 *
	 * @return array{Share, ShareRecipient} the active share and its remote recipient that the shared secret belongs to
	 * @throws ShareNotFound
	 */
	private function findShareAndRemoteRecipient(string $sharedSecret): array {
		if (!$this->sharingManager->isApiEnabled()) {
			throw new ShareNotFound();
		}

		try {
			$shareId = $this->sharingManager->getShareIdByRecipientSecret($sharedSecret);
			// OCM requests have no user session, so the regular access checks would not find the share.
			// Access is verified below instead, by matching the shared secret of remote recipient.
			$share = $this->sharingManager->getShare(new ShareAccessContext(overrideChecks: true), $shareId);
		} catch (ShareNotFoundException) {
			throw new ShareNotFound();
		}

		if ($share->state !== ShareState::Active) {
			throw new ShareNotFound();
		}

		foreach ($share->recipients as $recipient) {
			if ($recipient->instance !== null && $recipient->secret !== null && hash_equals($recipient->secret, $sharedSecret)) {
				return [$share, $recipient];
			}
		}

		throw new ShareNotFound();
	}

	private function matchesProviderId(string $providerId, Share $share, ShareRecipient $recipient): bool {
		$parsedProviderId = FederationSharingService::parseProviderId($providerId);
		if ($parsedProviderId === null || $parsedProviderId['shareId'] !== $share->id || $parsedProviderId['recipientId'] !== $recipient->id) {
			return false;
		}

		$remoteSourceType = $this->getRemoteSourceTypeByResourceType($parsedProviderId['resourceType']);
		if (!$remoteSourceType instanceof IShareSourceTypeRemote) {
			return false;
		}

		foreach ($share->sources as $source) {
			if ($source->class === $remoteSourceType->getLocalSourceTypeClass() && $source->value === $parsedProviderId['sourceValue']) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The remote source type that corresponds to a given OCM resource type, or null if there is none.
	 */
	private function getRemoteSourceTypeByResourceType(string $resourceType): ?IShareSourceTypeRemote {
		foreach ($this->registry->getSourceTypes() as $sourceType) {
			if ($sourceType instanceof IShareSourceTypeRemote && $sourceType->getResourceType() === $resourceType) {
				return $sourceType;
			}
		}

		return null;
	}
}
