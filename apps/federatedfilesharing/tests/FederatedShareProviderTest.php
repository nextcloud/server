<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\FederatedFileSharing\Tests;

use LogicException;
use OC\Federation\CloudIdManager;
use OCA\FederatedFileSharing\AddressHandler;
use OCA\FederatedFileSharing\FederatedShareProvider;
use OCA\FederatedFileSharing\Notifications;
use OCA\FederatedFileSharing\TokenHandler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Contacts\IManager as IContactsManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudIdManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Class FederatedShareProviderTest
 *
 * @package OCA\FederatedFileSharing\Tests
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class FederatedShareProviderTest extends \Test\TestCase {
	protected IDBConnection $connection;
	protected AddressHandler&MockObject $addressHandler;
	protected Notifications&MockObject $notifications;
	protected TokenHandler&MockObject $tokenHandler;
	protected IL10N $l;
	protected LoggerInterface $logger;
	protected IRootFolder&MockObject $rootFolder;
	protected IConfig&MockObject $config;
	protected IUserManager&MockObject $userManager;
	protected \OCP\GlobalScale\IConfig&MockObject $gsConfig;
	protected IManager $shareManager;
	protected FederatedShareProvider $provider;
	protected IContactsManager&MockObject $contactsManager;
	private ICloudIdManager $cloudIdManager;
	private ICloudFederationProviderManager&MockObject $cloudFederationProviderManager;

	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);
		$this->notifications = $this->createMock(Notifications::class);
		$this->tokenHandler = $this->createMock(TokenHandler::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->config = $this->createMock(IConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		//$this->addressHandler = new AddressHandler(\OC::$server->getURLGenerator(), $this->l);
		$this->addressHandler = $this->createMock(AddressHandler::class);
		$this->contactsManager = $this->createMock(IContactsManager::class);
		$this->cloudIdManager = new CloudIdManager(
			$this->createMock(ICacheFactory::class),
			$this->createMock(IEventDispatcher::class),
			$this->contactsManager,
			$this->createMock(IURLGenerator::class),
			$this->userManager,
		);
		$this->gsConfig = $this->createMock(\OCP\GlobalScale\IConfig::class);

		$this->userManager->expects($this->any())->method('userExists')->willReturn(true);

		$this->cloudFederationProviderManager = $this->createMock(ICloudFederationProviderManager::class);

		$this->provider = new FederatedShareProvider(
			$this->connection,
			$this->addressHandler,
			$this->notifications,
			$this->tokenHandler,
			$this->l,
			$this->rootFolder,
			$this->config,
			$this->userManager,
			$this->cloudIdManager,
			$this->gsConfig,
			$this->cloudFederationProviderManager,
			$this->logger,
			Server::get(ITimeFactory::class),
		);

		$this->shareManager = Server::get(IManager::class);
	}

	protected function tearDown(): void {
		$this->connection->getQueryBuilder()->delete('share')->executeStatement();

		parent::tearDown();
	}

	public static function dataTestCreate(): array {
		return [
			[null, null],
			[new \DateTime('2020-03-01T01:02:03'), '2020-03-01 01:02:03'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestCreate')]
	public function testCreate(?\DateTime $expirationDate, ?string $expectedDataDate): void {
		$share = $this->shareManager->newShare();

		/** @var File&MockObject $node */
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setExpirationDate($expirationDate)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');
		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost',
				IShare::TYPE_REMOTE,
				19
			)
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->provider->create($share);

		$qb = $this->connection->getQueryBuilder();
		$stmt = $qb->select('*')
			->from('share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($share->getId())))
			->executeQuery();

		$data = $stmt->fetchAssociative();
		$stmt->closeCursor();

		$expected = [
			'share_type' => IShare::TYPE_REMOTE,
			'share_with' => 'user@server.com',
			'uid_owner' => 'shareOwner',
			'uid_initiator' => 'sharedBy',
			'item_type' => 'file',
			'item_source' => 42,
			'file_source' => 42,
			'permissions' => 19,
			'accepted' => 0,
			'token' => 'token',
			'expiration' => $expectedDataDate,
		];
		foreach (array_keys($expected) as $key) {
			$this->assertEquals($expected[$key], $data[$key], "Assert that value for key '$key' is the same");
		}

		$this->assertEquals($data['id'], $share->getId());
		$this->assertEquals(IShare::TYPE_REMOTE, $share->getShareType());
		$this->assertEquals('user@server.com', $share->getSharedWith());
		$this->assertEquals('sharedBy', $share->getSharedBy());
		$this->assertEquals('shareOwner', $share->getShareOwner());
		$this->assertEquals('file', $share->getNodeType());
		$this->assertEquals(42, $share->getNodeId());
		$this->assertEquals(19, $share->getPermissions());
		$this->assertEquals('token', $share->getToken());
		$this->assertEquals($expirationDate, $share->getExpirationDate());
	}

	public function testCreateSameNameAsMountedFederatedShare(): void {
		// shareOwner has a federated share mounted at /myFile, but the shared node is another one with the same name
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('share_external')
			->values([
				'id' => $qb->createNamedParameter(1000, IQueryBuilder::PARAM_INT),
				'remote' => $qb->createNamedParameter('https://remote.test'),
				'remote_id' => $qb->createNamedParameter('10'),
				'refresh_token' => $qb->createNamedParameter('remoteToken'),
				'name' => $qb->createNamedParameter('/myFile'),
				'owner' => $qb->createNamedParameter('remoteOwner'),
				'user' => $qb->createNamedParameter('shareOwner'),
				'mountpoint' => $qb->createNamedParameter('/myFile'),
				'mountpoint_hash' => $qb->createNamedParameter(md5('/myFile')),
				'accepted' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();

		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');
		$node->method('getInternalPath')->willReturn('myFile');
		$node->method('getStorage')->willReturn($this->createMock(IStorage::class));

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('/myFile');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->addressHandler->method('generateRemoteURL')
			->willReturn('http://localhost/');

		$this->notifications->expects($this->never())
			->method('requestReShare');
		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->willReturn(true);

		try {
			$share = $this->provider->create($share);
		} finally {
			$this->connection->getQueryBuilder()->delete('share_external')->executeStatement();
		}

		$this->assertEquals('shareOwner', $share->getShareOwner());
		$this->assertEquals('token', $share->getToken());
	}

	public function testCreateCouldNotFindServer(): void {
		$this->expectException(LogicException::class);
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');
		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost'
			)->willReturn(false);

		$this->rootFolder->method('getById')
			->with('42')
			->willReturn([$node]);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		try {
			$share = $this->provider->create($share);
			$this->fail();
		} catch (\Exception $e) {
			$this->assertEquals('Sharing myFile failed, could not find user@server.com, maybe the server is currently unreachable or uses a self-signed certificate.', $e->getMessage());
		}

		$share->getId();
	}

	public function testCreateException(): void {
		$this->expectException(LogicException::class);
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');
		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost'
			)->willThrowException(new \Exception('dummy'));

		$this->rootFolder->method('getById')
			->with('42')
			->willReturn([$node]);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		try {
			$share = $this->provider->create($share);
			$this->fail();
		} catch (\Exception $e) {
			$this->assertEquals('Sharing myFile failed, could not find user@server.com, maybe the server is currently unreachable or uses a self-signed certificate.', $e->getMessage());
		}

		$share->getId();
	}

	public function testCreateShareWithSelf(): void {
		$this->expectException(LogicException::class);
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('compareAddresses')
			->willReturn(true);

		$shareWith = 'sharedBy@localhost';

		$share->setSharedWith($shareWith)
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setNode($node);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$this->rootFolder->expects($this->never())->method($this->anything());

		try {
			$share = $this->provider->create($share);
			$this->fail();
		} catch (\Exception $e) {
			$this->assertEquals('Not allowed to create a federated share to the same account', $e->getMessage());
		}

		$share->getId();
	}

	public function testCreateAlreadyShared(): void {
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost'
			)->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$this->provider->create($share);

		try {
			$this->provider->create($share);
		} catch (\Exception $e) {
			$this->assertEquals('Sharing myFile failed, because this item is already shared with the account user@server.com', $e->getMessage());
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestUpdate')]
	public function testUpdate(string $owner, string $sharedBy, ?\DateTime $expirationDate): void {
		$this->provider = $this->getMockBuilder(FederatedShareProvider::class)
			->setConstructorArgs(
				[
					$this->connection,
					$this->addressHandler,
					$this->notifications,
					$this->tokenHandler,
					$this->l,
					$this->rootFolder,
					$this->config,
					$this->userManager,
					$this->cloudIdManager,
					$this->gsConfig,
					$this->cloudFederationProviderManager,
					$this->logger,
					Server::get(ITimeFactory::class),
				]
			)
			->onlyMethods(['sendPermissionUpdate'])
			->getMock();

		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$share->setSharedWith('user@server.com')
			->setSharedBy($sharedBy)
			->setShareOwner($owner)
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setExpirationDate(new \DateTime('2019-02-01T01:02:03'))
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				$owner,
				$owner . '@http://localhost',
				$sharedBy,
				$sharedBy . '@http://localhost'
			)->willReturn(true);

		$this->provider->expects($this->never())->method('sendPermissionUpdate');

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->provider->create($share);

		$share->setPermissions(1);
		$share->setExpirationDate($expirationDate);
		$this->provider->update($share);

		$share = $this->provider->getShareById($share->getId());

		$this->assertEquals(1, $share->getPermissions());
		$this->assertEquals($expirationDate, $share->getExpirationDate());
	}

	/**
	 * Node type, permissions before and after, whether the recipient is told
	 */
	#[\PHPUnit\Framework\Attributes\TestWith([File::class, 3, 1, true])]
	#[\PHPUnit\Framework\Attributes\TestWith([File::class, 1, 3, true])]
	#[\PHPUnit\Framework\Attributes\TestWith([File::class, 3, 3, false])]
	#[\PHPUnit\Framework\Attributes\TestWith([File::class, 3, 11, false])]
	#[\PHPUnit\Framework\Attributes\TestWith([Folder::class, 15, 1, false])]
	public function testUpdateNotifiesTheRecipientOfAFile(string $nodeType, int $before, int $after, bool $notified): void {
		$node = $this->createMock($nodeType);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');
		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPermissions($before)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->addressHandler->method('generateRemoteURL')->willReturn('http://localhost/');
		$this->contactsManager->method('search')->willReturn([]);
		$this->notifications->method('sendRemoteShare')->willReturn(true);
		$share = $this->provider->create($share);

		$this->notifications->expects($this->exactly($notified ? 1 : 0))
			->method('sendRecipientPermissionChange')
			->with('https://server.com', (string)$share->getId(), 'token', $after)
			->willThrowException(new \Exception('not delivered'));

		$share->setPermissions($after);
		$this->provider->update($share);

		$this->assertSame($after, $this->provider->getShareById($share->getId())->getPermissions());
	}

	public static function dataTestUpdate(): array {
		return [
			['sharedBy', 'shareOwner', new \DateTime('2020-03-01T01:02:03')],
			['shareOwner', 'shareOwner', null],
		];
	}

	public function testGetSharedBy(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->never())->method('splitUserRemote');

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user2@server.com')
			->setSharedBy('sharedBy2')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('sharedBy', IShare::TYPE_REMOTE, null, false, -1, 0);

		$this->assertCount(1, $shares);
		$this->assertEquals('user@server.com', $shares[0]->getSharedWith());
		$this->assertEquals('sharedBy', $shares[0]->getSharedBy());
	}

	public function testGetSharedByWithNode(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$node2 = $this->getMockBuilder(File::class)->getMock();
		$node2->method('getId')->willReturn(43);
		$node2->method('getName')->willReturn('myOtherFile');

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node2)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('sharedBy', IShare::TYPE_REMOTE, $node2, false, -1, 0);

		$this->assertCount(1, $shares);
		$this->assertEquals(43, $shares[0]->getNodeId());
	}

	public function testGetSharedByWithReshares(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('shareOwner')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user2@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('shareOwner', IShare::TYPE_REMOTE, null, true, -1, 0);

		$this->assertCount(2, $shares);
	}

	public function testGetSharedByWithLimit(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturnCallback(function ($uid) {
				if ($uid === 'user@server.com') {
					return ['user', 'server.com'];
				}
				return ['user2', 'server.com'];
			});

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user2@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('shareOwner', IShare::TYPE_REMOTE, null, true, 1, 1);

		$this->assertCount(1, $shares);
		$this->assertEquals('user2@server.com', $shares[0]->getSharedWith());
	}

	/**
	 * @return array<string, string> IDs of two shares, indexed by their token
	 */
	private function insertRemoteShares(string $nodeType): array {
		$ids = [];
		foreach (['withdrawn' => 42, 'kept' => 43] as $token => $nodeId) {
			$qb = $this->connection->getQueryBuilder();
			$qb->insert('share')
				->setValue('share_type', $qb->createNamedParameter(IShare::TYPE_REMOTE))
				->setValue('uid_owner', $qb->createNamedParameter('shareOwner'))
				->setValue('uid_initiator', $qb->createNamedParameter('shareOwner'))
				->setValue('share_with', $qb->createNamedParameter('user@server.com'))
				->setValue('item_type', $qb->createNamedParameter($nodeType))
				->setValue('file_source', $qb->createNamedParameter($nodeId))
				->setValue('permissions', $qb->createNamedParameter(1))
				->setValue('token', $qb->createNamedParameter($token))
				->executeStatement();
			$ids[$token] = (string)$qb->getLastInsertId();
		}
		return $ids;
	}

	/**
	 * @return list<string>
	 */
	private function storedShareTokens(): array {
		$qb = $this->connection->getQueryBuilder();
		$result = $qb->select('token')->from('share')->orderBy('token')->executeQuery();
		$tokens = $result->fetchFirstColumn();
		$result->closeCursor();
		return $tokens;
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['file'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['folder'])]
	public function testDeleteWithdrawsAsIssuerAfterRemoval(string $nodeType): void {
		$this->addressHandler->method('splitUserRemote')->willReturn(['user', 'server.com']);
		$ids = $this->insertRemoteShares($nodeType);
		$share = $this->provider->getShareById($ids['withdrawn']);
		$storedWhenSent = [];
		$this->notifications->expects($this->once())
			->method('sendRemoteUnShare')
			->with('server.com', $ids['withdrawn'], 'withdrawn', true)
			->willReturnCallback(function () use (&$storedWhenSent): void {
				$storedWhenSent = $this->storedShareTokens();
			});

		$this->provider->delete($share);
		// deleting it again removes nothing and sends nothing
		$this->provider->delete($share);

		$this->assertSame(['kept'], $storedWhenSent);
		$this->assertSame(['kept'], $this->storedShareTokens());
	}

	public function testDeleteDoesNotWithdrawWhenRemovalFails(): void {
		$this->addressHandler->method('splitUserRemote')->willReturn(['user', 'server.com']);
		$ids = $this->insertRemoteShares('file');
		$provider = $this->getMockBuilder(FederatedShareProvider::class)
			->setConstructorArgs([
				$this->connection,
				$this->addressHandler,
				$this->notifications,
				$this->tokenHandler,
				$this->l,
				$this->rootFolder,
				$this->config,
				$this->userManager,
				$this->cloudIdManager,
				$this->gsConfig,
				$this->cloudFederationProviderManager,
				$this->logger,
			])
			->onlyMethods(['removeShareFromTable'])
			->getMock();
		$provider->method('removeShareFromTable')->willThrowException(new \RuntimeException('database unavailable'));
		$this->notifications->expects($this->never())->method('sendRemoteUnShare');

		try {
			$provider->delete($this->provider->getShareById($ids['withdrawn']));
			$this->fail('Expected the failure to be passed on');
		} catch (\RuntimeException) {
		}

		$this->assertSame(['kept', 'withdrawn'], $this->storedShareTokens());
	}

	public static function dataDeleteUser(): array {
		return [
			['a', 'b', 'c', 'a', true],
			['a', 'b', 'c', 'b', false],
			// The recipient is non local.
			['a', 'b', 'c', 'c', false],
			['a', 'b', 'c', 'd', false],
		];
	}

	/**
	 *
	 * @param string $owner The owner of the share (uid)
	 * @param string $initiator The initiator of the share (uid)
	 * @param string $recipient The recipient of the share (uid/gid/pass)
	 * @param string $deletedUser The user that is deleted
	 * @param bool $rowDeleted Is the row deleted in this setup
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataDeleteUser')]
	public function testDeleteUser(string $owner, string $initiator, string $recipient, string $deletedUser, bool $rowDeleted): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('share')
			->setValue('share_type', $qb->createNamedParameter(IShare::TYPE_REMOTE))
			->setValue('uid_owner', $qb->createNamedParameter($owner))
			->setValue('uid_initiator', $qb->createNamedParameter($initiator))
			->setValue('share_with', $qb->createNamedParameter($recipient))
			->setValue('item_type', $qb->createNamedParameter('file'))
			->setValue('item_source', $qb->createNamedParameter(42))
			->setValue('file_source', $qb->createNamedParameter(42))
			->executeStatement();

		$id = $qb->getLastInsertId();

		$this->provider->userDeleted($deletedUser, IShare::TYPE_REMOTE);

		$qb = $this->connection->getQueryBuilder();
		$qb->select('*')
			->from('share')
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id))
			);
		$cursor = $qb->executeQuery();
		$data = $cursor->fetchAllAssociative();
		$cursor->closeCursor();

		$this->assertCount($rowDeleted ? 0 : 1, $data);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsOutgoingServer2serverShareEnabled')]
	public function testIsOutgoingServer2serverShareEnabled(bool $internalOnly, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('onlyInternalFederation')
			->willReturn($internalOnly);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'outgoing_server2server_share_enabled', 'yes')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isOutgoingServer2serverShareEnabled()
		);
	}

	public static function dataTestIsOutgoingServer2serverShareEnabled(): array {
		return [
			[false, 'yes', true],
			[false, 'no', false],
			[true, 'yes', false],
			[true, 'no', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsIncomingServer2serverShareEnabled')]
	public function testIsIncomingServer2serverShareEnabled(bool $onlyInternal, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('onlyInternalFederation')
			->willReturn($onlyInternal);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'incoming_server2server_share_enabled', 'yes')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isIncomingServer2serverShareEnabled()
		);
	}

	public static function dataTestIsIncomingServer2serverShareEnabled(): array {
		return [
			[false, 'yes', true],
			[false, 'no', false],
			[true, 'yes', false],
			[true, 'no', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsLookupServerQueriesEnabled')]
	public function testIsLookupServerQueriesEnabled(bool $gsEnabled, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('isGlobalScaleEnabled')
			->willReturn($gsEnabled);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'lookupServerEnabled', 'no')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isLookupServerQueriesEnabled()
		);
	}

	public static function dataTestIsLookupServerQueriesEnabled(): array {
		return [
			[true, 'yes', true],
			[true, 'no', true],
			// TODO: reenable if we use the lookup server for non-global scale
			// [false, 'yes', true],
			// [false, 'no', false],
			[false, 'no', false],
			[false, 'yes', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsLookupServerUploadEnabled')]
	public function testIsLookupServerUploadEnabled(bool $gsEnabled, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('isGlobalScaleEnabled')
			->willReturn($gsEnabled);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'lookupServerUploadEnabled', 'no')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isLookupServerUploadEnabled()
		);
	}

	public static function dataTestIsLookupServerUploadEnabled(): array {
		return [
			[true, 'yes', false],
			[true, 'no', false],
			// TODO: reenable if we use the lookup server again
			// [false, 'yes', true],
			// [false, 'no', false],
			[false, 'yes', false],
			[false, 'no', false],
		];
	}

	public function testGetSharesInFolder(): void {
		$userManager = Server::get(IUserManager::class);
		$rootFolder = Server::get(IRootFolder::class);

		$u1 = $userManager->createUser('testFed', md5((string)time()));
		$u2 = $userManager->createUser('testFed2', md5((string)time()));

		$folder1 = $rootFolder->getUserFolder($u1->getUID())->newFolder('foo');
		$file1 = $folder1->newFile('bar1');
		$file2 = $folder1->newFile('bar2');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share1 = $this->shareManager->newShare();
		$share1->setSharedWith('user@server.com')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file1)
			->setTarget('');
		$this->provider->create($share1);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user@server.com')
			->setSharedBy($u2->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file2)
			->setTarget('');
		$this->provider->create($share2);

		$result = $this->provider->getSharesInFolder($u1->getUID(), $folder1, false);
		$this->assertCount(1, $result);
		$this->assertCount(1, $result[$file1->getId()]);

		$result = $this->provider->getSharesInFolder($u1->getUID(), $folder1, true);
		$this->assertCount(2, $result);
		$this->assertCount(1, $result[$file1->getId()]);
		$this->assertCount(1, $result[$file2->getId()]);

		$u1->delete();
		$u2->delete();
	}

	public function testGetAccessList(): void {
		$userManager = Server::get(IUserManager::class);
		$rootFolder = Server::get(IRootFolder::class);

		$u1 = $userManager->createUser('testFed', md5((string)time()));

		$folder1 = $rootFolder->getUserFolder($u1->getUID())->newFolder('foo');
		$file1 = $folder1->newFile('bar1');

		$this->tokenHandler->expects($this->exactly(2))
			->method('generateToken')
			->willReturnOnConsecutiveCalls('token1', 'token2');
		$this->notifications->expects($this->atLeastOnce())
			->method('sendRemoteShare')
			->willReturn(true);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$result = $this->provider->getAccessList([$file1], true);
		$this->assertEquals(['remote' => []], $result);

		$result = $this->provider->getAccessList([$file1], false);
		$this->assertEquals(['remote' => false], $result);

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$share1 = $this->shareManager->newShare();
		$share1->setSharedWith('user@server.com')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file1)
			->setTarget('');
		$this->provider->create($share1);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('foobar@localhost')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file1)
			->setTarget('');
		$this->provider->create($share2);

		$result = $this->provider->getAccessList([$file1], true);
		$this->assertEquals(['remote' => [
			'user@server.com' => [
				'token' => 'token1',
				'node_id' => $file1->getId(),
			],
			'foobar@localhost' => [
				'token' => 'token2',
				'node_id' => $file1->getId(),
			],
		]], $result);

		$result = $this->provider->getAccessList([$file1], false);
		$this->assertEquals(['remote' => true], $result);

		$u1->delete();
	}
}
