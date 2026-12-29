<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Federation;

use Exception;
use InvalidArgumentException;
use NCU\Sharing\Exception\ShareInvalidException;
use NCU\Sharing\Exception\ShareNotFoundException;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareAccessContext;
use NCU\Sharing\ShareState;
use NCU\Sharing\ShareUser;
use NCU\Sharing\Source\IShareSourceTypeRemote;
use NCU\Sharing\Source\ShareSource;
use OC\Core\Sharing\Recipient\GroupShareRecipientType;
use OC\Core\Sharing\Recipient\UserShareRecipientType;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudIdManager;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Snowflake\ISnowflakeGenerator;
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
		private readonly ShareSourceRemoteMapper $shareSourceRemoteMapper,
		private readonly IUserManager $userManager,
		private readonly ISharingRegistry $registry,
		private readonly ISnowflakeGenerator $snowflakeGenerator,
	) {
	}

	/**
	 * @return string the source value of the ShareSourceRemote
	 * @throws ProviderCouldNotAddShareException
	 */
	public function shareReceived(ICloudFederationShare $federationShare, ?string $accessToken): string {
		$providerId = $federationShare->getProviderId();
		$sharedSecret = $federationShare->getShareSecret();
		$name = $federationShare->getResourceName();

		if ($federationShare->getShareType() === 'group') {
			$recipientClass = GroupShareRecipientType::class;
			$shareWith = $federationShare->getShareWith();
		} else {
			$recipientClass = UserShareRecipientType::class;
			$shareWith = $this->userManager->getUserNameFromLoginName($federationShare->getShareWith());
		}

		if ($providerId === '' || $sharedSecret === '' || $name === '' || $shareWith === '') {
			throw new ProviderCouldNotAddShareException('server can not add remote share, missing parameter', '', Http::STATUS_BAD_REQUEST);
		}

		$remoteSourceType = $this->getRemoteSourceTypeByResourceType($federationShare->getResourceType());
		if (!$remoteSourceType instanceof IShareSourceTypeRemote) {
			throw new ProviderCouldNotAddShareException('Unsupported resource type: ' . $federationShare->getResourceType(), '', Http::STATUS_BAD_REQUEST);
		}

		if (!$remoteSourceType->isResourceNameValid($name)) {
			throw new ProviderCouldNotAddShareException('The resource name is invalid.', '', Http::STATUS_BAD_REQUEST);
		}

		$owner = $this->getShareUserFromCloudId($federationShare->getOwner());
		// if no explicit information about the person who created the share was sent
		// we assume that the share comes from the owner
		$sharedBy = $federationShare->getSharedBy();
		$initiator = $sharedBy !== '' ? $this->getShareUserFromCloudId($sharedBy) : $owner;

		$recipient = new ShareRecipient($recipientClass, $shareWith, null, null, $initiator);

		$accessContext = new ShareAccessContext(overrideChecks: true);

		try {
			$this->connection->beginTransaction();

			// share sources with the same shared secret belong to the same unified share
			$siblingSourceRemotes = $this->shareSourceRemoteMapper->findBySharedSecret($sharedSecret);
			// sanity check that the source does not already exist (e.g. previous unshare did not reach this instance)
			foreach ($siblingSourceRemotes as $siblingSourceRemote) {
				if ($siblingSourceRemote->providerId === $providerId) {
					$this->connection->commit();
					return $siblingSourceRemote->sourceValue;
				}
			}

			// ShareSourceRemote ('oc_sharing_share_sources_remote') complements ShareSource ('oc_sharing_share_sources')
			// if it represents a source from a remote instance, with additional data required by the OCM protocol
			$sourceRemote = new ShareSourceRemote();
			$sourceRemote->sourceValue = $this->snowflakeGenerator->nextId();
			$sourceRemote->providerId = $providerId;
			$sourceRemote->name = $name;
			$sourceRemote->sharedSecret = $sharedSecret;
			$sourceRemote->accessToken = $accessToken;

			// the remote source has no ID on this instance (e.g. its file ID only exists on the other instance),
			// so we use a unique ID generated on this instance as the source value
			$source = new ShareSource($remoteSourceType::class, $sourceRemote->sourceValue);

			if ($siblingSourceRemotes === []) {
				$share = $this->sharingManager->createShareFromRemote($accessContext, $owner, [$source], $recipient);
			} else {
				$siblingShare = $this->sharingManager->getShare($accessContext, (string)$siblingSourceRemotes[0]->shareId);
				if ($siblingShare->owner->userId !== $owner->userId || $siblingShare->owner->instance !== $owner->instance) {
					throw new ProviderCouldNotAddShareException('The shared secret belongs to another owner.', '', Http::STATUS_BAD_REQUEST);
				}

				$share = $this->sharingManager->addShareSourceFromRemote($accessContext, $siblingShare, $source);
			}

			$sourceRemote->shareId = (int)$share->id;
			$this->shareSourceRemoteMapper->insert($sourceRemote);

			$this->connection->commit();
		} catch (ShareInvalidException) {
			$this->connection->rollBack();
			throw new ProviderCouldNotAddShareException('Recipient does not exist', '', Http::STATUS_BAD_REQUEST);
		} catch (Exception $exception) {
			$this->connection->rollBack();
			throw $exception;
		}

		$this->logger->info('Received share {providerId} from {owner} as share {shareId}', ['providerId' => $providerId, 'owner' => $federationShare->getOwner(), 'shareId' => $share->id]);

		return $sourceRemote->sourceValue;
	}

	/**
	 * Whether the provider ID belongs to a source stored as ShareSourceRemote, or to a legacy external share otherwise
	 */
	public function isShareSourceRemote(string $providerId): bool {
		if (!$this->sharingManager->isApiEnabled()) {
			return false;
		}

		return $this->shareSourceRemoteMapper->existsByProviderId($providerId);
	}

	/**
	 * Get the cloud ID of the remote owner of the share that the shared secret belongs to.
	 *
	 * @return ?string null if the shared secret does not belong to a share with a remote owner
	 */
	public function getRemoteOwnerCloudId(string $sharedSecret): ?string {
		if (!$this->sharingManager->isApiEnabled()) {
			return null;
		}

		$sourcesRemote = $this->shareSourceRemoteMapper->findBySharedSecret($sharedSecret);
		if ($sourcesRemote === []) {
			return null;
		}

		try {
			$this->connection->beginTransaction();
			$share = $this->sharingManager->getShare(new ShareAccessContext(overrideChecks: true), (string)$sourcesRemote[0]->shareId);
			$this->connection->commit();
		} catch (ShareNotFoundException) {
			$this->connection->rollBack();
			return null;
		} catch (Exception $exception) {
			$this->connection->rollBack();
			throw $exception;
		}

		return $this->cloudIdManager->getCloudId($share->owner->userId, $share->owner->instance)->getId();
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
	 * Unlike legacy external shares, which are deleted when declined, unified shares are kept by the remote recipient with a 'rejected' status.
	 * If the 'shareKept' field is set, the share still exists on the remote, so the recipient is kept. Otherwise it is removed from the share.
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
		$shareKept = ($notification['shareKept'] ?? false) === true;

		try {
			$this->connection->beginTransaction();
			[$share, $recipient] = $this->findShareAndRemoteRecipient($sharedSecret);
			if (!$this->matchesProviderId($providerId, $share, $recipient)) {
				throw new ShareNotFound();
			}
			if (!$shareKept) {
				$this->sharingManager->removeShareRecipient(new ShareAccessContext(overrideChecks: true), $share, $recipient);
			}
			$this->connection->commit();
		} catch (Exception $exception) {
			$this->connection->rollBack();
			throw $exception;
		} finally {
			// discard the queued PostShareRecipientRemovedEvent, otherwise SendFederatedUnshareListener
			// would send SHARE_UNSHARED to the remote recipient, which already removed the share
			$this->sharingManager->discardPendingEvents();
		}

		if ($shareKept) {
			$this->logger->info('Remote recipient {recipientId} rejected share {shareId}, recipient kept', ['shareId' => $share->id, 'recipientId' => $recipient->id]);
		} else {
			$this->logger->info('Remote recipient {recipientId} declined share {shareId}, recipient removed', ['shareId' => $share->id, 'recipientId' => $recipient->id]);
		}

		return [];
	}

	/**
	 * The remote owner stopped sharing one source. The whole share is deleted when it was the last source.
	 *
	 * @throws BadRequestException
	 * @throws ShareNotFound
	 * @param array<string, mixed> $notification
	 */
	public function shareUnshared(string $providerId, array $notification): array {
		if (!isset($notification['sharedSecret']) || !is_string($notification['sharedSecret'])) {
			throw new BadRequestException(['sharedSecret']);
		}
		$sharedSecret = $notification['sharedSecret'];

		$accessContext = new ShareAccessContext(overrideChecks: true);

		try {
			$this->connection->beginTransaction();

			try {
				$sourceRemote = $this->shareSourceRemoteMapper->findBySharedSecretAndProviderId($sharedSecret, $providerId);
				$share = $this->sharingManager->getShare($accessContext, (string)$sourceRemote->shareId);
			} catch (DoesNotExistException|ShareNotFoundException) {
				throw new ShareNotFound();
			}

			$this->shareSourceRemoteMapper->delete($sourceRemote);

			if (count($share->sources) > 1) {
				foreach ($share->sources as $source) {
					if ($source->value === $sourceRemote->sourceValue) {
						$this->sharingManager->removeShareSourceFromRemote($accessContext, $share, $source);
					}
				}
			} else {
				$this->sharingManager->deleteShare($accessContext, $share);
			}

			$this->connection->commit();
		} catch (Exception $exception) {
			$this->connection->rollBack();
			$this->sharingManager->discardPendingEvents();
			throw $exception;
		}

		$this->sharingManager->dispatchPendingEvents();

		$this->logger->info('Remote owner unshared {providerId} of share {shareId}', ['providerId' => $providerId, 'shareId' => $share->id]);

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

	/**
	 * @throws ProviderCouldNotAddShareException
	 */
	private function getShareUserFromCloudId(string $cloudId): ShareUser {
		try {
			$resolvedCloudId = $this->cloudIdManager->resolveCloudId($cloudId);
		} catch (InvalidArgumentException) {
			throw new ProviderCouldNotAddShareException('Invalid cloud ID: ' . $cloudId, '', Http::STATUS_BAD_REQUEST);
		}

		$user = $resolvedCloudId->getUser();
		$remote = $resolvedCloudId->getRemote();
		if ($user === '' || $remote === '') {
			throw new ProviderCouldNotAddShareException('Invalid cloud ID: ' . $cloudId, '', Http::STATUS_BAD_REQUEST);
		}

		return new ShareUser($user, $remote);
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
