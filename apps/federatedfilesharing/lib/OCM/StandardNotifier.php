<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\OCM;

use OC\Federation\SenderDomainAwareCloudFederationNotification;
use OC\OCM\OCMSignatoryManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\ISignatureManager;
use Psr\Log\LoggerInterface;

/**
 * Sends share notifications in the OCM 1.5+ format, which names the sending server
 */
class StandardNotifier {
	public function __construct(
		private readonly IOCMDiscoveryService $discoveryService,
		private readonly ISignatureManager $signatureManager,
		private readonly OCMSignatoryManager $signatoryManager,
		private readonly IAppConfig $appConfig,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $providerId ID of the share on the server that owns it
	 * @param list<string>|null $permissions new permissions, only for SHARE_CHANGE_PERMISSION
	 * @return bool false if the remote did not accept the notification, e.g. because it only knows the legacy format
	 */
	public function send(string $remote, string $notificationType, string $resourceType, string $providerId, string $message, ?array $permissions = null): bool {
		if ($this->appConfig->getValueBool('core', OCMSignatoryManager::APPCONFIG_SIGN_DISABLED, lazy: true)) {
			// receivers must refuse this format without a signature
			return false;
		}

		try {
			$notification = new SenderDomainAwareCloudFederationNotification(
				$this->signatureManager->extractIdentityFromUri($this->signatoryManager->getLocalSignatory()->getKeyId()),
			);
			$notification->setMessage($notificationType, $resourceType, '', [
				'message' => $message,
				'file' => ['providerId' => $providerId] + ($permissions === null ? [] : ['permissions' => $permissions]),
			]);
			$status = $this->discoveryService->requestRemoteOcmEndpoint(
				null,
				$remote,
				'/notifications',
				$notification->getMessage(),
				'post',
				options: ['verify' => !$this->config->getSystemValueBool('sharing.federation.allowSelfSignedCertificates', false)],
			)->getStatusCode();
			return $status >= 200 && $status < 300;
		} catch (\Exception $e) {
			$this->logger->info('Remote did not accept the ' . $notificationType . ' notification', ['app' => 'federatedfilesharing', 'exception' => $e]);
			return false;
		}
	}
}
