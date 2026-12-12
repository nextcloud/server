<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Tests\OCM;

use OC\Federation\CloudFederationShare;
use OCA\CloudFederationAPI\Config;
use OCA\CloudFederationAPI\Controller\RequestHandlerController;
use OCA\FederatedFileSharing\OCM\CloudFederationProviderFiles;
use OCA\Files_Sharing\External\ExternalShare;
use OCA\Files_Sharing\External\ExternalShareMapper;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\Exceptions\ActionNotSupportedException;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudIdManager;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Server;
use OCP\Share\Exceptions\ShareNotFound;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Creates received shares through the provider and withdraws them again
 */
#[Group(name: 'DB')]
class CloudFederationProviderFilesWithdrawalTest extends TestCase {
	private CloudFederationProviderFiles $provider;
	private ExternalShareMapper $mapper;
	private IUser $user;
	private IGroup $group;

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = Server::get(ExternalShareMapper::class);
		$this->mapper->deleteAll();
		$this->user = Server::get(IUserManager::class)->createUser('ocm-recipient', 'ocm-recipient-password');
		$this->group = Server::get(IGroupManager::class)->createGroup('ocm-recipients');
		$this->group->addUser($this->user);
		$discoveryService = $this->createMock(IOCMDiscoveryService::class);
		$discoveryService->method('discover')->willThrowException(new OCMProviderException('no network in tests'));
		$this->overwriteService(IOCMDiscoveryService::class, $discoveryService);
		$this->provider = Server::get(CloudFederationProviderFiles::class);
	}

	protected function tearDown(): void {
		$this->mapper->deleteAll();
		$this->group->delete();
		$this->user->delete();
		$this->restoreService(IOCMDiscoveryService::class);
		parent::tearDown();
	}

	private function buildShare(string $host, string $providerId, string $token, string $resourceType = 'file', string $shareType = 'user'): ICloudFederationShare {
		$share = new CloudFederationShare(
			'ocm-recipient@local.example',
			$token,
			'',
			$providerId,
			'owner@' . $host,
			'Owner',
			'owner@' . $host,
			'Owner',
			$shareType,
			$resourceType,
			$token,
		);
		$share->setShareWith($shareType === 'group' ? $this->group->getGID() : $this->user->getUID());
		return $share;
	}

	private function receive(string $issuer, string $providerId, string $token, string $resourceType = 'file', string $shareType = 'user'): string {
		return $this->provider->verifiedShareReceived($this->buildShare($issuer, $providerId, $token, $resourceType, $shareType), $issuer);
	}

	private function withdraw(string $issuer, string $providerId, string $resourceType = 'file', ?string $shareType = null): void {
		$this->provider->verifiedResourceNotificationReceived('SHARE_UNSHARED', $resourceType, ['file' => ['providerId' => $providerId]], $issuer, $shareType);
	}

	/**
	 * @return list<string> sorted tokens of all stored shares
	 */
	private function storedTokens(): array {
		$tokens = array_map(
			static fn (ExternalShare $share): string => $share->getRefreshToken(),
			iterator_to_array($this->mapper->getAllShares(), false),
		);
		sort($tokens);
		return $tokens;
	}

	#[TestWith(['file'])]
	#[TestWith(['folder'])]
	public function testWithdrawRemovesOnlyTheMatchingShare(string $resourceType): void {
		$id = $this->receive('a.example', '0', 'target', $resourceType);
		$this->receive('a.example', '00', 'other-id', $resourceType);
		$this->receive('b.example', '0', 'other-issuer', $resourceType);

		$stored = $this->mapper->getById($id);
		$this->assertSame(['a.example', $resourceType, '0'], [$stored->getOcmIssuer(), $stored->getOcmResourceType(), $stored->getRemoteId()]);

		$this->withdraw('a.example', '0', $resourceType);

		$this->assertSame(['other-id', 'other-issuer'], $this->storedTokens());
	}

	#[TestWith(['Cloud.Example:8443', 'cloud.example:8443'])]
	#[TestWith(['cloud.example:8443', 'CLOUD.EXAMPLE:8443'])]
	public function testIssuerIsComparedWithoutCase(string $offeredBy, string $withdrawnBy): void {
		$id = $this->receive($offeredBy, 'Ab', 'target');
		$this->receive($offeredBy, 'ab', 'other-id');
		$this->assertSame($offeredBy, $this->mapper->getById($id)->getOcmIssuer());
		$this->receive('cloud.example:9443', 'Ab', 'other-port');
		$this->receive('cloud.example', 'Ab', 'no-port');

		$this->withdraw($withdrawnBy, 'Ab');

		$this->assertSame(['no-port', 'other-id', 'other-port'], $this->storedTokens());
	}

	#[TestWith(['cloud.example', 'cloud.example:443'])]
	#[TestWith(['cloud.example:443', 'cloud.example'])]
	public function testDefaultPortIsNotInferred(string $withdrawnBy, string $other): void {
		$this->receive($withdrawnBy, '12', 'target');
		$this->receive($other, '12', 'other-address');

		$this->withdraw($withdrawnBy, '12');

		$this->assertSame(['other-address'], $this->storedTokens());
	}

	/**
	 * A share without recorded issuer only concerns notifications from its own server
	 */
	#[TestWith(['other.example:8443', Http::STATUS_CREATED])]
	#[TestWith(['cloud.example:9443', Http::STATUS_CREATED])]
	#[TestWith(['cloud.example', Http::STATUS_CREATED])]
	#[TestWith(['cloud.example:8443', Http::STATUS_NOT_IMPLEMENTED])]
	public function testShareWithoutRecordedIssuer(string $sender, int $status): void {
		$this->provider->shareReceived($this->buildShare('Cloud.Example:8443', '12', 'target'));

		$response = $this->buildController($sender)->receiveNotification('SHARE_UNSHARED', 'file', null, ['file' => ['providerId' => '12']], $sender, null);

		$this->assertSame($status, $response->getStatus());
		$this->assertFalse($response->isThrottled());
		$this->assertSame(['target'], $this->storedTokens());
	}

	#[TestWith(['folder', null])]
	#[TestWith(['file', 'group'])]
	public function testWithdrawRequiresMatchingTypes(string $resourceType, ?string $shareType): void {
		$this->receive('a.example', '12', 'target');

		try {
			$this->withdraw('a.example', '12', $resourceType, $shareType);
			$this->fail('Expected ShareNotFound');
		} catch (ShareNotFound) {
		}

		$this->assertSame(['target'], $this->storedTokens());
		$this->withdraw('a.example', '12', 'file', 'user');
		$this->assertSame([], $this->storedTokens());
	}

	/**
	 * Controller using this provider, for requests signed by $origin
	 */
	private function buildController(string $origin): RequestHandlerController {
		$signedRequest = $this->createMock(IIncomingSignedRequest::class);
		$signedRequest->method('getOrigin')->willReturn($origin);
		$discoveryService = $this->createMock(IOCMDiscoveryService::class);
		$discoveryService->method('getIncomingSignedRequestFromDomain')->willReturn($signedRequest);
		$providerManager = $this->createMock(ICloudFederationProviderManager::class);
		$providerManager->method('getCloudFederationProvider')->willReturn($this->provider);
		return new RequestHandlerController(
			'cloud_federation_api',
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			Server::get(IUserManager::class),
			Server::get(IGroupManager::class),
			Server::get(IURLGenerator::class),
			$providerManager,
			Server::get(Config::class),
			$this->createMock(IEventDispatcher::class),
			Server::get(IAppConfig::class),
			Server::get(ICloudFederationFactory::class),
			Server::get(ICloudIdManager::class),
			$discoveryService,
		);
	}

	public function testNotificationWithoutLegacyFields(): void {
		$this->receive('a.example', '12', 'target');
		$this->receive('a.example', '13', 'other-id');
		$this->receive('b.example', '12', 'other-issuer');

		$response = $this->buildController('a.example')->receiveNotification('SHARE_UNSHARED', 'file', null, ['file' => ['providerId' => '12']], 'a.example', null);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['other-id', 'other-issuer'], $this->storedTokens());
	}

	/**
	 * The notification carries providerId and sharedSecret for older servers. The
	 * share is selected by issuer, file.providerId and resourceType only: both
	 * recipients of this ID are removed, not just the one the secret belongs to.
	 */
	public function testLegacyFieldsDoNotSelectTheShare(): void {
		$this->receive('a.example', '12', 'user-secret');
		$this->receive('a.example', '12', 'group-secret', 'file', 'group');
		$this->receive('a.example', '13', 'other-id');

		$response = $this->buildController('a.example')->receiveNotification('SHARE_UNSHARED', 'file', '12', ['sharedSecret' => 'user-secret', 'file' => ['providerId' => '12']], 'a.example', null);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['other-id'], $this->storedTokens());
	}

	public function testRepeatedWithdrawalThroughController(): void {
		$this->receive('a.example', '12', 'target');
		$this->receive('a.example', '13', 'other-id');
		$controller = $this->buildController('a.example');
		$payload = ['sharedSecret' => 'target', 'file' => ['providerId' => '12']];

		foreach (['first delivery', 'repeated delivery'] as $delivery) {
			$response = $controller->receiveNotification('SHARE_UNSHARED', 'file', '12', $payload, 'a.example', null);

			$this->assertSame(Http::STATUS_CREATED, $response->getStatus(), $delivery);
			$this->assertFalse($response->isThrottled(), $delivery);
			$this->assertSame(['other-id'], $this->storedTokens(), $delivery);
		}
	}

	public function testWithdrawRemovesGroupShareWithMemberEntries(): void {
		$id = $this->receive('a.example', '12', 'target', 'file', 'group');
		$parent = $this->mapper->getById($id);
		$member = $parent->clone();
		$member->generateId();
		$member->setParent($id);
		$member->setUser($this->user->getUID());
		$member->setMountpoint('/target');
		$this->mapper->insert($member);
		$this->receive('a.example', '13', 'other-id', 'file', 'group');

		$this->withdraw('a.example', '12', 'file', 'group');

		$this->assertSame(['other-id'], $this->storedTokens());
	}

	#[TestWith(['0'])]
	#[TestWith(['12'])]
	public function testShareWithoutRecordedIssuerNeedsLegacyWithdrawal(string $providerId): void {
		$this->provider->shareReceived($this->buildShare('a.example', $providerId, 'target'));
		$this->receive('a.example', '13', 'other-id');

		try {
			$this->withdraw('a.example', $providerId);
			$this->fail('Expected ActionNotSupportedException');
		} catch (ActionNotSupportedException) {
		}
		$this->assertSame(['other-id', 'target'], $this->storedTokens());

		$this->provider->notificationReceived('SHARE_UNSHARED', $providerId, ['sharedSecret' => 'target']);

		$this->assertSame(['other-id'], $this->storedTokens());
	}

	#[TestWith(['SHARE_UNSHARED'])]
	#[TestWith(['SHARE_CHANGE_PERMISSION'])]
	public function testShareStateNotificationWithoutProviderId(string $notificationType): void {
		$this->expectException(BadRequestException::class);
		$this->provider->verifiedResourceNotificationReceived($notificationType, 'file', [], 'a.example', null);
	}

	/**
	 * File members sent next to providerId, then the expected status
	 */
	#[TestWith([['permissions' => ['read']], Http::STATUS_CREATED])]
	#[TestWith([['permissions' => ['read', 'update']], Http::STATUS_CREATED])]
	#[TestWith([['permissions' => ['read', 'write', 'share']], Http::STATUS_CREATED])]
	#[TestWith([[], Http::STATUS_CREATED])]
	#[TestWith([['permissions' => []], Http::STATUS_NOT_IMPLEMENTED])]
	#[TestWith([['permissions' => ['view']], Http::STATUS_NOT_IMPLEMENTED])]
	#[TestWith([['permissions' => null], Http::STATUS_BAD_REQUEST])]
	#[TestWith([['permissions' => 'read'], Http::STATUS_BAD_REQUEST])]
	#[TestWith([['permissions' => ['admin']], Http::STATUS_BAD_REQUEST])]
	#[TestWith([['permissions' => [1]], Http::STATUS_BAD_REQUEST])]
	#[TestWith([['permissions' => ['a' => 'read']], Http::STATUS_BAD_REQUEST])]
	public function testPermissionChange(array $file, int $status): void {
		$this->receive('a.example', '12', 'target');
		$this->receive('a.example', '13', 'other-id');

		$response = $this->buildController('a.example')->receiveNotification('SHARE_CHANGE_PERMISSION', 'file', null, ['file' => ['providerId' => '12'] + $file], 'a.example', null);

		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['other-id', 'target'], $this->storedTokens());
	}

	/**
	 * Another issuer or an unknown ID is acknowledged without effect
	 */
	#[TestWith(['b.example', '12'])]
	#[TestWith(['a.example', '14'])]
	public function testPermissionChangeOfUnknownShare(string $issuer, string $providerId): void {
		$this->receive('a.example', '12', 'target');

		$response = $this->buildController($issuer)->receiveNotification('SHARE_CHANGE_PERMISSION', 'file', null, ['file' => ['providerId' => $providerId, 'permissions' => ['read']]], $issuer, null);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['target'], $this->storedTokens());
	}

	#[TestWith(['folder', null])]
	#[TestWith(['file', 'group'])]
	public function testPermissionChangeRequiresMatchingTypes(string $resourceType, ?string $shareType): void {
		$this->receive('a.example', '12', 'target');

		$this->expectException(ShareNotFound::class);
		$this->provider->verifiedResourceNotificationReceived('SHARE_CHANGE_PERMISSION', $resourceType, ['file' => ['providerId' => '12']], 'a.example', $shareType);
	}

	#[TestWith(['folder', 'user'])]
	#[TestWith(['file', 'group'])]
	public function testPermissionChangeIsOnlySupportedForFilesOfUsers(string $resourceType, string $shareType): void {
		$this->receive('a.example', '12', 'target', $resourceType, $shareType);

		$this->expectException(ActionNotSupportedException::class);
		$this->provider->verifiedResourceNotificationReceived('SHARE_CHANGE_PERMISSION', $resourceType, ['file' => ['providerId' => '12']], 'a.example', $shareType);
	}

	public function testPermissionChangeWithUnknownShareType(): void {
		$this->expectException(BadRequestException::class);
		$this->provider->verifiedResourceNotificationReceived('SHARE_CHANGE_PERMISSION', 'file', ['file' => ['providerId' => '12']], 'a.example', 'circle');
	}

	public function testPermissionChangeOfShareWithoutRecordedIssuer(): void {
		$this->provider->shareReceived($this->buildShare('a.example', '12', 'target'));

		$this->expectException(ActionNotSupportedException::class);
		$this->provider->verifiedResourceNotificationReceived('SHARE_CHANGE_PERMISSION', 'file', ['file' => ['providerId' => '12']], 'a.example', null);
	}
}
