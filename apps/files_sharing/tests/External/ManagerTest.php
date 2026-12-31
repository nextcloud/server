<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\Tests\External;

use OC\Federation\CloudIdManager;
use OC\Files\Cache\Storage as StorageCache;
use OC\Files\Mount\MountPoint;
use OC\Files\SetupManagerFactory;
use OC\Files\Storage\StorageFactory;
use OC\Files\Storage\Temporary;
use OC\Share20\Exception\ProviderException;
use OCA\Files_Sharing\BackgroundJob\CleanupReSharesJob;
use OCA\Files_Sharing\External\ExternalShare;
use OCA\Files_Sharing\External\ExternalShareMapper;
use OCA\Files_Sharing\External\Manager;
use OCA\Files_Sharing\External\MountProvider;
use OCA\Files_Sharing\External\Storage;
use OCA\Files_Sharing\Tests\TestCase;
use OCP\BackgroundJob\IJobList;
use OCP\Contacts\IManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICacheFactory;
use OCP\ICertificateManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCS\IDiscoveryService;
use OCP\Server;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use OCP\Share\IShareProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\Traits\UserTrait;

/**
 * Class ManagerTest
 *
 *
 * @package OCA\Files_Sharing\Tests\External
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ManagerTest extends TestCase {
	use UserTrait;

	protected IUser $user;
	protected IGroup&MockObject $group1;
	protected IGroup&MockObject $group2;
	protected MountProvider $testMountProvider;
	protected IEventDispatcher&MockObject $eventDispatcher;
	protected LoggerInterface&MockObject $logger;
	protected \OC\Files\Mount\Manager $mountManager;
	protected IManager&MockObject $contactsManager;
	protected Manager&MockObject $manager;
	protected IClientService&MockObject $clientService;
	protected ICloudFederationProviderManager&MockObject $cloudFederationProviderManager;
	protected ICloudFederationFactory&MockObject $cloudFederationFactory;
	protected IGroupManager&MockObject $groupManager;
	protected IUserManager&MockObject $userManager;
	protected ISetupManager&MockObject $setupManagerEncTrait;
	protected ICertificateManager&MockObject $certificateManager;
	private IDiscoveryService&MockObject $discoveryService;
	private IOCMDiscoveryService&MockObject $ocmDiscoveryService;
	private ExternalShareMapper $externalShareMapper;
	private IConfig $config;
	private IJobList&MockObject $jobList;
	private CloudIdManager $cloudIdManager;
	private IShareManager&MockObject $reshareManager;
	private IProviderFactory&MockObject $shareProviderFactory;
	/** @var list<int> */
	private array $createdShareIds = [];
	/** @var list<int> */
	private array $createdStorageIds = [];

	protected function setUp(): void {
		parent::setUp();

		$this->discoveryService = $this->createMock(IDiscoveryService::class);
		$this->ocmDiscoveryService = $this->createMock(IOCMDiscoveryService::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->overwriteService(IDiscoveryService::class, $this->discoveryService);
		$this->overwriteService(IOCMDiscoveryService::class, $this->ocmDiscoveryService);
		$this->overwriteService(IClientService::class, $this->clientService);

		$this->user = $this->createUser($this->getUniqueID('user'), '');
		$this->mountManager = new \OC\Files\Mount\Manager($this->createMock(SetupManagerFactory::class));
		$this->cloudFederationProviderManager = $this->createMock(ICloudFederationProviderManager::class);
		$this->cloudFederationFactory = $this->createMock(ICloudFederationFactory::class);
		$this->config = $this->createMock(IConfig::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->setupManagerEncTrait = $this->createMock(ISetupManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getUserFolder')
			->willReturnCallback(function (string $userId): IUserFolder {
				$folder = $this->createMock(IUserFolder::class);
				$folder->method('get')
					->willReturn($folder);
				$folder->method('getNonExistingName')
					->willReturnCallback(fn (string $name): string => $name);
				return $folder;
			});

		$this->externalShareMapper = new ExternalShareMapper(Server::get(IDBConnection::class), $this->groupManager);

		$this->contactsManager = $this->createMock(IManager::class);
		// needed for MountProvider() initialization
		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$this->certificateManager = $this->createMock(ICertificateManager::class);

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->expects($this->never())->method('emergency');

		$this->cloudIdManager = new CloudIdManager(
			$this->createMock(ICacheFactory::class),
			$this->createMock(IEventDispatcher::class),
			$this->contactsManager,
			$this->createMock(IURLGenerator::class),
			$this->userManager,
		);
		$this->reshareManager = $this->createMock(IShareManager::class);
		$this->shareProviderFactory = $this->createMock(IProviderFactory::class);

		$this->manager = $this->createManager();

		$this->testMountProvider = new MountProvider(Server::get(IDBConnection::class), function () {
			return $this->manager;
		}, $this->cloudIdManager, $this->config);

		$this->group1 = $this->createMock(IGroup::class);
		$this->group1->expects($this->any())->method('getGID')->willReturn('group1');
		$this->group1->expects($this->any())->method('inGroup')->with($this->user)->willReturn(true);

		$this->group2 = $this->createMock(IGroup::class);
		$this->group2->expects($this->any())->method('getGID')->willReturn('group2');
		$this->group2->expects($this->any())->method('inGroup')->with($this->user)->willReturn(true);

		$this->userManager->expects($this->any())->method('get')->willReturn($this->user);
		$this->groupManager->expects($this->any())->method(('getUserGroups'))->willReturn([$this->group1, $this->group2]);
		$this->groupManager->expects($this->any())->method(('get'))
			->willReturnMap([
				['group1', $this->group1],
				['group2', $this->group2],
			]);
	}

	protected function tearDown(): void {
		$connection = Server::get(IDBConnection::class);

		// clear the share external table to avoid side effects
		$connection->getQueryBuilder()->delete('share_external')->executeStatement();

		$qb = $connection->getQueryBuilder();
		$qb->delete('share')
			->where($qb->expr()->in('id', $qb->createParameter('ids')));
		foreach (array_chunk($this->createdShareIds, IQueryBuilder::MAX_IN_PARAMETERS) as $ids) {
			$qb->setParameter('ids', $ids, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
		foreach ($this->createdStorageIds as $storageId) {
			StorageCache::removeFileCacheEntries($storageId);
		}
		$qb = $connection->getQueryBuilder();
		$qb->delete('storages')
			->where($qb->expr()->in('numeric_id', $qb->createNamedParameter($this->createdStorageIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		StorageCache::getGlobalCache()->clearCache();

		parent::tearDown();
	}

	private function createManager(): Manager&MockObject {
		return $this->getMockBuilder(Manager::class)
			->setConstructorArgs(
				[
					Server::get(IDBConnection::class),
					$this->mountManager,
					$this->clientService,
					Server::get(\OCP\Notification\IManager::class),
					$this->discoveryService,
					$this->cloudFederationProviderManager,
					$this->cloudFederationFactory,
					$this->groupManager,
					$this->eventDispatcher,
					$this->logger,
					$this->rootFolder,
					$this->setupManagerEncTrait,
					$this->externalShareMapper,
					$this->jobList,
					$this->cloudIdManager,
					$this->reshareManager,
					$this->shareProviderFactory,
				]
			)->onlyMethods(['tryOCMEndPoint'])->getMock();
	}

	private function setupMounts(): void {
		$this->clearMounts();
		$mounts = $this->testMountProvider->getMountsForUser($this->user, new StorageFactory());
		foreach ($mounts as $mount) {
			$this->mountManager->addMount($mount);
		}
	}

	private function clearMounts(): void {
		$this->mountManager->clear();
		$this->mountManager->addMount(new MountPoint(Temporary::class, '', []));
	}

	public function testAddUserShare(): void {
		$userShare = new ExternalShare();
		$userShare->generateId();
		$userShare->setRemote('http://localhost');
		$userShare->setRefreshToken('token1');
		$userShare->setPassword('');
		$userShare->setName('/SharedFolder');
		$userShare->setOwner('foobar');
		$userShare->setShareType(IShare::TYPE_USER);
		$userShare->setAccepted(IShare::STATUS_PENDING);
		$userShare->setRemoteId('2342');

		$this->doTestAddShare($userShare, $this->user);
	}

	public function testAddGroupShare(): void {
		$groupShare = new ExternalShare();
		$groupShare->generateId();
		$groupShare->setRemote('http://localhost');
		$groupShare->setOwner('foobar');
		$groupShare->setShareType(IShare::TYPE_GROUP);
		$groupShare->setAccepted(IShare::STATUS_PENDING);
		$groupShare->setRemoteId('2342');
		$groupShare->setRefreshToken('token1');
		$groupShare->setPassword('');
		$groupShare->setName('/SharedFolder');
		$this->doTestAddShare($groupShare, $this->group1, isGroup: true);
	}

	public function doTestAddShare(ExternalShare $shareData1, IUser|IGroup $userOrGroup, bool $isGroup = false): void {
		if ($isGroup) {
			$this->manager->expects($this->never())->method('tryOCMEndPoint')->willReturn(false);
		} else {
			$counter = self::atLeast(2);
			$this->manager->expects($counter)
				->method('tryOCMEndPoint')
				->willReturnCallback(function (ExternalShare $share, string $feedback) use ($counter): bool {
					$this->assertEquals($share->getRemote(), 'http://localhost');
					$this->assertEquals($share->getRemoteId(), '2342');
					if ($counter->numberOfInvocations() === 1) {
						$this->assertEquals('accept', $feedback);
						$this->assertEquals('token1', $share->getRefreshToken());
					} elseif ($counter->numberOfInvocations() === 2) {
						$this->assertEquals('decline', $feedback);
						$this->assertEquals('token3', $share->getRefreshToken());
					}
					return false;
				});
		}

		// Add a share for "user"
		$this->manager->addShare($shareData1, $userOrGroup);
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(1, $openShares);
		$this->assertExternalShareEntry($shareData1, $openShares[0], 1, '{{TemporaryMountPointName#' . $shareData1->getName() . '}}', $userOrGroup);

		$shareData2 = $shareData1->clone();
		$shareData2->setRefreshToken('token2');
		$shareData2->generateId();
		$shareData3 = $shareData1->clone();
		$shareData3->setRefreshToken('token3');
		$shareData3->generateId();

		$this->setupMounts();
		$this->assertNotMount('SharedFolder');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}');

		// Add a second share for "user" with the same name
		$this->manager->addShare($shareData2, $userOrGroup);
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(2, $openShares);
		$this->assertExternalShareEntry($shareData1, $openShares[0], 1, '{{TemporaryMountPointName#' . $shareData1->getName() . '}}', $userOrGroup);
		// New share falls back to "-1" appendix, because the name is already taken
		$this->assertExternalShareEntry($shareData2, $openShares[1], 2, '{{TemporaryMountPointName#' . $shareData2->getName() . '}}-1', $userOrGroup);

		$this->setupMounts();
		$this->assertNotMount('SharedFolder');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}-1');

		$newClientCalls = [];
		$this->clientService
			->method('newClient')
			->willReturnCallback(function () use (&$newClientCalls): IClient {
				if (!empty($newClientCalls)) {
					return array_shift($newClientCalls);
				}
				return $this->createMock(IClient::class);
			});
		if (!$isGroup) {
			$client = $this->createMock(IClient::class);
			$newClientCalls[] = $client;
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')
				->willReturn(json_encode([
					'ocs' => [
						'meta' => [
							'statuscode' => 200,
						]
					]
				]));
			$client->expects($this->once())
				->method('post')
				->with($this->stringStartsWith('http://localhost/ocs/v2.php/cloud/shares/' . $openShares[0]->getRemoteId()), $this->anything())
				->willReturn($response);
		}

		// Accept the first share
		$this->assertTrue($this->manager->acceptShare($openShares[0], $this->user));

		// Check remaining shares - Accepted
		$acceptedShares = $this->externalShareMapper->getShares($this->user, IShare::STATUS_ACCEPTED);
		$this->assertCount(1, $acceptedShares);
		$shareData1->setAccepted(true);
		$this->assertExternalShareEntry($shareData1, $acceptedShares[0], 1, $shareData1->getName(), $this->user);
		// Check remaining shares - Open
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(1, $openShares);
		$this->assertExternalShareEntry($shareData2, $openShares[0], 2, '{{TemporaryMountPointName#' . $shareData2->getName() . '}}-1', $userOrGroup);

		$this->setupMounts();
		$this->assertMount($shareData1->getName());
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}-1');

		// Add another share for "user" with the same name

		$this->manager->addShare($shareData3, $userOrGroup);
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(2, $openShares);
		$this->assertExternalShareEntry($shareData2, $openShares[0], 2, '{{TemporaryMountPointName#' . $shareData2->getName() . '}}-1', $userOrGroup);
		if (!$isGroup) {
			// New share falls back to the original name (no "-\d", because the name is not taken)
			$this->assertExternalShareEntry($shareData3, $openShares[1], 3, '{{TemporaryMountPointName#' . $shareData3->getName() . '}}', $userOrGroup);
		} else {
			$this->assertExternalShareEntry($shareData3, $openShares[1], 3, '{{TemporaryMountPointName#' . $shareData3->getName() . '}}-2', $userOrGroup);
		}

		$this->setupMounts();
		$this->assertMount($shareData1->getName());
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}-1');

		if (!$isGroup) {
			$client = $this->createMock(IClient::class);
			$newClientCalls[] = $client;
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')
				->willReturn(json_encode([
					'ocs' => [
						'meta' => [
							'statuscode' => 200,
						]
					]
				]));
			$client->expects($this->once())
				->method('post')
				->with($this->stringStartsWith('http://localhost/ocs/v2.php/cloud/shares/' . $openShares[1]->getRemoteId() . '/decline'), $this->anything())
				->willReturn($response);
		}

		// Decline the third share
		$this->assertTrue($this->manager->declineShare($openShares[1], $this->user));

		$this->setupMounts();
		$this->assertMount($shareData1->getName());
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}-1');

		// Check remaining shares - Accepted
		$acceptedShares = $this->externalShareMapper->getShares($this->user, IShare::STATUS_ACCEPTED);
		$this->assertCount(1, $acceptedShares);
		$shareData1->setAccepted(true);
		$this->assertExternalShareEntry($shareData1, $acceptedShares[0], 1, $shareData1->getName(), $this->user);
		// Check remaining shares - Open
		$openShares = $this->manager->getOpenShares($this->user);
		if ($isGroup) {
			// declining a group share adds it back to pending instead of deleting it
			$this->assertCount(2, $openShares);
			// this is a group share that is still open
			$this->assertExternalShareEntry($shareData2, $openShares[0], 2, '{{TemporaryMountPointName#' . $shareData2->getName() . '}}-1', $userOrGroup);
			// this is the user share sub-entry matching the group share which got declined
			$this->assertExternalShareEntry($shareData3, $openShares[1], 2, '{{TemporaryMountPointName#' . $shareData3->getName() . '}}-2', $this->user);
		} else {
			$this->assertCount(1, $openShares);
			$this->assertExternalShareEntry($shareData2, $openShares[0], 2, '{{TemporaryMountPointName#' . $shareData2->getName() . '}}-1', $this->user);
		}

		$this->setupMounts();
		$this->assertMount($shareData1->getName());
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}-1');

		if ($isGroup) {
			// no http requests here
			$this->manager->removeGroupShares($this->group1);
		} else {
			$client1 = $this->createMock(IClient::class);
			$client2 = $this->createMock(IClient::class);
			$newClientCalls[] = $client1;
			$newClientCalls[] = $client2;
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')
				->willReturn(json_encode([
					'ocs' => [
						'meta' => [
							'statuscode' => 200,
						]
					]
				]));

			$client1->expects($this->once())
				->method('post')
				->with($this->stringStartsWith('http://localhost/ocs/v2.php/cloud/shares/' . $openShares[0]->getRemoteId() . '/decline'), $this->anything())
				->willReturn($response);
			$client2->expects($this->once())
				->method('post')
				->with($this->stringStartsWith('http://localhost/ocs/v2.php/cloud/shares/' . $acceptedShares[0]->getRemoteId() . '/decline'), $this->anything())
				->willReturn($response);

			$this->manager->removeUserShares($this->user);
		}

		$this->assertEmpty($this->externalShareMapper->getShares($this->user, null), 'Asserting all shares for the user have been deleted');

		$this->clearMounts();
		self::invokePrivate($this->manager, 'setupMounts');
		$this->assertNotMount($shareData1->getName());
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}');
		$this->assertNotMount('{{TemporaryMountPointName#' . $shareData1->getName() . '}}-1');
	}

	private function verifyAcceptedGroupShare(ExternalShare $share): void {
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(0, $openShares);
		$acceptedShares = $this->externalShareMapper->getShares($this->user, IShare::STATUS_ACCEPTED);
		$this->assertCount(1, $acceptedShares);
		$share->setAccepted(IShare::STATUS_ACCEPTED);
		$this->assertExternalShareEntry($share, $acceptedShares[0], 0, $share->getName(), $this->user);
		$this->setupMounts();
		$this->assertMount($share->getName());
	}

	private function verifyDeclinedGroupShare(ExternalShare $share, ?string $tempMount = null): void {
		if ($tempMount === null) {
			$tempMount = '{{TemporaryMountPointName#/SharedFolder}}';
		}
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(1, $openShares);
		$acceptedShares = $this->externalShareMapper->getShares($this->user, IShare::STATUS_ACCEPTED);
		$this->assertCount(0, $acceptedShares);
		$share->setAccepted(IShare::STATUS_PENDING);
		$this->assertExternalShareEntry($share, $openShares[0], 0, $tempMount, $this->user);
		$this->setupMounts();
		$this->assertNotMount($share->getName());
		$this->assertNotMount($tempMount);
	}

	private function createTestUserShare(string $userId = 'user1'): ExternalShare {
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn($userId);
		$share = new ExternalShare();
		$share->generateId();
		$share->setRemote('http://localhost');
		$share->setRefreshToken('token1');
		$share->setPassword('');
		$share->setName('/SharedFolder');
		$share->setOwner('foobar');
		$share->setShareType(IShare::TYPE_USER);
		$share->setAccepted(IShare::STATUS_PENDING);
		$share->setRemoteId('2346');

		$this->manager->addShare($share, $user);

		return $share;
	}

	/**
	 * @return array{0: ExternalShare, 1: ExternalShare}
	 */
	private function createTestGroupShare(string $groupId = 'group1'): array {
		$share = new ExternalShare();
		$share->generateId();
		$share->setRemote('http://localhost');
		$share->setRefreshToken('token1');
		$share->setPassword('');
		$share->setName('/SharedFolder');
		$share->setOwner('foobar');
		$share->setShareType(IShare::TYPE_GROUP);
		$share->setAccepted(IShare::STATUS_PENDING);
		$share->setRemoteId('2342');

		$this->manager->addShare($share, $groupId === 'group1' ? $this->group1 : $this->group2);

		$allShares = $this->externalShareMapper->getShares($this->user, null);
		$groupShare = null;
		foreach ($allShares as $share) {
			if ($share->getUser() === $groupId) {
				// this will hold the main group entry
				$groupShare = $share;
				break;
			}
		}

		$this->assertEquals($share->getId(), $groupShare->getId());

		return [$share, $groupShare];
	}

	public function testAcceptOriginalGroupShare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// a second time
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData);
	}

	public function testAcceptGroupShareAgainThroughGroupShare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// decline again, this keeps the sub-share
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData, '/SharedFolder');

		// this will return sub-entries
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(1, $openShares);

		// accept through group share
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData, '/SharedFolder');

		// accept a second time
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData, '/SharedFolder');
	}

	public function testAcceptGroupShareAgainThroughSubShare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// decline again, this keeps the sub-share
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData, '/SharedFolder');

		// this will return sub-entries
		$openShares = $this->manager->getOpenShares($this->user);
		$this->assertCount(1, $openShares);

		// accept through sub-share
		$this->assertTrue($this->manager->acceptShare($openShares[0], $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// accept a second time
		$this->assertTrue($this->manager->acceptShare($openShares[0], $this->user));
		$this->verifyAcceptedGroupShare($shareData);
	}

	public function testDeclineOriginalGroupShare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData);

		// a second time
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData);
	}

	public function testDeclineGroupShareAgainThroughGroupShare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// decline again, this keeps the sub-share
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData, '/SharedFolder');

		// a second time
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData, '/SharedFolder');
	}

	public function testDeclineGroupShareAgainThroughSubshare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// this will return sub-entries
		$allShares = $this->externalShareMapper->getShares($this->user, null);
		$this->assertCount(1, $allShares);

		// decline again through sub-share
		$this->assertTrue($this->manager->declineShare($allShares[0], $this->user));
		$this->verifyDeclinedGroupShare($shareData, '/SharedFolder');

		// a second time
		$this->assertTrue($this->manager->declineShare($allShares[0], $this->user));
		$this->verifyDeclinedGroupShare($shareData, '/SharedFolder');
	}

	public function testDeclineGroupShareAgainThroughMountPoint(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// decline through mount point name
		$this->assertTrue($this->manager->removeShare($this->user, $this->user->getUID() . '/files/' . $shareData->getName()));
		$this->verifyDeclinedGroupShare($shareData, '/SharedFolder');

		// second time must fail as the mount point is gone
		$this->assertFalse($this->manager->removeShare($this->user, $this->user->getUID() . '/files/' . $shareData->getName()));
	}

	/**
	 * @return \ArrayObject<int, CriticalActionPerformedEvent>
	 */
	private function collectAuditEvents(): \ArrayObject {
		$auditEvents = new \ArrayObject();
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use ($auditEvents): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditEvents->append($event);
				}
			});
		return $auditEvents;
	}

	private function assertRemoteShareAuditEvent(CriticalActionPerformedEvent $event, string $operation, string $message, array $parameters): void {
		$this->assertSame($operation, $event->getOperation());
		$this->assertSame($message, $event->getLogMessage());
		$this->assertSame($parameters, $event->getParameters());
	}

	public function testAcceptAndDeclineGroupShareLogCriticalActions(): void {
		$auditEvents = $this->collectAuditEvents();
		[, $groupShare] = $this->createTestGroupShare();
		$expectedParameters = [
			'name' => '/SharedFolder',
			'id' => $groupShare->getId(),
			'owner' => 'foobar',
			'remote' => 'http://localhost',
			'user' => $this->user->getUID(),
			'remoteId' => '2342',
		];

		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));

		$this->assertCount(2, $auditEvents);
		$this->assertRemoteShareAuditEvent(
			$auditEvents[0],
			'files_sharing.remote_share.accepted',
			'The federated share "%s" with ID "%s" from "%s" on "%s" was accepted for user "%s"',
			$expectedParameters,
		);
		$this->assertRemoteShareAuditEvent(
			$auditEvents[1],
			'files_sharing.remote_share.declined',
			'The federated share "%s" with ID "%s" from "%s" on "%s" was declined for user "%s"',
			$expectedParameters,
		);
	}

	/**
	 * @return \ArrayObject<int, ?string> UIDs of the users whose mount cache got invalidated
	 */
	private function collectInvalidatedMountCacheUsers(): \ArrayObject {
		$invalidatedUsers = new \ArrayObject();
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use ($invalidatedUsers): void {
				if ($event instanceof InvalidateMountCacheEvent) {
					$invalidatedUsers->append($event->getUser()?->getUID());
				}
			});
		return $invalidatedUsers;
	}

	public function testAcceptAndDeclineGroupShareInvalidateMountCache(): void {
		$invalidatedUsers = $this->collectInvalidatedMountCacheUsers();
		[, $groupShare] = $this->createTestGroupShare();

		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->assertSame([$this->user->getUID()], $invalidatedUsers->getArrayCopy());

		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->assertSame([$this->user->getUID(), $this->user->getUID()], $invalidatedUsers->getArrayCopy());
	}

	public function testAcceptAndDeclineUserShareInvalidateMountCache(): void {
		$this->manager->method('tryOCMEndPoint')->willReturn([]);
		$invalidatedUsers = $this->collectInvalidatedMountCacheUsers();
		$acceptedShare = $this->createTestUserShare($this->user->getUID());
		$declinedShare = $this->createTestUserShare($this->user->getUID());

		$this->assertTrue($this->manager->acceptShare($acceptedShare, $this->user));
		$this->assertSame([$this->user->getUID()], $invalidatedUsers->getArrayCopy());

		$this->assertTrue($this->manager->declineShare($declinedShare, $this->user));
		$this->assertSame([$this->user->getUID(), $this->user->getUID()], $invalidatedUsers->getArrayCopy());
	}

	public function testAcceptUserShareOfOtherUserDoesNotLog(): void {
		$auditEvents = $this->collectAuditEvents();
		$share = $this->createTestUserShare('other-user');

		$this->assertFalse($this->manager->acceptShare($share, $this->user));
		$this->assertFalse($this->manager->declineShare($share, $this->user));

		$this->assertCount(0, $auditEvents);
	}

	public function testRemoveShareLogsCriticalAction(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->setupMounts();
		$auditEvents = $this->collectAuditEvents();
		$subShare = $this->externalShareMapper->getShares($this->user, null)[0];

		$this->assertTrue($this->manager->removeShare($this->user, $this->user->getUID() . '/files/' . $shareData->getName()));

		$this->assertCount(1, $auditEvents);
		$this->assertRemoteShareAuditEvent(
			$auditEvents[0],
			'files_sharing.remote_share.removed',
			'The federated share mounted at "%s" with ID "%s" from "%s" on "%s" was removed for user "%s"',
			[
				'mountPoint' => '/SharedFolder',
				'id' => $subShare->getId(),
				'owner' => 'foobar',
				'remote' => 'http://localhost',
				'user' => $this->user->getUID(),
				'remoteId' => '2342',
			],
		);
	}

	public function testDeclineThenAcceptGroupShareAgainThroughGroupShare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		// decline, this creates a declined sub-share
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData);

		// accept through sub-share
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData, '/SharedFolder');

		// accept a second time
		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));
		$this->verifyAcceptedGroupShare($shareData, '/SharedFolder');
	}

	public function testDeclineThenAcceptGroupShareAgainThroughSubShare(): void {
		[$shareData, $groupShare] = $this->createTestGroupShare();
		// decline, this creates a declined sub-share
		$this->assertTrue($this->manager->declineShare($groupShare, $this->user));
		$this->verifyDeclinedGroupShare($shareData);

		// this will return sub-entries
		$openShares = $this->manager->getOpenShares($this->user);

		// accept through sub-share
		$this->assertTrue($this->manager->acceptShare($openShares[0], $this->user));
		$this->verifyAcceptedGroupShare($shareData);

		// accept a second time
		$this->assertTrue($this->manager->acceptShare($openShares[0], $this->user));
		$this->verifyAcceptedGroupShare($shareData);
	}

	public function testDeleteUserShares(): void {
		// user 1 shares

		$userShare = $this->createTestUserShare($this->user->getUID());

		[$shareData, $groupShare] = $this->createTestGroupShare();

		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')->willReturn('user2');

		$shares = $this->manager->getOpenShares($this->user);
		$this->assertCount(2, $shares);

		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));

		// user 2 shares
		$manager2 = $this->createManager();
		$share = new ExternalShare();
		$share->generateId();
		$share->setRemote('http://localhost');
		$share->setRefreshToken('token1');
		$share->setPassword('');
		$share->setName('/SharedFolder');
		$share->setOwner('foobar');
		$share->setShareType(IShare::TYPE_USER);
		$share->setAccepted(IShare::STATUS_PENDING);
		$share->setRemoteId('2342');

		$this->assertCount(1, $manager2->getOpenShares($user2));
		$manager2->addShare($share, $user2);
		$this->assertCount(2, $manager2->getOpenShares($user2));

		$userShare = $this->externalShareMapper->getById($userShare->getId()); // Simpler to compare

		$this->manager->expects($this->once())->method('tryOCMEndPoint')->with($userShare, 'decline')->willReturn([]);
		$this->manager->removeUserShares($this->user);

		$user1Shares = $this->manager->getOpenShares($this->user);
		// user share is gone, group is still there
		$this->assertCount(1, $user1Shares);
		$this->assertEquals($user1Shares[0]->getShareType(), IShare::TYPE_GROUP);

		// user 2 shares untouched
		$user2Shares = $manager2->getOpenShares($user2);
		$this->assertCount(2, $user2Shares);
		$this->assertEquals($user2Shares[0]->getShareType(), IShare::TYPE_GROUP);
		$this->assertEquals($user2Shares[0]->getUser(), 'group1');
		$this->assertEquals($user2Shares[1]->getShareType(), IShare::TYPE_USER);
		$this->assertEquals($user2Shares[1]->getUser(), 'user2');
	}

	public function testDeleteGroupShares(): void {
		$shareData = $this->createTestUserShare($this->user->getUID());

		[$shareData, $groupShare] = $this->createTestGroupShare();

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user2');

		$shares = $this->manager->getOpenShares($this->user);
		$this->assertCount(2, $shares);

		$this->assertTrue($this->manager->acceptShare($groupShare, $this->user));

		// user 2 shares
		$manager2 = $this->createManager();

		$share = new ExternalShare();
		$share->generateId();
		$share->setRemote('http://localhost');
		$share->setRefreshToken('token1');
		$share->setPassword('');
		$share->setName('/SharedFolder');
		$share->setOwner('foobar');
		$share->setShareType(IShare::TYPE_USER);
		$share->setAccepted(IShare::STATUS_PENDING);
		$share->setRemoteId('2343');

		$this->assertCount(1, $manager2->getOpenShares($user));
		$manager2->addShare($share, $user);
		$this->assertCount(2, $manager2->getOpenShares($user));

		$this->manager->expects($this->never())->method('tryOCMEndPoint');
		$this->manager->removeGroupShares($this->group1);

		$user1Shares = $this->manager->getOpenShares($this->user);
		// user share is gone, group is still there
		$this->assertCount(1, $user1Shares);
		$this->assertEquals($user1Shares[0]->getShareType(), IShare::TYPE_USER);

		// user 2 shares untouched
		$user2Shares = $manager2->getOpenShares($user);
		$this->assertCount(1, $user2Shares);
		$this->assertEquals($user2Shares[0]->getShareType(), IShare::TYPE_USER);
		$this->assertEquals($user2Shares[0]->getUser(), 'user2');
	}

	public function testScheduleReShareCleanupQueuesTheStorageOfTheShare(): void {
		$storage = $this->insertStorage(Storage::getIdForShare('token-removed', $this->cloudIdManager->getCloudId('foobar', 'http://localhost')));
		$this->insertStorage(Storage::getIdForShare('token-other', $this->cloudIdManager->getCloudId('foobar', 'http://localhost')));

		$this->jobList->expects($this->once())
			->method('add')
			->with(CleanupReSharesJob::class, $this->identicalTo(['storage' => $storage]));

		$this->manager->scheduleReShareCleanup($this->createExternalShare('token-removed'));
	}

	public function testScheduleReShareCleanupOfNeverMountedShare(): void {
		$this->jobList->expects($this->never())->method('add');

		$this->manager->scheduleReShareCleanup($this->createExternalShare('token-never-mounted'));
	}

	public function testRemoveReSharesInStorageDeletesAllFileSharesInTheStorageNewestFirst(): void {
		$storage = $this->insertStorage('shared::removed');
		$root = $this->insertFile($storage, '');
		$subFolder = $this->insertFile($storage, 'sub');
		$otherFile = $this->insertFile($this->insertStorage('shared::other'), '');

		$userShare = $this->insertShare(IShare::TYPE_USER, $root);
		$remoteShare = $this->insertShare(IShare::TYPE_REMOTE, $root);
		$this->insertShare(IShare::TYPE_USERGROUP, $root);
		$linkShare = $this->insertShare(IShare::TYPE_LINK, $subFolder);
		$this->insertShare(IShare::TYPE_USER, $root, 'deck');
		$this->insertShare(IShare::TYPE_USER, $otherFile);

		$requestedTypes = [];
		$provider = $this->createShareProvider();
		$this->shareProviderFactory->method('getProviderForType')
			->willReturnCallback(function (int $shareType) use (&$requestedTypes, $provider): IShareProvider {
				$requestedTypes[] = $shareType;
				return $provider;
			});
		$deletedShares = [];
		$this->reshareManager->method('deleteShare')
			->willReturnCallback(function (IShare $share) use (&$deletedShares): void {
				$deletedShares[] = $share->getId();
			});

		$this->manager->removeReSharesInStorage($storage);

		$this->assertSame([IShare::TYPE_LINK, IShare::TYPE_REMOTE, IShare::TYPE_USER], $requestedTypes);
		$this->assertSame([(string)$linkShare, (string)$remoteShare, (string)$userShare], $deletedShares);
	}

	public function testRemoveReSharesInStorageWithMoreFilesThanFitIntoOneQuery(): void {
		$storage = $this->insertStorage('shared::removed');
		$expectedShares = [];
		$connection = Server::get(IDBConnection::class);
		$connection->beginTransaction();
		try {
			for ($i = 0; $i <= IQueryBuilder::MAX_IN_PARAMETERS; $i++) {
				$expectedShares[] = (string)$this->insertShare(IShare::TYPE_USER, $this->insertFile($storage, 'file' . $i));
			}
			$connection->commit();
		} catch (\Throwable $e) {
			$connection->rollBack();
			throw $e;
		}

		$this->shareProviderFactory->method('getProviderForType')->willReturn($this->createShareProvider());
		$deletedShares = [];
		$this->reshareManager->method('deleteShare')
			->willReturnCallback(function (IShare $share) use (&$deletedShares): void {
				$deletedShares[] = $share->getId();
			});

		$this->manager->removeReSharesInStorage($storage);

		$this->assertSame(array_reverse($expectedShares), $deletedShares);
	}

	public function testRemoveReSharesInStorageWithoutFiles(): void {
		$storage = $this->insertStorage('shared::removed');
		$this->insertShare(IShare::TYPE_USER, $this->insertFile($this->insertStorage('shared::other'), ''));

		$this->shareProviderFactory->expects($this->never())->method('getProviderForType');
		$this->reshareManager->expects($this->never())->method('deleteShare');

		$this->manager->removeReSharesInStorage($storage);
	}

	public function testRemoveReSharesInStorageContinuesAfterSharesThatCannotBeDeleted(): void {
		$storage = $this->insertStorage('shared::removed');
		$root = $this->insertFile($storage, '');

		$deletedShare = $this->insertShare(IShare::TYPE_USER, $root);
		$unmappedShare = $this->insertShare(IShare::TYPE_REMOTE, $root);
		$failingShare = $this->insertShare(IShare::TYPE_USER, $root);
		$brokenShare = $this->insertShare(IShare::TYPE_USER, $root);
		$missingShare = $this->insertShare(IShare::TYPE_USER, $root);
		$this->insertShare(IShare::TYPE_ROOM, $root);

		$provider = $this->createShareProvider([(string)$missingShare], [(string)$brokenShare]);
		$this->shareProviderFactory->method('getProviderForType')
			->willReturnCallback(function (int $shareType) use ($provider): IShareProvider {
				if ($shareType === IShare::TYPE_ROOM) {
					throw new ProviderException('No share provider for share type ' . $shareType);
				}
				return $provider;
			});
		$deletedShares = [];
		$this->reshareManager->method('deleteShare')
			->willReturnCallback(function (IShare $share) use (&$deletedShares, $failingShare, $unmappedShare): void {
				if ($share->getId() === (string)$failingShare) {
					throw new \TypeError('Listener failed');
				}
				if ($share->getId() === (string)$unmappedShare) {
					throw new ShareNotFound('No remote id for the federated share');
				}
				$deletedShares[] = $share->getId();
			});
		$loggedShares = [];
		$this->logger->expects($this->exactly(3))
			->method('error')
			->willReturnCallback(function (string $message, array $context) use (&$loggedShares, $storage): void {
				$this->assertSame('Could not delete a share of a removed federated share', $message);
				$this->assertSame($storage, $context['storageId']);
				$loggedShares[$context['shareId']] = get_class($context['exception']);
			});

		$this->manager->removeReSharesInStorage($storage);

		$this->assertSame([(string)$deletedShare], $deletedShares);
		$this->assertSame([
			$brokenShare => \RuntimeException::class,
			$failingShare => \TypeError::class,
			$unmappedShare => ShareNotFound::class,
		], $loggedShares);
	}

	private function createExternalShare(string $token): ExternalShare {
		$externalShare = new ExternalShare();
		$externalShare->generateId();
		$externalShare->setRemote('http://localhost');
		$externalShare->setRefreshToken($token);
		$externalShare->setOwner('foobar');
		return $externalShare;
	}

	/**
	 * @param list<string> $missingShareIds shares that are not found
	 * @param list<string> $brokenShareIds shares that can't be read
	 */
	private function createShareProvider(array $missingShareIds = [], array $brokenShareIds = []): IShareProvider&MockObject {
		$provider = $this->createMock(IShareProvider::class);
		$provider->method('getShareById')
			->willReturnCallback(function (string $id) use ($missingShareIds, $brokenShareIds): IShare {
				if (in_array($id, $missingShareIds, true)) {
					throw new ShareNotFound();
				}
				if (in_array($id, $brokenShareIds, true)) {
					throw new \RuntimeException('Share can not be read');
				}
				$share = $this->createMock(IShare::class);
				$share->method('getId')->willReturn($id);
				return $share;
			});
		return $provider;
	}

	private function insertStorage(string $storageId): int {
		$numericId = (new StorageCache($storageId, true, Server::get(IDBConnection::class)))->getNumericId();
		$this->createdStorageIds[] = $numericId;
		return $numericId;
	}

	private function insertFile(int $storage, string $path): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('filecache')
			->values([
				'storage' => $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT),
				'path' => $qb->createNamedParameter($path),
				'path_hash' => $qb->createNamedParameter(md5($path)),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	private function insertShare(int $shareType, int $fileSource, string $itemType = 'folder'): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('share')
			->values([
				'share_type' => $qb->createNamedParameter($shareType, IQueryBuilder::PARAM_INT),
				'share_with' => $qb->createNamedParameter('bob'),
				'uid_owner' => $qb->createNamedParameter('alice'),
				'uid_initiator' => $qb->createNamedParameter('alice'),
				'item_type' => $qb->createNamedParameter($itemType),
				'item_source' => $qb->createNamedParameter((string)$fileSource),
				'file_source' => $qb->createNamedParameter($fileSource, IQueryBuilder::PARAM_INT),
				'file_target' => $qb->createNamedParameter('/SharedFolder'),
				'permissions' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'stime' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		$id = $qb->getLastInsertId();
		$this->createdShareIds[] = $id;
		return $id;
	}

	protected function assertExternalShareEntry(ExternalShare $expected, ExternalShare $actual, int $share, string $mountPoint, IUser|IGroup $targetEntity): void {
		$this->assertEquals($expected->getRemote(), $actual->getRemote(), 'Asserting remote of a share #' . $share);
		$this->assertEquals($expected->getRefreshToken(), $actual->getRefreshToken(), 'Asserting token of a share #' . $share);
		$this->assertEquals($expected->getName(), $actual->getName(), 'Asserting name of a share #' . $share);
		$this->assertEquals($expected->getOwner(), $actual->getOwner(), 'Asserting owner of a share #' . $share);
		$this->assertEquals($expected->getAccepted(), $actual->getAccepted(), 'Asserting accept of a share #' . $share);
		$this->assertEquals($targetEntity instanceof IGroup ? $targetEntity->getGID() : $targetEntity->getUID(), $actual->getUser(), 'Asserting user of a share #' . $share);
		$this->assertEquals($mountPoint, $actual->getMountpoint(), 'Asserting mountpoint of a share #' . $share);
	}

	private function assertMount(string $mountPoint): void {
		$mountPoint = rtrim($mountPoint, '/');
		$mount = $this->mountManager->find($this->getFullPath($mountPoint));
		$this->assertInstanceOf('\OCA\Files_Sharing\External\Mount', $mount);
		$this->assertInstanceOf('\OCP\Files\Mount\IMountPoint', $mount);
		$this->assertEquals($this->getFullPath($mountPoint), rtrim($mount->getMountPoint(), '/'));
		$storage = $mount->getStorage();
		$this->assertInstanceOf('\OCA\Files_Sharing\External\Storage', $storage);
	}

	private function assertNotMount(string $mountPoint): void {
		$mountPoint = rtrim($mountPoint, '/');
		try {
			$mount = $this->mountManager->find($this->getFullPath($mountPoint));
			$this->assertInstanceOf('\OCP\Files\Mount\IMountPoint', $mount);
			$this->assertNotEquals($this->getFullPath($mountPoint), rtrim($mount->getMountPoint(), '/'));
		} catch (NotFoundException $e) {

		}
	}

	private function getFullPath(string $path): string {
		return '/' . $this->user->getUID() . '/files' . $path;
	}
}
