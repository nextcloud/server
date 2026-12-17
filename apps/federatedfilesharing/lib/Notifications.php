<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\FederatedFileSharing;

use OC\Federation\SenderDomainAwareCloudFederationNotification;
use OC\OCM\OCMSignatoryManager;
use OC\ServerNotAvailableException;
use OCA\FederatedFileSharing\Events\FederatedShareAddedEvent;
use OCP\AppFramework\Http;
use OCP\BackgroundJob\IJobList;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationNotification;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\HintException;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCS\IDiscoveryService;
use OCP\Security\Signature\ISignatureManager;
use Psr\Log\LoggerInterface;

class Notifications {
	public const RESPONSE_FORMAT = 'json'; // default response format for ocs calls
	/** resource type used to offer files and folders, repeated by later notifications */
	private const RESOURCE_TYPE = 'file';

	private const NOTIFICATION_RECEIVED = 'received';
	private const NOTIFICATION_NOT_SENT = 'not-sent';
	private const NOTIFICATION_UNSUPPORTED = 'unsupported';
	private const NOTIFICATION_REJECTED = 'rejected';
	private const NOTIFICATION_UNKNOWN = 'unknown';

	public function __construct(
		private AddressHandler $addressHandler,
		private IClientService $httpClientService,
		private IDiscoveryService $discoveryService,
		private IJobList $jobList,
		private ICloudFederationProviderManager $federationProviderManager,
		private ICloudFederationFactory $cloudFederationFactory,
		private IEventDispatcher $eventDispatcher,
		private LoggerInterface $logger,
		private IOCMDiscoveryService $ocmDiscoveryService,
		private ISignatureManager $signatureManager,
		private OCMSignatoryManager $signatoryManager,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * send server-to-server share to remote server
	 *
	 * @param string $token
	 * @param string $shareWith
	 * @param string $name
	 * @param string $remoteId
	 * @param string $owner
	 * @param string $ownerFederatedId
	 * @param string $sharedBy
	 * @param string $sharedByFederatedId
	 * @param int $shareType (can be a remote user or group share)
	 * @param int $permissions Nextcloud permission bitmask
	 * @return bool
	 * @throws HintException
	 * @throws ServerNotAvailableException
	 */
	public function sendRemoteShare($token, $shareWith, $name, $remoteId, $owner, $ownerFederatedId, $sharedBy, $sharedByFederatedId, $shareType, int $permissions) {
		[$user, $remote] = $this->addressHandler->splitUserRemote($shareWith);

		if ($user && $remote) {
			$local = $this->addressHandler->generateRemoteURL();

			$fields = [
				'shareWith' => $user,
				'token' => $token,
				'name' => $name,
				'remoteId' => $remoteId,
				'owner' => $owner,
				'ownerFederatedId' => $ownerFederatedId,
				'sharedBy' => $sharedBy,
				'sharedByFederatedId' => $sharedByFederatedId,
				'remote' => $local,
				'shareType' => $shareType,
				'permissions' => $permissions,
			];

			$result = $this->tryHttpPostToShareEndpoint($remote, '', $fields);
			$status = json_decode($result['result'], true);

			$ocsStatus = isset($status['ocs']);
			$ocsSuccess = $ocsStatus && ($status['ocs']['meta']['statuscode'] === 100 || $status['ocs']['meta']['statuscode'] === 200);

			if ($result['success'] && (!$ocsStatus || $ocsSuccess)) {
				$event = new FederatedShareAddedEvent($remote);
				$this->eventDispatcher->dispatchTyped($event);
				return true;
			} else {
				$this->logger->info(
					"failed sharing $name with $shareWith",
					['app' => 'federatedfilesharing']
				);
			}
		} else {
			$this->logger->info(
				"could not share $name, invalid contact $shareWith",
				['app' => 'federatedfilesharing']
			);
		}

		return false;
	}

	/**
	 * ask owner to re-share the file with the given user
	 *
	 * @param string $token
	 * @param string $id remote Id
	 * @param string $shareId internal share Id
	 * @param string $remote remote address of the owner
	 * @param string $shareWith
	 * @param int $permission
	 * @param string $filename
	 * @return array|false
	 * @throws HintException
	 * @throws ServerNotAvailableException
	 */
	public function requestReShare($token, $id, $shareId, $remote, $shareWith, $permission, $filename, $shareType) {
		$fields = [
			'shareWith' => $shareWith,
			'token' => $token,
			'permission' => $permission,
			'remoteId' => $shareId,
			'shareType' => $shareType,
		];

		$ocmFields = $fields;
		$ocmFields['remoteId'] = (string)$id;
		$ocmFields['localId'] = $shareId;
		$ocmFields['name'] = $filename;

		$ocmResult = $this->tryOCMEndPoint($remote, $ocmFields, 'reshare');
		if (is_array($ocmResult) && isset($ocmResult['token']) && isset($ocmResult['providerId'])) {
			return [$ocmResult['token'], $ocmResult['providerId']];
		}

		$result = $this->tryLegacyEndPoint(rtrim($remote, '/'), '/' . $id . '/reshare', $fields);
		$status = json_decode($result['result'], true);

		$httpRequestSuccessful = $result['success'];
		$ocsCallSuccessful = $status['ocs']['meta']['statuscode'] === 100 || $status['ocs']['meta']['statuscode'] === 200;
		$validToken = isset($status['ocs']['data']['token']) && is_string($status['ocs']['data']['token']);
		$validRemoteId = isset($status['ocs']['data']['remoteId']);

		if ($httpRequestSuccessful && $ocsCallSuccessful && $validToken && $validRemoteId) {
			return [
				$status['ocs']['data']['token'],
				$status['ocs']['data']['remoteId']
			];
		} elseif (!$validToken) {
			$this->logger->info(
				"invalid or missing token requesting re-share for $filename to $remote",
				['app' => 'federatedfilesharing']
			);
		} elseif (!$validRemoteId) {
			$this->logger->info(
				"missing remote id requesting re-share for $filename to $remote",
				['app' => 'federatedfilesharing']
			);
		} else {
			$this->logger->info(
				"failed requesting re-share for $filename to $remote",
				['app' => 'federatedfilesharing']
			);
		}

		return false;
	}

	/**
	 * send server-to-server unshare to remote server
	 *
	 * @param string $remote url
	 * @param string $id share id
	 * @param string $token
	 * @param bool $isIssuer whether this server sent the share creation to the remote
	 * @return bool
	 */
	public function sendRemoteUnShare($remote, $id, $token, bool $isIssuer = false) {
		$this->sendUpdateToRemote($remote, $id, $token, $isIssuer ? 'withdraw' : 'unshare');
	}

	/**
	 * send server-to-server unshare to remote server
	 *
	 * @param string $remote url
	 * @param string $id share id
	 * @param string $token
	 * @return bool
	 */
	public function sendRevokeShare($remote, $id, $token) {
		$this->sendUpdateToRemote($remote, $id, $token, 'reshare_undo');
	}

	/**
	 * send notification to remote server if the permissions was changed
	 *
	 * @param string $remote
	 * @param string $remoteId
	 * @param string $token
	 * @param int $permissions
	 * @return bool
	 */
	public function sendPermissionChange($remote, $remoteId, $token, $permissions) {
		$this->sendUpdateToRemote($remote, $remoteId, $token, 'permissions', ['permissions' => $permissions]);
	}

	/**
	 * Tell the server of the recipient that the permissions of a file share changed
	 *
	 * @param string $remote server of the recipient
	 * @param string $shareId local share ID, which the recipient knows as providerId
	 */
	public function sendRecipientPermissionChange(string $remote, string $shareId, string $token, int $permissions): void {
		$this->sendUpdateToRemote($remote, $shareId, $token, 'permission_change', ['permissions' => $permissions]);
	}

	/**
	 * forward accept reShare to remote server
	 *
	 * @param string $remote
	 * @param string $remoteId
	 * @param string $token
	 */
	public function sendAcceptShare($remote, $remoteId, $token) {
		$this->sendUpdateToRemote($remote, $remoteId, $token, 'accept');
	}

	/**
	 * forward decline reShare to remote server
	 *
	 * @param string $remote
	 * @param string $remoteId
	 * @param string $token
	 */
	public function sendDeclineShare($remote, $remoteId, $token) {
		$this->sendUpdateToRemote($remote, $remoteId, $token, 'decline');
	}

	/**
	 * inform remote server whether server-to-server share was accepted/declined
	 *
	 * @param string $remote
	 * @param string $token
	 * @param string $remoteId Share id on the remote host
	 * @param string $action possible actions: accept, decline, unshare, withdraw, withdraw_standard, revoke, permissions
	 * @param array $data
	 * @param int $try
	 * @return boolean|null null when this update must not be retried
	 */
	public function sendUpdateToRemote($remote, $remoteId, $token, $action, $data = [], $try = 0) {
		if ($action === 'withdraw') {
			return $this->deliverWithdrawal((string)$remote, (string)$remoteId, (string)$token, $data, $try);
		}
		if ($action === 'permission_change') {
			return $this->deliverPermissionChange((string)$remote, (string)$remoteId, (string)$token, $data, (int)$try);
		}
		if ($action === 'withdraw_standard') {
			// the remote may have received the standard notification, so nothing else is sent
			return match ($this->sendWithdrawal(rtrim((string)$remote, '/'), (string)$remoteId)) {
				self::NOTIFICATION_RECEIVED => true,
				self::NOTIFICATION_REJECTED, self::NOTIFICATION_UNSUPPORTED => null,
				default => false,
			};
		}

		$fields = [
			'token' => $token,
			'remoteId' => $remoteId
		];
		foreach ($data as $key => $value) {
			$fields[$key] = $value;
		}

		$result = $this->tryHttpPostToShareEndpoint(rtrim($remote, '/'), '/' . $remoteId . '/' . $action, $fields, $action);
		if ($this->isOcsSuccess($result)) {
			return true;
		}

		// only the first attempt adds a job, which then re-adds itself
		if ($try === 0) {
			$this->addRetryJob($remote, $remoteId, $token, $action, $data, $try);
		}

		return false;
	}

	private function isOcsSuccess(array $result): bool {
		$status = json_decode($result['result'], true);

		return $result['success']
			&& isset($status['ocs']['meta']['statuscode'])
			&& ($status['ocs']['meta']['statuscode'] === 100
				|| $status['ocs']['meta']['statuscode'] === 200
			);
	}

	/**
	 * Withdraw a share which is already removed locally.
	 *
	 * The legacy OCM notification goes first, as released servers only apply
	 * that one. If the remote refuses it, the standard notification follows.
	 * The legacy OCS request is used for all other failures of the legacy
	 * notification and when the standard one is not supported.
	 *
	 * @return bool|null null if there is nothing left to retry in this job
	 */
	private function deliverWithdrawal(string $remote, string $remoteId, string $token, array $data, int $try): ?bool {
		$remoteDomain = rtrim($remote, '/');
		if ($this->addressHandler->urlContainProtocol($remoteDomain) === false) {
			$remoteDomain = 'https://' . $remoteDomain;
		}

		$status = $this->sendLegacyWithdrawal($remoteDomain, $remoteId, $token);
		if ($status !== null && $status >= 200 && $status < 300) {
			return true;
		}

		if ($status === Http::STATUS_BAD_REQUEST || $status === Http::STATUS_NOT_IMPLEMENTED) {
			switch ($this->sendWithdrawal($remoteDomain, $remoteId)) {
				case self::NOTIFICATION_RECEIVED:
					return true;
				case self::NOTIFICATION_REJECTED:
					return null;
				case self::NOTIFICATION_UNKNOWN:
					// replaces the current job, keeping its number of attempts
					$this->addRetryJob($remote, $remoteId, $token, 'withdraw_standard', $data, $try);
					return null;
			}
		}

		try {
			$result = $this->tryLegacyEndPoint($remoteDomain, '/' . $remoteId . '/unshare', ['token' => $token, 'remoteId' => $remoteId]);
			if ($this->isOcsSuccess($result)) {
				return true;
			}
		} catch (\Exception $e) {
			$this->logger->info('Share withdrawal could not be delivered', ['app' => 'federatedfilesharing', 'exception' => $e]);
		}

		if ($try === 0) {
			$this->addRetryJob($remote, $remoteId, $token, 'withdraw', $data, $try);
		}

		return false;
	}

	private function addRetryJob($remote, $remoteId, $token, string $action, array $data, int $try): void {
		$this->jobList->add('OCA\FederatedFileSharing\BackgroundJob\RetryJob',
			[
				'remote' => $remote,
				'remoteId' => $remoteId,
				'token' => $token,
				'action' => $action,
				'data' => json_encode($data),
				'try' => $try,
				'lastRun' => $this->getTimestamp()
			]
		);
	}

	/**
	 * SHARE_UNSHARED as understood by servers without senderDomain support
	 *
	 * @param string $remoteId
	 * @param string $token
	 */
	private function getUnshareNotification($remoteId, $token): ICloudFederationNotification {
		$notification = $this->cloudFederationFactory->getCloudFederationNotification();
		$notification->setMessage('SHARE_UNSHARED',
			'file',
			$remoteId,
			[
				'sharedSecret' => $token,
				'message' => 'file is no longer shared with you'
			]
		);

		return $notification;
	}

	/**
	 * @return int|null status of the response, null if there is none
	 */
	private function sendLegacyWithdrawal(string $remote, string $remoteId, string $token): ?int {
		try {
			return $this->federationProviderManager
				->sendCloudNotification($remote, $this->getUnshareNotification($remoteId, $token))
				->getStatusCode();
		} catch (\Exception $e) {
			$this->logger->info('Share withdrawal could not be delivered', ['app' => 'federatedfilesharing', 'exception' => $e]);
			return null;
		}
	}

	/**
	 * There is only the standard notification for this. A server which refuses
	 * it keeps reading the permissions from our WebDAV endpoint.
	 *
	 * @return bool|null null if there is nothing left to retry
	 */
	private function deliverPermissionChange(string $remote, string $shareId, string $token, array $data, int $try): ?bool {
		// "write" would also grant deleting. A shared file is never creatable or deletable over WebDAV.
		$permissions = [];
		$names = [
			Constants::PERMISSION_READ => 'read',
			Constants::PERMISSION_UPDATE => 'update',
			Constants::PERMISSION_SHARE => 'share',
		];
		foreach ($names as $bit => $name) {
			if ((int)$data['permissions'] & $bit) {
				$permissions[] = $name;
			}
		}
		if ($permissions === []) {
			return null;
		}

		$outcome = $this->sendStandardNotification(rtrim($remote, '/'), 'SHARE_CHANGE_PERMISSION', [
			'message' => 'permissions of the share changed',
			'file' => ['providerId' => $shareId, 'permissions' => $permissions],
		]);
		if ($outcome === self::NOTIFICATION_RECEIVED) {
			return true;
		}
		if ($outcome === self::NOTIFICATION_REJECTED || $outcome === self::NOTIFICATION_UNSUPPORTED) {
			return null;
		}

		// only the first attempt adds a job, which then re-adds itself
		if ($try === 0) {
			$this->addRetryJob($remote, $shareId, $token, 'permission_change', $data, $try);
		}
		return false;
	}

	/**
	 * Send SHARE_UNSHARED with senderDomain, without the legacy providerId and sharedSecret
	 *
	 * @return self::NOTIFICATION_*
	 */
	private function sendWithdrawal(string $remote, string $remoteId): string {
		return $this->sendStandardNotification($remote, 'SHARE_UNSHARED', [
			'message' => 'file is no longer shared with you',
			'file' => ['providerId' => $remoteId],
		]);
	}

	/**
	 * @return self::NOTIFICATION_*
	 */
	private function sendStandardNotification(string $remote, string $type, array $content): string {
		if ($this->appConfig->getValueBool('core', OCMSignatoryManager::APPCONFIG_SIGN_DISABLED, lazy: true)) {
			return self::NOTIFICATION_NOT_SENT;
		}

		if ($this->addressHandler->urlContainProtocol($remote) === false) {
			$remote = 'https://' . $remote;
		}

		try {
			if (!$this->ocmDiscoveryService->discover($remote)->isEnabled()) {
				return self::NOTIFICATION_NOT_SENT;
			}
			$senderDomain = $this->signatureManager->extractIdentityFromUri($this->signatoryManager->getLocalSignatory()->getKeyId());
		} catch (\Exception $e) {
			$this->logger->debug('Could not prepare ' . $type . ' notification', ['app' => 'federatedfilesharing', 'exception' => $e]);
			return self::NOTIFICATION_NOT_SENT;
		}

		$notification = new SenderDomainAwareCloudFederationNotification($senderDomain);
		$notification->setMessage($type, self::RESOURCE_TYPE, '', $content);

		try {
			$status = $this->federationProviderManager->sendCloudNotification($remote, $notification)->getStatusCode();
		} catch (\Exception $e) {
			$this->logger->info($type . ' notification could not be delivered', ['app' => 'federatedfilesharing', 'exception' => $e]);
			return self::NOTIFICATION_UNKNOWN;
		}

		if ($status >= 200 && $status < 300) {
			return self::NOTIFICATION_RECEIVED;
		}
		if ($status === Http::STATUS_NOT_IMPLEMENTED) {
			return self::NOTIFICATION_UNSUPPORTED;
		}
		if ($status >= 400 && $status < 500
			&& $status !== Http::STATUS_REQUEST_TIMEOUT
			&& $status !== Http::STATUS_TOO_MANY_REQUESTS) {
			$this->logger->warning($type . ' notification was rejected with status ' . $status, ['app' => 'federatedfilesharing']);
			return self::NOTIFICATION_REJECTED;
		}
		return self::NOTIFICATION_UNKNOWN;
	}

	/**
	 * return current timestamp
	 *
	 * @return int
	 */
	protected function getTimestamp() {
		return time();
	}

	/**
	 * try http post with the given protocol, if no protocol is given we pick
	 * the secure one (https)
	 *
	 * @param string $remoteDomain
	 * @param string $urlSuffix
	 * @param array $fields post parameters
	 * @param string $action define the action (possible values: share, reshare, accept, decline, unshare, revoke, permissions)
	 * @return array
	 * @throws \Exception
	 */
	protected function tryHttpPostToShareEndpoint($remoteDomain, $urlSuffix, array $fields, $action = 'share') {
		if ($this->addressHandler->urlContainProtocol($remoteDomain) === false) {
			$remoteDomain = 'https://' . $remoteDomain;
		}

		$result = [
			'success' => false,
			'result' => '',
		];

		// if possible we use the new OCM API
		$ocmResult = $this->tryOCMEndPoint($remoteDomain, $fields, $action);
		if (is_array($ocmResult)) {
			$result['success'] = true;
			$result['result'] = json_encode([
				'ocs' => ['meta' => ['statuscode' => 200]]]);
			return $result;
		}

		if ($action === 'share') {
			unset($fields['permissions']);
		}

		return $this->tryLegacyEndPoint($remoteDomain, $urlSuffix, $fields);
	}

	/**
	 * try old federated sharing API if the OCM api doesn't work
	 *
	 * @param $remoteDomain
	 * @param $urlSuffix
	 * @param array $fields
	 * @return mixed
	 * @throws \Exception
	 */
	protected function tryLegacyEndPoint($remoteDomain, $urlSuffix, array $fields) {
		$result = [
			'success' => false,
			'result' => '',
		];

		// Fall back to old API
		$client = $this->httpClientService->newClient();
		$federationEndpoints = $this->discoveryService->discover($remoteDomain, 'FEDERATED_SHARING');
		$endpoint = $federationEndpoints['share'] ?? '/ocs/v2.php/cloud/shares';
		try {
			$response = $client->post($remoteDomain . $endpoint . $urlSuffix . '?format=' . self::RESPONSE_FORMAT, [
				'body' => $fields,
				'timeout' => 10,
				'connect_timeout' => 10,
			]);
			$result['result'] = $response->getBody();
			$result['success'] = true;
		} catch (\Exception $e) {
			// if flat re-sharing is not supported by the remote server
			// we re-throw the exception and fall back to the old behaviour.
			// (flat re-shares has been introduced in Nextcloud 9.1)
			if ($e->getCode() === Http::STATUS_INTERNAL_SERVER_ERROR) {
				throw $e;
			}
		}

		return $result;
	}

	/**
	 * send action regarding federated sharing to the remote server using the OCM API
	 *
	 * @param $remoteDomain
	 * @param $fields
	 * @param $action
	 *
	 * @return array|false
	 */
	protected function tryOCMEndPoint($remoteDomain, $fields, $action) {
		switch ($action) {
			case 'share':
				$share = $this->cloudFederationFactory->getCloudFederationShare(
					$fields['shareWith'] . '@' . $remoteDomain,
					$fields['name'],
					'',
					$fields['remoteId'],
					$fields['ownerFederatedId'],
					$fields['owner'],
					$fields['sharedByFederatedId'],
					$fields['sharedBy'],
					$fields['token'],
					$fields['shareType'],
					self::RESOURCE_TYPE,
					$fields['permissions']
				);
				return $this->federationProviderManager->sendShare($share);
			case 'reshare':
				// ask owner to reshare a file
				$notification = $this->cloudFederationFactory->getCloudFederationNotification();
				$notification->setMessage('REQUEST_RESHARE',
					'file',
					$fields['remoteId'],
					[
						'sharedSecret' => $fields['token'],
						'shareWith' => $fields['shareWith'],
						'senderId' => $fields['localId'],
						'shareType' => $fields['shareType'],
						'message' => 'Ask owner to reshare the file'
					]
				);
				return $this->federationProviderManager->sendNotification($remoteDomain, $notification);
			case 'unshare':
				//owner unshares the file from the recipient again
				$notification = $this->getUnshareNotification($fields['remoteId'], $fields['token']);
				return $this->federationProviderManager->sendNotification($remoteDomain, $notification);
			case 'reshare_undo':
				// if a reshare was unshared we send the information to the initiator/owner
				$notification = $this->cloudFederationFactory->getCloudFederationNotification();
				$notification->setMessage('RESHARE_UNDO',
					'file',
					$fields['remoteId'],
					[
						'sharedSecret' => $fields['token'],
						'message' => 'reshare was revoked'
					]
				);
				return $this->federationProviderManager->sendNotification($remoteDomain, $notification);
		}

		return false;
	}
}
