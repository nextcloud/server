<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Tests;

use OC\Federation\CloudId;
use OC\Share20\Share;
use OCA\FederatedFileSharing\AddressHandler;
use OCA\FederatedFileSharing\BackgroundJob\RetryJob;
use OCA\FederatedFileSharing\FederatedShareProvider;
use OCA\FederatedFileSharing\Notifications;
use OCA\FederatedFileSharing\OCM\CloudFederationProviderFiles;
use OCA\FederatedFileSharing\TokenHandler;
use OCA\Files_Sharing\External\ExternalShare;
use OCA\Files_Sharing\External\ExternalShareMapper;
use OCA\Files_Sharing\External\Storage as ExternalStorage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Constants;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationNotification;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudIdManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\GlobalScale\IConfig as GlobalScaleConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

#[Group(name: 'DB')]
class ThirdPartySharingTest extends \Test\TestCase {
	private const KEY = 'federated_third_party_sharing_enabled';

	private IDBConnection $db;
	private Notifications&MockObject $notifications;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->notifications = $this->createMock(Notifications::class);
	}

	protected function tearDown(): void {
		foreach (['share', 'share_external', 'federated_reshares'] as $table) {
			$this->db->getQueryBuilder()->delete($table)->executeStatement();
		}
		parent::tearDown();
	}

	public static function dataGlobalScale(): array {
		return [
			[false, 'yes', true],
			[false, 'no', false],
			[true, 'yes', true],
			[true, 'no', false],
		];
	}

	#[DataProvider(methodName: 'dataGlobalScale')]
	public function testSavedPreferenceAppliesWithAndWithoutInternalOnlyFederation(bool $internalOnly, string $stored, bool $expected): void {
		$gsConfig = $this->createMock(GlobalScaleConfig::class);
		$gsConfig->method('onlyInternalFederation')->willReturn($internalOnly);

		$this->assertSame($expected, $this->provider($stored, $gsConfig)->isThirdPartySharingEnabled());
	}

	public static function dataReceivedNodes(): array {
		return [
			'root of a received share' => [''],
			'item inside a received share' => ['child.txt'],
		];
	}

	#[DataProvider(methodName: 'dataReceivedNodes')]
	public function testIntermediaryRefusesToReshareWhenOff(string $internalPath): void {
		$this->notifications->expects($this->never())->method('requestReShare');
		$this->notifications->expects($this->never())->method('sendRemoteShare');

		try {
			$this->provider('no')->create($this->newShare(true, $internalPath));
			$this->fail('The reshare was created');
		} catch (\Exception $e) {
			$this->assertSame('Resharing files received from another server is not allowed on this server', $e->getMessage());
		}
		$this->assertSame(0, $this->countShares());
	}

	public static function dataLocalNodes(): array {
		return [
			'local file' => [false],
			'local file where a received share is also recorded' => [true],
		];
	}

	#[DataProvider(methodName: 'dataLocalNodes')]
	public function testDirectShareStillWorksWhenOff(bool $sameNameReceived): void {
		if ($sameNameReceived) {
			$this->addReceivedShare('10');
		}
		$this->notifications->expects($this->never())->method('requestReShare');
		$this->notifications->expects($this->once())->method('sendRemoteShare')->willReturn(true);

		$this->provider('no')->create($this->newShare(false));

		$this->assertSame(1, $this->countShares());
	}

	public static function dataRemoteIds(): array {
		return [
			'numeric' => ['10'],
			'opaque' => ['7f3a-opaque_id'],
			'zero' => ['0'],
		];
	}

	#[DataProvider(methodName: 'dataRemoteIds')]
	public function testReshareKeepsTheRemoteIdAsString(string $remoteId): void {
		$this->addReceivedShare($remoteId);
		$this->notifications->expects($this->never())->method('sendRemoteShare');
		$this->notifications->expects($this->once())
			->method('requestReShare')
			->with('refresh', $this->identicalTo($remoteId))
			->willReturn(['new-token', '20']);

		$this->provider('yes')->create($this->newShare(true));
	}

	public function testMountedPublicLinkWithoutRemoteIdIsSharedDirectly(): void {
		$this->addReceivedShare('');
		$this->notifications->expects($this->never())->method('requestReShare');
		$this->notifications->expects($this->once())->method('sendRemoteShare')->willReturn(true);

		$this->provider('yes')->create($this->newShare(true));
	}

	/**
	 * A mounted public link has no remote ID but its content still lives on another server.
	 */
	public function testMountedPublicLinkCannotBeSharedOnWhenOff(): void {
		$this->addReceivedShare('');
		$this->notifications->expects($this->never())->method('requestReShare');
		$this->notifications->expects($this->never())->method('sendRemoteShare');
		$this->expectExceptionMessage('Resharing files received from another server is not allowed on this server');

		$this->provider('no')->create($this->newShare(true));
	}

	/**
	 * The owner of a received folder is not asked about an item inside it,
	 * so only this server's preference applies to such a share.
	 */
	public function testItemInsideReceivedShareIsSharedWithoutAskingTheOwner(): void {
		$this->addReceivedShare('10');
		$this->notifications->expects($this->never())->method('requestReShare');
		$this->notifications->expects($this->once())->method('sendRemoteShare')->willReturn(true);

		$this->provider('yes')->create($this->newShare(true, 'child.txt'));
	}

	public static function dataOwnerPreference(): array {
		return [[true], [false]];
	}

	#[DataProvider(methodName: 'dataOwnerPreference')]
	public function testOwnerAnswersReshareRequest(bool $enabled): void {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_REMOTE);
		$share->method('getToken')->willReturn('token');
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$share->method('getId')->willReturn('21');
		$share->method('getShareOwner')->willReturn('alice');
		$share->method('getSharedWith')->willReturn('bob@https://middle.test');

		$provider = $this->createMock(FederatedShareProvider::class);
		$provider->method('isThirdPartySharingEnabled')->willReturn($enabled);
		$provider->method('getShareById')->willReturn($share);
		$provider->expects($enabled ? $this->once() : $this->never())->method('create')->willReturn($share);
		$provider->expects($enabled ? $this->once() : $this->never())->method('storeRemoteId');

		$addressHandler = $this->createMock(AddressHandler::class);
		$addressHandler->method('splitUserRemote')->willReturn(['carol', 'https://third.test']);
		$addressHandler->method('generateRemoteURL')->willReturn('https://owner.test');
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnArgument(2);

		if (!$enabled) {
			$this->expectException(ProviderCouldNotAddShareException::class);
		}
		$result = $this->receiver($provider, [AddressHandler::class => $addressHandler, IConfig::class => $config])
			->notificationReceived('REQUEST_RESHARE', '11', [
				'sharedSecret' => 'token',
				'shareWith' => 'carol@https://third.test',
				'senderId' => '5',
			]);

		$this->assertSame(['token' => 'token', 'providerId' => '21'], $result);
	}

	public static function dataCleanup(): array {
		return [
			'off at the intermediary' => ['no', 'yes'],
			'off at the owner' => ['yes', 'no'],
		];
	}

	/**
	 * The intermediary removes an existing reshare and the OCM notice
	 * is handled by the owner's provider.
	 */
	#[DataProvider(methodName: 'dataCleanup')]
	public function testExistingReshareCanBeRemoved(string $intermediary, string $owner): void {
		[$intermediaryShare, $ownerShareId, $unrelatedId] = $this->existingReshare();
		$ownerProvider = $this->provider($owner);
		$notifications = $this->realNotifications($this->receiver($ownerProvider), $this->createMock(IJobList::class));

		$this->provider($intermediary, null, $notifications)->delete($intermediaryShare);

		$this->assertShareGone($ownerProvider, $ownerShareId);
		$this->assertShareGone($ownerProvider, $intermediaryShare->getId());
		$this->assertSame($unrelatedId, $ownerProvider->getShareById($unrelatedId)->getId());
	}

	public function testRemovalQueuedWhileOnIsDeliveredAfterTurningOff(): void {
		[, $ownerShareId, $unrelatedId] = $this->existingReshare();
		$stored = 'yes';
		$ownerProvider = $this->provider(function () use (&$stored): string {
			return $stored;
		});
		$online = false;
		$queued = null;
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')
			->willReturnCallback(function (string $job, array $argument) use (&$queued): void {
				$queued = $argument;
			});
		$notifications = $this->realNotifications($this->receiver($ownerProvider), $jobList, $online);

		$notifications->sendRevokeShare('https://owner.test', $ownerShareId, 'owner-token');
		$this->assertNotNull($queued);
		$this->assertSame($ownerShareId, $ownerProvider->getShareById($ownerShareId)->getId());

		$stored = 'no';
		$online = true;
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(time() + 3600);
		$job = new RetryJob($notifications, $time);
		$job->setArgument($queued);
		$job->start($jobList);

		$this->assertFalse($ownerProvider->isThirdPartySharingEnabled());
		$this->assertShareGone($ownerProvider, $ownerShareId);
		$this->assertSame($unrelatedId, $ownerProvider->getShareById($unrelatedId)->getId());
	}

	private function provider(string|\Closure $stored, ?GlobalScaleConfig $gsConfig = null, ?Notifications $notifications = null): FederatedShareProvider {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnArgument(2);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(function (string $app, string $key, string $default) use ($stored): string {
				if ($key !== self::KEY) {
					return $default;
				}
				return $stored instanceof \Closure ? $stored() : $stored;
			});

		$addressHandler = $this->createMock(AddressHandler::class);
		$addressHandler->method('generateRemoteURL')->willReturn('https://local.test');
		$addressHandler->method('splitUserRemote')->willReturnCallback(
			fn (string $id): array => explode('@', $id, 2),
		);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturnCallback(fn (string $uid): bool => !str_contains($uid, '@'));
		$cloudIdManager = $this->createMock(ICloudIdManager::class);
		$cloudIdManager->method('resolveCloudId')
			->willReturn(new CloudId('carol@https://third.test', 'carol', 'https://third.test', 'Carol'));
		$cloudIdManager->method('getCloudId')
			->willReturn(new CloudId('alice@https://owner.test', 'alice', 'https://owner.test', 'Alice'));
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$tokenHandler = $this->createMock(TokenHandler::class);
		$tokenHandler->method('generateToken')->willReturn('direct-token');

		return new FederatedShareProvider(
			$this->db,
			$addressHandler,
			$notifications ?? $this->notifications,
			$tokenHandler,
			$l,
			$this->createMock(IRootFolder::class),
			$config,
			$userManager,
			$cloudIdManager,
			$gsConfig ?? $this->createMock(GlobalScaleConfig::class),
			$this->createMock(ICloudFederationProviderManager::class),
			new NullLogger(),
			$appConfig,
		);
	}

	private function newShare(bool $received, string $internalPath = ''): IShare {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnCallback(fn (string $class): bool => $received && $class === ExternalStorage::class);
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getMountPoint')->willReturn('/bob/files/Received/');
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('Received');
		$node->method('getInternalPath')->willReturn($internalPath);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getMountPoint')->willReturn($mount);

		$share = new Share($this->createMock(IRootFolder::class), $this->createMock(IUserManager::class));
		$share->setSharedWith('carol@https://third.test')
			->setShareOwner('bob')
			->setSharedBy('bob')
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node);
		return $share;
	}

	private function addReceivedShare(string $remoteId): void {
		$share = new ExternalShare();
		$share->generateId();
		$share->setShareType(IShare::TYPE_USER);
		$share->setRemote('https://owner.test');
		$share->setRemoteId($remoteId);
		$share->setRefreshToken('refresh');
		$share->setName('Received');
		$share->setOwner('alice');
		$share->setUser('bob');
		$share->setMountpoint('/Received');
		$share->setAccepted(1);
		Server::get(ExternalShareMapper::class)->insert($share);
	}

	private function insertShare(string $owner, string $initiator, string $shareWith, string $token): string {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('share')->values([
			'share_type' => $qb->createNamedParameter(IShare::TYPE_REMOTE),
			'uid_owner' => $qb->createNamedParameter($owner),
			'uid_initiator' => $qb->createNamedParameter($initiator),
			'share_with' => $qb->createNamedParameter($shareWith),
			'token' => $qb->createNamedParameter($token),
			'item_type' => $qb->createNamedParameter('file'),
			'item_source' => $qb->createNamedParameter('42'),
			'file_source' => $qb->createNamedParameter(42),
			'file_target' => $qb->createNamedParameter(''),
			'permissions' => $qb->createNamedParameter(Constants::PERMISSION_READ),
			'stime' => $qb->createNamedParameter(time()),
		]);
		$qb->executeStatement();
		return (string)$qb->getLastInsertId();
	}

	/**
	 * @return array{IShare, string, string} the intermediary's reshare, the owner's
	 *                                       grant for it and an unrelated grant
	 */
	private function existingReshare(): array {
		$ownerShareId = $this->insertShare('alice', 'bob@https://middle.test', 'carol@https://third.test', 'owner-token');
		$intermediaryId = $this->insertShare('alice@https://owner.test', 'bob', 'carol@https://third.test', 'owner-token');
		$unrelatedId = $this->insertShare('alice', 'alice', 'dave@https://other.test', 'other-token');
		$provider = $this->provider('yes');
		$provider->storeRemoteId($intermediaryId, $ownerShareId);

		return [$provider->getShareById($intermediaryId), $ownerShareId, $unrelatedId];
	}

	/**
	 * Real notification sender whose OCM requests to the owner are handled by $receiver.
	 * Everything else, including the legacy HTTP fallback, fails.
	 */
	private function realNotifications(CloudFederationProviderFiles $receiver, IJobList $jobList, bool &$online = true): Notifications {
		$manager = $this->createMock(ICloudFederationProviderManager::class);
		$manager->method('sendNotification')->willReturnCallback(
			function (string $remote, ICloudFederationNotification $notification) use ($receiver, &$online): array|false {
				$message = $notification->getMessage();
				if (!$online || $message['notificationType'] !== 'RESHARE_UNDO') {
					return false;
				}
				return $receiver->notificationReceived($message['notificationType'], (string)$message['providerId'], $message['notification']);
			},
		);
		$addressHandler = $this->createMock(AddressHandler::class);
		$addressHandler->method('urlContainProtocol')->willReturn(true);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new \Exception('unreachable'));
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		return $this->instance(Notifications::class, [
			AddressHandler::class => $addressHandler,
			IClientService::class => $clientService,
			IJobList::class => $jobList,
			ICloudFederationProviderManager::class => $manager,
			ICloudFederationFactory::class => Server::get(ICloudFederationFactory::class),
			LoggerInterface::class => new NullLogger(),
		]);
	}

	private function receiver(FederatedShareProvider $provider, array $services = []): CloudFederationProviderFiles {
		return $this->instance(CloudFederationProviderFiles::class, [FederatedShareProvider::class => $provider] + $services);
	}

	/**
	 * Creates $class with the given services and a mock for every other dependency.
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	private function instance(string $class, array $services): object {
		$arguments = [];
		foreach ((new \ReflectionClass($class))->getConstructor()->getParameters() as $parameter) {
			$type = $parameter->getType()->getName();
			$arguments[] = $services[$type] ?? $this->createMock($type);
		}
		return new $class(...$arguments);
	}

	private function countShares(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('share');
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function assertShareGone(FederatedShareProvider $provider, string $id): void {
		try {
			$provider->getShareById($id);
			$this->fail('Share ' . $id . ' still exists');
		} catch (ShareNotFound) {
			$this->addToAssertionCount(1);
		}
	}
}
