<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Federation;

use InvalidArgumentException;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareUser;
use NCU\Sharing\Source\IShareSourceType;
use NCU\Sharing\Source\IShareSourceTypeRemote;
use NCU\Sharing\Source\ShareSource;
use OC\Core\Sharing\Recipient\GroupShareRecipientType;
use OC\Core\Sharing\Recipient\UserShareRecipientType;
use OCP\AppFramework\Http;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudIdManager;
use OCP\IUserManager;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\Share\IManager;
use Psr\Log\LoggerInterface;

/**
 * OCM logic for sending unified shares to remote instances
 */
final readonly class FederationSharingService {
	public const string PROVIDER_ID_PREFIX = 'unified';

	private const array SHARE_TYPES = [
		UserShareRecipientType::class => 'user',
		GroupShareRecipientType::class => 'group',
	];

	public function __construct(
		private ICloudFederationFactory $federationFactory,
		private ICloudFederationProviderManager $federationProviderManager,
		private ICloudIdManager $cloudIdManager,
		private ISharingManager $sharingManager,
		private ISharingRegistry $registry,
		private IUserManager $userManager,
		private IManager $legacyManager,
		private ShareSourceRemoteMapper $shareSourceRemoteMapper,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Sends one OCM share per source to the remote recipient's OCM /shares endpoint
	 *
	 * @param list<ShareSource> $sources
	 */
	public function sendShare(Share $share, ShareRecipient $recipient, array $sources): void {
		if (!$this->sharingManager->isApiEnabled()) {
			$this->logger->debug('Unified sharing is disabled, not sending share {shareId}', ['shareId' => $share->id]);
			return;
		}

		if ($recipient->instance === null || $recipient->secret === null || !$recipient->initiator instanceof ShareUser || $recipient->id === null) {
			return;
		}

		$shareType = self::SHARE_TYPES[$recipient->class] ?? null;
		if ($shareType === null) {
			$this->logger->debug('Recipient type {class} can not be shared with remotely', ['class' => $recipient->class]);
			return;
		}

		if (!$this->isOutgoingSharingAllowed($shareType)) {
			$this->logger->debug('Outgoing federated {shareType} shares are disabled', ['shareType' => $shareType]);
			return;
		}

		foreach ($sources as $source) {
			$remoteSourceType = $this->getRemoteSourceType($source->class);
			if (!$remoteSourceType instanceof IShareSourceTypeRemote) {
				continue;
			}

			$federationShare = $this->federationFactory->getCloudFederationShare(
				$this->cloudIdManager->getCloudId($recipient->value, $recipient->instance)->getId(),
				$this->getResourceName($source),
				'',
				self::getProviderId($share->id, $recipient->id, $remoteSourceType->getResourceType(), $source->value),
				$this->cloudIdManager->getCloudId($share->owner->userId, $share->owner->instance)->getId(),
				$this->getDisplayName($share->owner),
				$this->cloudIdManager->getCloudId($recipient->initiator->userId, $recipient->initiator->instance)->getId(),
				$this->getDisplayName($recipient->initiator),
				$recipient->secret,
				$shareType,
				$remoteSourceType->getResourceType(),
				$this->getPermissions($share, $recipient, $remoteSourceType),
			);

			try {
				$response = $this->federationProviderManager->sendCloudShare($federationShare);
			} catch (OCMProviderException|InvalidArgumentException $e) {
				$this->logger->warning('Failed to send share {providerId} to {recipient}', [
					'providerId' => $federationShare->getProviderId(),
					'recipient' => $federationShare->getShareWith(),
					'exception' => $e,
				]);
				continue;
			}

			if ($response->getStatusCode() !== Http::STATUS_CREATED) {
				$this->logger->warning('Remote rejected share {providerId} for {recipient} with status {status}', [
					'providerId' => $federationShare->getProviderId(),
					'recipient' => $federationShare->getShareWith(),
					'status' => $response->getStatusCode(),
					'body' => $response->getBody(),
				]);
			}
		}
	}

	/**
	 * Sends one OCM SHARE_UNSHARED notification per source to the remote recipient's OCM /notifications endpoint
	 *
	 * @param list<ShareSource> $sources
	 */
	public function sendUnshare(string $shareId, ShareRecipient $recipient, array $sources): void {
		if (!$this->sharingManager->isApiEnabled()) {
			$this->logger->debug('Unified sharing is disabled, not sending unshare for share {shareId}', ['shareId' => $shareId]);
			return;
		}

		if ($recipient->instance === null || $recipient->secret === null || $recipient->id === null) {
			return;
		}

		$remote = $this->cloudIdManager->getCloudId($recipient->value, $recipient->instance)->getRemote();
		foreach ($sources as $source) {
			$remoteSourceType = $this->getRemoteSourceType($source->class);
			if (!$remoteSourceType instanceof IShareSourceTypeRemote) {
				continue;
			}

			$providerId = self::getProviderId($shareId, $recipient->id, $remoteSourceType->getResourceType(), $source->value);
			$this->sendNotification($remote, 'SHARE_UNSHARED', $remoteSourceType->getResourceType(), $providerId, [
				'sharedSecret' => $recipient->secret,
				'message' => 'resource is no longer shared with you',
			]);
		}
	}

	/**
	 * Sends one OCM SHARE_ACCEPTED notification per source to the remote owner's OCM /notifications endpoint
	 */
	public function sendShareAccepted(Share $share): void {
		$this->sendShareDecision($share, 'SHARE_ACCEPTED', [
			'message' => 'Recipient accepted the share',
		]);
	}

	/**
	 * Sends one OCM SHARE_DECLINED notification per source to the remote owner's OCM /notifications endpoint
	 *
	 * Unlike legacy external shares, which are deleted when declined, unified shares are kept with a 'rejected' status.
	 * The 'shareKept' field tells the owner that the share still exists, so the recipient is kept.
	 */
	public function sendShareDeclined(Share $share): void {
		$this->sendShareDecision($share, 'SHARE_DECLINED', [
			'message' => 'Recipient declined the share',
			'shareKept' => true,
		]);
	}

	/**
	 * Format: unified:{shareId}:{recipientId}:{resourceType}:{sourceValue}
	 *
	 * The resource type keeps provider IDs unique when sources of different types have the same value.
	 */
	public static function getProviderId(string $shareId, string $recipientId, string $resourceType, string $sourceValue): string {
		return self::PROVIDER_ID_PREFIX . ':' . $shareId . ':' . $recipientId . ':' . $resourceType . ':' . $sourceValue;
	}

	/**
	 * Format: unified:{shareId}:{recipientId}
	 */
	public static function getClientId(string $shareId, string $recipientId): string {
		return self::PROVIDER_ID_PREFIX . ':' . $shareId . ':' . $recipientId;
	}

	/**
	 * @return ?array{shareId: non-empty-string, recipientId: non-empty-string, resourceType: non-empty-string, sourceValue: non-empty-string} null if the provider ID does not belong to a share
	 */
	public static function parseProviderId(string $providerId): ?array {
		$parts = explode(':', $providerId, 5);
		if (count($parts) !== 5) {
			return null;
		}

		[$prefix, $shareId, $recipientId, $resourceType, $sourceValue] = $parts;
		if ($prefix !== self::PROVIDER_ID_PREFIX || $shareId === '' || $recipientId === '' || $resourceType === '' || $sourceValue === '') {
			return null;
		}

		return ['shareId' => $shareId, 'recipientId' => $recipientId, 'resourceType' => $resourceType, 'sourceValue' => $sourceValue];
	}

	/**
	 * Sends one OCM notification per source to the remote owner's OCM /notifications endpoint
	 *
	 * @param array<string, mixed> $notificationData
	 */
	private function sendShareDecision(Share $share, string $notificationType, array $notificationData): void {
		if (!$this->sharingManager->isApiEnabled()) {
			$this->logger->debug('Unified sharing is disabled, not sending {notificationType} for share {shareId}', [
				'notificationType' => $notificationType,
				'shareId' => $share->id,
			]);
			return;
		}

		if ($share->owner->instance === null) {
			return;
		}

		$remote = $this->cloudIdManager->getCloudId($share->owner->userId, $share->owner->instance)->getRemote();
		$sourceValues = array_map(static fn (ShareSource $source): string => $source->value, $share->sources);
		$sourceRemotes = $this->shareSourceRemoteMapper->findBySourceValues($sourceValues);
		foreach ($sourceRemotes as $sourceRemote) {
			$parsedProviderId = self::parseProviderId($sourceRemote->providerId);
			if ($parsedProviderId === null) {
				continue;
			}

			$this->sendNotification($remote, $notificationType, $parsedProviderId['resourceType'], $sourceRemote->providerId, [
				'sharedSecret' => $sourceRemote->sharedSecret,
				...$notificationData,
			]);
		}
	}

	/**
	 * Sends an OCM notification to the remote instance's OCM /notifications endpoint
	 *
	 * @param array<string, mixed> $notificationData
	 */
	private function sendNotification(string $remote, string $notificationType, string $resourceType, string $providerId, array $notificationData): void {
		$notification = $this->federationFactory->getCloudFederationNotification();
		$notification->setMessage($notificationType, $resourceType, $providerId, $notificationData);

		try {
			$response = $this->federationProviderManager->sendCloudNotification($remote, $notification);
		} catch (OCMProviderException $ocmProviderException) {
			$this->logger->warning('Failed to send {notificationType} for {providerId} to {remote}', [
				'notificationType' => $notificationType,
				'providerId' => $providerId,
				'remote' => $remote,
				'exception' => $ocmProviderException,
			]);
			return;
		}

		if ($response->getStatusCode() !== Http::STATUS_CREATED) {
			$this->logger->warning('Remote rejected {notificationType} for {providerId} with status {status}', [
				'notificationType' => $notificationType,
				'providerId' => $providerId,
				'remote' => $remote,
				'status' => $response->getStatusCode(),
				'body' => $response->getBody(),
			]);
		}
	}

	/**
	 * The remote source type that corresponds to a given local source type, or null if there is none.
	 * IShareSourceTypeRemote provides details required by the OCM protocol, e.g. the resource type.
	 *
	 * @param class-string<IShareSourceType> $sourceTypeClass
	 */
	private function getRemoteSourceType(string $sourceTypeClass): ?IShareSourceTypeRemote {
		foreach ($this->registry->getSourceTypes() as $sourceType) {
			if ($sourceType instanceof IShareSourceTypeRemote && $sourceType->getLocalSourceTypeClass() === $sourceTypeClass) {
				return $sourceType;
			}
		}

		return null;
	}

	private function isOutgoingSharingAllowed(string $shareType): bool {
		return match ($shareType) {
			'user' => $this->legacyManager->outgoingServer2ServerSharesAllowed(),
			'group' => $this->legacyManager->outgoingServer2ServerGroupSharesAllowed(),
		};
	}

	private function getPermissions(Share $share, ShareRecipient $recipient, IShareSourceTypeRemote $remoteSourceType): int {
		$permissionsMap = $remoteSourceType->getPermissions();
		$disabledPermissions = $recipient->getDisabledPermissions();

		$permissions = 0;
		foreach ($share->permissions as $permission) {
			if ($permission->enabled && !isset($disabledPermissions[$permission->class]) && array_key_exists($permission->class, $permissionsMap)) {
				$permissions |= $permissionsMap[$permission->class];
			}
		}

		return $permissions;
	}

	private function getResourceName(ShareSource $source): string {
		$sourceType = $this->registry->getSourceTypes()[$source->class] ?? null;
		if ($sourceType === null) {
			return $source->value;
		}

		return $sourceType->getSourceMetadata($source->value)?->getDisplayName() ?? $source->value;
	}

	private function getDisplayName(ShareUser $user): string {
		if ($user->instance !== null) {
			return $user->userId;
		}

		return $this->userManager->getDisplayName($user->userId) ?? $user->userId;
	}
}
