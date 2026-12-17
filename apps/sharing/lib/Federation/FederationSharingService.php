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
use NCU\Sharing\Permission\ISharePermissionType;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareUser;
use NCU\Sharing\Source\ShareSource;
use OC\Core\Sharing\Permission\ReshareSharePermissionType;
use OC\Core\Sharing\Recipient\GroupShareRecipientType;
use OC\Core\Sharing\Recipient\UserShareRecipientType;
use OCA\Files\Sharing\Permission\NodeCreateSharePermissionType;
use OCA\Files\Sharing\Permission\NodeDeleteSharePermissionType;
use OCA\Files\Sharing\Permission\NodeReadSharePermissionType;
use OCA\Files\Sharing\Permission\NodeUpdateSharePermissionType;
use OCA\Files\Sharing\Source\NodeShareSourceType;
use OCP\AppFramework\Http;
use OCP\Constants;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudIdManager;
use OCP\IUserManager;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\Share\IManager;
use Psr\Log\LoggerInterface;

final readonly class FederationSharingService {
	public const string PROVIDER_ID_PREFIX = 'unified';

	private const array SHARE_TYPES = [
		UserShareRecipientType::class => 'user',
		GroupShareRecipientType::class => 'group',
	];

	private const array RESOURCE_TYPES = [
		NodeShareSourceType::class => 'file',
	];

	/**
	 * Map ISharePermissionType classes to the permission bitmask
	 * expected by ICloudFederationFactory::getCloudFederationShare()
	 *
	 * @var array<class-string<ISharePermissionType>, int>
	 */
	private const array PERMISSIONS = [
		NodeReadSharePermissionType::class => Constants::PERMISSION_READ,
		NodeUpdateSharePermissionType::class => Constants::PERMISSION_UPDATE,
		NodeCreateSharePermissionType::class => Constants::PERMISSION_CREATE,
		NodeDeleteSharePermissionType::class => Constants::PERMISSION_DELETE,
		ReshareSharePermissionType::class => Constants::PERMISSION_SHARE,
	];

	public function __construct(
		private ICloudFederationFactory $federationFactory,
		private ICloudFederationProviderManager $federationProviderManager,
		private ICloudIdManager $cloudIdManager,
		private ISharingManager $sharingManager,
		private ISharingRegistry $registry,
		private IUserManager $userManager,
		private IManager $legacyManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Sends one OCM share per source to the remote recipient's OCM /shares endpoint
	 */
	public function sendShare(Share $share, ShareRecipient $recipient): void {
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

		$permissions = $this->getPermissions($share, $recipient);
		foreach ($share->sources as $source) {
			$resourceType = self::RESOURCE_TYPES[$source->class] ?? null;
			if ($resourceType === null) {
				continue;
			}

			$federationShare = $this->federationFactory->getCloudFederationShare(
				$this->cloudIdManager->getCloudId($recipient->value, $recipient->instance)->getId(),
				$this->getResourceName($source),
				'',
				self::getProviderId($share->id, $recipient->id, $source->value),
				$this->cloudIdManager->getCloudId($share->owner->userId, $share->owner->instance)->getId(),
				$this->getDisplayName($share->owner),
				$this->cloudIdManager->getCloudId($recipient->initiator->userId, $recipient->initiator->instance)->getId(),
				$this->getDisplayName($recipient->initiator),
				$recipient->secret,
				$shareType,
				$resourceType,
				$permissions,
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
			$resourceType = self::RESOURCE_TYPES[$source->class] ?? null;
			if ($resourceType === null) {
				continue;
			}

			$providerId = self::getProviderId($shareId, $recipient->id, $source->value);
			$notification = $this->federationFactory->getCloudFederationNotification();
			$notification->setMessage('SHARE_UNSHARED', $resourceType, $providerId, [
				'sharedSecret' => $recipient->secret,
				'message' => 'resource is no longer shared with you',
			]);

			try {
				$response = $this->federationProviderManager->sendCloudNotification($remote, $notification);
			} catch (OCMProviderException $e) {
				$this->logger->warning('Failed to send unshare {providerId} to {remote}', [
					'providerId' => $providerId,
					'remote' => $remote,
					'exception' => $e,
				]);
				continue;
			}

			if ($response->getStatusCode() !== Http::STATUS_CREATED) {
				$this->logger->warning('Remote rejected unshare {providerId} with status {status}', [
					'providerId' => $providerId,
					'remote' => $remote,
					'status' => $response->getStatusCode(),
					'body' => $response->getBody(),
				]);
			}
		}
	}

	/**
	 * Format: unified:{shareId}:{recipientId}:{sourceValue}
	 */
	public static function getProviderId(string $shareId, string $recipientId, string $sourceValue): string {
		return self::PROVIDER_ID_PREFIX . ':' . $shareId . ':' . $recipientId . ':' . $sourceValue;
	}

	/**
	 * Format: unified:{shareId}:{recipientId}
	 */
	public static function getClientId(string $shareId, string $recipientId): string {
		return self::PROVIDER_ID_PREFIX . ':' . $shareId . ':' . $recipientId;
	}

	/**
	 * @return ?array{shareId: non-empty-string, recipientId: non-empty-string, sourceValue: non-empty-string} null if the provider ID does not belong to a share
	 */
	public static function parseProviderId(string $providerId): ?array {
		$parts = explode(':', $providerId, 4);
		if (count($parts) !== 4) {
			return null;
		}

		[$prefix, $shareId, $recipientId, $sourceValue] = $parts;
		if ($prefix !== self::PROVIDER_ID_PREFIX || $shareId === '' || $recipientId === '' || $sourceValue === '') {
			return null;
		}

		return ['shareId' => $shareId, 'recipientId' => $recipientId, 'sourceValue' => $sourceValue];
	}

	private function isOutgoingSharingAllowed(string $shareType): bool {
		return match ($shareType) {
			'user' => $this->legacyManager->outgoingServer2ServerSharesAllowed(),
			'group' => $this->legacyManager->outgoingServer2ServerGroupSharesAllowed(),
		};
	}

	private function getPermissions(Share $share, ShareRecipient $recipient): int {
		$disabledPermissions = $recipient->getDisabledPermissions();

		$permissions = 0;
		foreach ($share->permissions as $permission) {
			if ($permission->enabled && !isset($disabledPermissions[$permission->class]) && array_key_exists($permission->class, self::PERMISSIONS)) {
				$permissions |= self::PERMISSIONS[$permission->class];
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
