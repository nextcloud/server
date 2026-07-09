<?php

/**
 * SPDX-FileCopyrightText: 2016-2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Test\Share20;

use DateTimeZone;
use OC\Files\Utils\PathHelper;
use OC\KnownUser\KnownUserService;
use OC\OneTimePassword\OneTimePassword;
use OC\Share20\DefaultShareProvider;
use OC\Share20\Exception\ProviderException;
use OC\Share20\Manager;
use OC\Share20\Share;
use OC\Share20\ShareDisableChecker;
use OCA\Files_Sharing\Listener\RestrictInteractionListener;
use OCP\Constants;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\Mount\IShareOwnerlessMount;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\HintException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\OneTimePassword\IManager as IOTPManager;
use OCP\Security\Events\ValidatePasswordPolicyEvent;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Share\Events\BeforeShareCreatedEvent;
use OCP\Share\Events\BeforeShareDeletedEvent;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\Share\Events\ShareDeletedFromSelfEvent;
use OCP\Share\Events\ShareUpdatedEvent;
use OCP\Share\Exceptions\AlreadySharedException;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\Exceptions\ShareTokenException;
use OCP\Share\IManager;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use OCP\Share\IShareProvider;
use OCP\Share\IShareProviderSupportsAllSharesInFolder;
use OCP\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class DummyShareManagerListener {
	public function post() {
	}

	public function listener() {
	}
}

/**
 * Class ManagerTest
 *
 * @package Test\Share20
 */
#[Group(name: 'OTP')]
class ManagerTest extends \Test\TestCase {
	protected Manager $manager;
	protected LoggerInterface&MockObject $logger;
	protected IConfig&MockObject $config;
	protected ISecureRandom&MockObject $secureRandom;
	protected IShareProvider&MockObject $defaultProvider;
	protected IMountManager&MockObject $mountManager;
	protected IGroupManager&MockObject $groupManager;
	protected IL10N&MockObject $l;
	protected IFactory&MockObject $l10nFactory;
	protected DummyFactory $factory;
	protected IUserManager&MockObject $userManager;
	protected IRootFolder&MockObject $rootFolder;
	protected IEventDispatcher&MockObject $dispatcher;
	protected IUserSession&MockObject $userSession;
	protected KnownUserService&MockObject $knownUserService;
	protected ShareDisableChecker $shareDisabledChecker;
	private DateTimeZone $timezone;
	protected IDateTimeZone&MockObject $dateTimeZone;
	protected IAppConfig&MockObject $appConfig;
	protected IDBConnection&MockObject $connection;
	protected IOTPManager&MockObject $otpManager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->config = $this->createMock(IConfig::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->mountManager = $this->createMock(IMountManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->knownUserService = $this->createMock(KnownUserService::class);
		$this->connection = $this->createMock(IDBConnection::class);
		$this->otpManager = $this->createMock(IOTPManager::class);

		$this->shareDisabledChecker = new ShareDisableChecker($this->config, $this->userManager, $this->groupManager);
		$this->dateTimeZone = $this->createMock(IDateTimeZone::class);
		$this->timezone = new \DateTimeZone('Pacific/Auckland');
		$this->dateTimeZone->method('getTimeZone')->willReturnCallback(fn () => $this->timezone);

		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});
		$this->l->method('n')
			->willReturnCallback(function ($singular, $plural, $count, $parameters = []) {
				return vsprintf(str_replace('%n', $count, ($count === 1) ? $singular : $plural), $parameters);
			});
		$this->l10nFactory->method('get')->willReturn($this->l);

		$this->factory = new DummyFactory(\OC::$server);

		$this->manager = $this->createManager($this->factory);

		$this->defaultProvider = $this->createMock(DefaultShareProvider::class);
		$this->defaultProvider->method('identifier')->willReturn('default');
		$this->factory->setProvider($this->defaultProvider);

		$this->overwriteService(IRootFolder::class, $this->rootFolder);
		$this->overwriteService(IUserManager::class, $this->userManager);
		$this->overwriteService(IGroupManager::class, $this->groupManager);
		self::invokePrivate(Server::get(\OC\Core\Listener\RestrictInteractionListener::class), 'manager', [$this->manager]);
		self::invokePrivate(Server::get(\OC\Core\Listener\RestrictInteractionListener::class), 'groupManager', [$this->groupManager]);
		self::invokePrivate(Server::get(RestrictInteractionListener::class), 'manager', [$this->manager]);
		self::invokePrivate(Server::get(RestrictInteractionListener::class), 'rootFolder', [$this->rootFolder]);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->restoreService(IRootFolder::class);
		$this->restoreService(IUserManager::class);
		$this->restoreService(IGroupManager::class);
		self::invokePrivate(Server::get(\OC\Core\Listener\RestrictInteractionListener::class), 'manager', [Server::get(IManager::class)]);
		self::invokePrivate(Server::get(\OC\Core\Listener\RestrictInteractionListener::class), 'groupManager', [Server::get(IGroupManager::class)]);
		self::invokePrivate(Server::get(RestrictInteractionListener::class), 'manager', [Server::get(IManager::class)]);
		self::invokePrivate(Server::get(RestrictInteractionListener::class), 'rootFolder', [Server::get(IRootFolder::class)]);

		parent::tearDown();
	}

	private function createManager(IProviderFactory $factory): Manager {
		return new Manager(
			$this->logger,
			$this->config,
			$this->secureRandom,
			Server::get(IHasher::class),
			$this->mountManager,
			$this->groupManager,
			$this->l10nFactory,
			$factory,
			$this->userManager,
			$this->rootFolder,
			$this->dispatcher,
			$this->userSession,
			$this->knownUserService,
			$this->shareDisabledChecker,
			$this->dateTimeZone,
			$this->appConfig,
			$this->connection,
			$this->otpManager,
		);
	}

	/**
	 * @return MockBuilder<Manager>
	 */
	private function createManagerMock(): MockBuilder {
		return $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->logger,
				$this->config,
				$this->secureRandom,
				Server::get(IHasher::class),
				$this->mountManager,
				$this->groupManager,
				$this->l10nFactory,
				$this->factory,
				$this->userManager,
				$this->rootFolder,
				$this->dispatcher,
				$this->userSession,
				$this->knownUserService,
				$this->shareDisabledChecker,
				$this->dateTimeZone,
				$this->appConfig,
				$this->connection,
				$this->otpManager,
			]);
	}

	private function createFolderMock(string $folderPath): MockObject&Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn($folderPath);
		$folder->method('getRelativePath')->willReturnCallback(
			fn (string $path): ?string => PathHelper::getRelativePath($folderPath, $path)
		);
		return $folder;
	}

	public function testDeleteNoShareId(): void {
		$this->expectException(\InvalidArgumentException::class);

		$share = $this->manager->newShare();

		$this->manager->deleteShare($share);
	}

	public static function dataTestDelete(): array {
		return [
			[IShare::TYPE_USER, 'sharedWithUser', 1],
			[IShare::TYPE_GROUP, 'sharedWithGroup', 5],
			[IShare::TYPE_LINK, '', 2],
			[IShare::TYPE_REMOTE, 'foo@bar.com', 1],
		];
	}

	#[DataProvider('dataTestDelete')]
	public function testDelete($shareType, $sharedWith, $otpId): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['getShareById', 'deleteChildren', 'promoteReshares'])
			->getMock();

		$manager->method('deleteChildren')->willReturn([]);

		$path = $this->createMock(File::class);
		$path->method('getId')->willReturn(1);

		$otp = (new OneTimePassword('mock', 'rec'))->setId($otpId);
		$share = $this->manager->newShare();
		$share->setId(42)
			->setProviderId('prov')
			->setShareType($shareType)
			->setSharedWith($sharedWith)
			->setSharedBy('sharedBy')
			->setOneTimePassword($otp)
			->setNode($path)
			->setTarget('myTarget');

		$manager->expects($this->once())->method('deleteChildren')->with($share);
		$manager->expects($this->once())->method('promoteReshares')->with($share);
		$this->otpManager->expects($this->once())->method('deleteOTP')->with($otpId);

		$this->defaultProvider
			->expects($this->once())
			->method('delete')
			->with($share);

		$calls = [
			BeforeShareDeletedEvent::class,
			ShareDeletedEvent::class,
		];
		$this->dispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(function ($event) use (&$calls, $share): void {
				$expected = array_shift($calls);
				$this->assertInstanceOf($expected, $event);
				$this->assertEquals($share, $event->getShare());
			});

		$manager->deleteShare($share);
	}

	public function testDeleteLazyShare(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['getShareById', 'deleteChildren', 'promoteReshares'])
			->getMock();

		$manager->method('deleteChildren')->willReturn([]);

		$share = $this->manager->newShare();
		$share->setId(42)
			->setProviderId('prov')
			->setShareType(IShare::TYPE_USER)
			->setSharedWith('sharedWith')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setTarget('myTarget')
			->setNodeId(1)
			->setNodeType('file');

		$this->rootFolder->expects($this->never())->method($this->anything());

		$manager->expects($this->once())->method('deleteChildren')->with($share);
		$manager->expects($this->once())->method('promoteReshares')->with($share);

		$this->defaultProvider
			->expects($this->once())
			->method('delete')
			->with($share);

		$calls = [
			BeforeShareDeletedEvent::class,
			ShareDeletedEvent::class,
		];
		$this->dispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(function ($event) use (&$calls, $share): void {
				$expected = array_shift($calls);
				$this->assertInstanceOf($expected, $event);
				$this->assertEquals($share, $event->getShare());
			});

		$manager->deleteShare($share);
	}

	public function testDeleteNested(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['getShareById', 'promoteReshares'])
			->getMock();

		$path = $this->createMock(File::class);
		$path->method('getId')->willReturn(1);

		$share1 = $this->manager->newShare();
		$share1->setId(42)
			->setProviderId('prov')
			->setShareType(IShare::TYPE_USER)
			->setSharedWith('sharedWith1')
			->setSharedBy('sharedBy1')
			->setNode($path)
			->setTarget('myTarget1');

		$share2 = $this->manager->newShare();
		$share2->setId(43)
			->setProviderId('prov')
			->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('sharedWith2')
			->setSharedBy('sharedBy2')
			->setNode($path)
			->setTarget('myTarget2')
			->setParent(42);

		$share3 = $this->manager->newShare();
		$share3->setId(44)
			->setProviderId('prov')
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('sharedBy3')
			->setNode($path)
			->setTarget('myTarget3')
			->setParent(43);

		$this->defaultProvider
			->method('getChildren')
			->willReturnMap([
				[$share1, [$share2]],
				[$share2, [$share3]],
				[$share3, []],
			]);

		$deleteCalls = [
			$share3,
			$share2,
			$share1,
		];
		$this->defaultProvider->expects($this->exactly(3))
			->method('delete')
			->willReturnCallback(function ($share) use (&$deleteCalls): void {
				$expected = array_shift($deleteCalls);
				$this->assertEquals($expected, $share);
			});

		$dispatchCalls = [
			[BeforeShareDeletedEvent::class, $share1],
			[BeforeShareDeletedEvent::class, $share2],
			[BeforeShareDeletedEvent::class, $share3],
			[ShareDeletedEvent::class, $share3],
			[ShareDeletedEvent::class, $share2],
			[ShareDeletedEvent::class, $share1],
		];
		$this->dispatcher->expects($this->exactly(6))
			->method('dispatchTyped')
			->willReturnCallback(function ($event) use (&$dispatchCalls): void {
				$expected = array_shift($dispatchCalls);
				$this->assertInstanceOf($expected[0], $event);
				$this->assertEquals($expected[1]->getId(), $event->getShare()->getId());
			});

		$manager->deleteShare($share1);
	}

	public function testDeleteFromSelf(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['getShareById'])
			->getMock();

		$recipientId = 'unshareFrom';
		$share = $this->manager->newShare();
		$share->setId(42)
			->setProviderId('prov')
			->setShareType(IShare::TYPE_USER)
			->setSharedWith('sharedWith')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setTarget('myTarget')
			->setNodeId(1)
			->setNodeType('file');

		$this->defaultProvider
			->expects($this->once())
			->method('deleteFromSelf')
			->with($share, $recipientId);

		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with(
				$this->callBack(function (ShareDeletedFromSelfEvent $e) use ($share) {
					return $e->getShare() === $share;
				})
			);

		$manager->deleteFromSelf($share, $recipientId);
	}

	public function testDeleteChildren(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['deleteShare'])
			->getMock();

		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_USER);

		$child1 = $this->createMock(IShare::class);
		$child1->method('getShareType')->willReturn(IShare::TYPE_USER);
		$child2 = $this->createMock(IShare::class);
		$child2->method('getShareType')->willReturn(IShare::TYPE_USER);
		$child3 = $this->createMock(IShare::class);
		$child3->method('getShareType')->willReturn(IShare::TYPE_USER);

		$shares = [
			$child1,
			$child2,
			$child3,
		];

		$this->defaultProvider
			->expects($this->exactly(4))
			->method('getChildren')
			->willReturnCallback(function ($_share) use ($share, $shares) {
				if ($_share === $share) {
					return $shares;
				}
				return [];
			});

		$calls = [
			$child1,
			$child2,
			$child3,
		];
		$this->defaultProvider->expects($this->exactly(3))
			->method('delete')
			->willReturnCallback(function ($share) use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals($expected, $share);
			});

		$result = self::invokePrivate($manager, 'deleteChildren', [$share]);
		$this->assertSame($shares, $result);
	}

	public function testPromoteReshareFile(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['updateShare', 'getSharesInFolder', 'generalChecks'])
			->getMock();

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);

		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_USER);
		$share->method('getNodeType')->willReturn('folder');
		$share->method('getSharedWith')->willReturn('userB');
		$share->method('getNode')->willReturn($file);

		$reShare = $this->createMock(IShare::class);
		$reShare->method('getShareType')->willReturn(IShare::TYPE_USER);
		$reShare->method('getSharedBy')->willReturn('userB');
		$reShare->method('getSharedWith')->willReturn('userC');
		$reShare->method('getNode')->willReturn($file);

		$this->defaultProvider->method('getSharesBy')
			->willReturnCallback(function ($userId, $shareType, $node, $reshares, $limit, $offset) use ($reShare, $file) {
				$this->assertEquals($file, $node);
				if ($shareType === IShare::TYPE_USER) {
					return match ($userId) {
						'userB' => [$reShare],
					};
				} else {
					return [];
				}
			});
		$manager->method('generalChecks')->willThrowException(new GenericShareException());

		$manager->expects($this->exactly(1))->method('updateShare')->with($reShare)->willReturn($reShare);

		$this->userManager->method('userExists')->willReturn(true);
		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with('userA')->willReturn($userFolder);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn($file);

		$qb = $this->createMock(IQueryBuilder::class);
		$result = $this->createMock(IResult::class);
		$qb->method('select')
			->willReturn($qb);
		$qb->method('from')
			->willReturn($qb);
		$qb->method('andWhere')
			->willReturn($qb);
		$qb->method('expr')
			->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('executeQuery')
			->willReturn($result);
		$this->connection->method('getQueryBuilder')
			->willReturn($qb);
		$result->method('fetchAssociative')
			->willReturnOnConsecutiveCalls(
				['uid_initiator' => 'userB', 'share_type' => IShare::TYPE_USER, 'uid_owner' => 'userA', 'file_source' => 42],
				false,
			);

		self::invokePrivate($manager, 'promoteReshares', [$share]);
	}

	public function testPromoteReshare(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['updateShare', 'getSharesInFolder', 'generalChecks'])
			->getMock();

		$folder = $this->createFolderMock('/path/to/folder');

		$subFolder = $this->createFolderMock('/path/to/folder/sub');

		$otherFolder = $this->createFolderMock('/path/to/otherfolder/');

		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_USER);
		$share->method('getNodeType')->willReturn('folder');
		$share->method('getSharedWith')->willReturn('userB');
		$share->method('getNode')->willReturn($folder);

		$reShare = $this->createMock(IShare::class);
		$reShare->method('getShareType')->willReturn(IShare::TYPE_USER);
		$reShare->method('getSharedBy')->willReturn('userB');
		$reShare->method('getSharedWith')->willReturn('userC');
		$reShare->method('getNode')->willReturn($folder);

		$reShareInSubFolder = $this->createMock(IShare::class);
		$reShareInSubFolder->method('getShareType')->willReturn(IShare::TYPE_USER);
		$reShareInSubFolder->method('getSharedBy')->willReturn('userB');
		$reShareInSubFolder->method('getNode')->willReturn($subFolder);

		$reShareInOtherFolder = $this->createMock(IShare::class);
		$reShareInOtherFolder->method('getShareType')->willReturn(IShare::TYPE_USER);
		$reShareInOtherFolder->method('getSharedBy')->willReturn('userB');
		$reShareInOtherFolder->method('getNode')->willReturn($otherFolder);

		$this->defaultProvider->method('getSharesBy')
			->willReturnCallback(function ($userId, $shareType, $node, $reshares, $limit, $offset) use ($folder, $subFolder, $reShare, $reShareInSubFolder, $reShareInOtherFolder) {
				if ($shareType === IShare::TYPE_USER) {
					if ($userId === 'userB') {
						if ($node === $folder) {
							return [$reShare];
						}
						if ($node === $subFolder) {
							return [$reShareInSubFolder];
						}
					}
				}
				$this->fail();
			});
		$manager->method('generalChecks')->willThrowException(new GenericShareException());

		$calls = [
			$reShare,
			$reShareInSubFolder,
		];
		$manager->expects($this->exactly(2))
			->method('updateShare')
			->willReturnCallback(function ($share) use (&$calls): IShare {
				$expected = array_shift($calls);
				$this->assertEquals($expected, $share);
				return $expected;
			});

		$this->userManager->method('userExists')->willReturn(true);
		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with('userA')->willReturn($userFolder);
		$userFolder->method('getFirstNodeById')
			->willReturnCallback(function ($id) use ($subFolder, $otherFolder, $folder) {
				return match ($id) {
					41 => $subFolder,
					42 => $otherFolder,
					43 => $folder,
				};
			});

		$qb = $this->createMock(IQueryBuilder::class);
		$result = $this->createMock(IResult::class);
		$qb->method('select')
			->willReturn($qb);
		$qb->method('from')
			->willReturn($qb);
		$qb->method('andWhere')
			->willReturn($qb);
		$qb->method('expr')
			->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('executeQuery')
			->willReturn($result);
		$this->connection->method('getQueryBuilder')
			->willReturn($qb);
		$result->method('fetchAssociative')
			->willReturnOnConsecutiveCalls(
				['uid_initiator' => 'userB', 'share_type' => IShare::TYPE_USER, 'uid_owner' => 'userA', 'file_source' => 41],
				['uid_initiator' => 'userB', 'share_type' => IShare::TYPE_USER, 'uid_owner' => 'userA', 'file_source' => 42],
				['uid_initiator' => 'userB', 'share_type' => IShare::TYPE_USER, 'uid_owner' => 'userA', 'file_source' => 43],
				false,
			);

		self::invokePrivate($manager, 'promoteReshares', [$share]);
	}

	public function testPromoteReshareWhenUserHasAnotherShare(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['updateShare', 'getSharesInFolder', 'getSharedWith', 'generalChecks'])
			->getMock();

		$folder = $this->createFolderMock('/path/to/folder');

		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_USER);
		$share->method('getNodeType')->willReturn('folder');
		$share->method('getSharedWith')->willReturn('userB');
		$share->method('getNode')->willReturn($folder);

		$reShare = $this->createMock(IShare::class);
		$reShare->method('getShareType')->willReturn(IShare::TYPE_USER);
		$reShare->method('getNodeType')->willReturn('folder');
		$reShare->method('getSharedBy')->willReturn('userB');
		$reShare->method('getNode')->willReturn($folder);

		$this->defaultProvider->method('getSharesBy')->willReturn([$reShare]);
		$manager->method('generalChecks');

		/* No share is promoted because generalChecks does not throw */
		$manager->expects($this->never())->method('updateShare');

		$this->userManager->method('userExists')->willReturn(true);
		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with('userA')->willReturn($userFolder);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn($folder);

		$qb = $this->createMock(IQueryBuilder::class);
		$result = $this->createMock(IResult::class);
		$qb->method('select')
			->willReturn($qb);
		$qb->method('from')
			->willReturn($qb);
		$qb->method('andWhere')
			->willReturn($qb);
		$qb->method('expr')
			->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('executeQuery')
			->willReturn($result);
		$this->connection->method('getQueryBuilder')
			->willReturn($qb);
		$result->method('fetchAssociative')
			->willReturnOnConsecutiveCalls(
				['uid_initiator' => 'userB', 'share_type' => IShare::TYPE_USER, 'uid_owner' => 'userA', 'file_source' => 42],
				false,
			);

		self::invokePrivate($manager, 'promoteReshares', [$share]);
	}

	public function testPromoteReshareOfUsersInGroupShare(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['updateShare', 'getSharesInFolder', 'getSharedWith', 'generalChecks'])
			->getMock();

		$folder = $this->createFolderMock('/path/to/folder');

		$userA = $this->createMock(IUser::class);
		$userA->method('getUID')->willReturn('userA');

		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_GROUP);
		$share->method('getNodeType')->willReturn('folder');
		$share->method('getSharedWith')->willReturn('Group');
		$share->method('getNode')->willReturn($folder);
		$share->method('getShareOwner')->willReturn($userA);

		$reShare1 = $this->createMock(IShare::class);
		$reShare1->method('getShareType')->willReturn(IShare::TYPE_USER);
		$reShare1->method('getNodeType')->willReturn('folder');
		$reShare1->method('getSharedBy')->willReturn('userB');
		$reShare1->method('getNode')->willReturn($folder);

		$reShare2 = $this->createMock(IShare::class);
		$reShare2->method('getShareType')->willReturn(IShare::TYPE_USER);
		$reShare2->method('getNodeType')->willReturn('folder');
		$reShare2->method('getSharedBy')->willReturn('userC');
		$reShare2->method('getNode')->willReturn($folder);

		$userB = $this->createMock(IUser::class);
		$userB->method('getUID')->willReturn('userB');
		$userC = $this->createMock(IUser::class);
		$userC->method('getUID')->willReturn('userC');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$userB, $userC]);
		$this->groupManager->method('get')->with('Group')->willReturn($group);

		$this->defaultProvider->method('getSharesBy')
			->willReturnCallback(function ($userId, $shareType, $node, $reshares, $limit, $offset) use ($reShare1, $reShare2) {
				if ($shareType === IShare::TYPE_USER) {
					return match ($userId) {
						'userB' => [$reShare1],
						'userC' => [$reShare2],
					};
				} else {
					return [];
				}
			});
		$manager->method('generalChecks')->willThrowException(new GenericShareException());

		$manager->method('getSharedWith')->willReturn([]);

		$this->userManager->method('userExists')->willReturn(true);
		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with('userA')->willReturn($userFolder);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn($folder);

		$calls = [
			$reShare1,
			$reShare2,
		];
		$manager->expects($this->exactly(2))
			->method('updateShare')
			->willReturnCallback(function ($share) use (&$calls): IShare {
				$expected = array_shift($calls);
				$this->assertEquals($expected, $share);
				return $expected;
			});

		$qb = $this->createMock(IQueryBuilder::class);
		$result = $this->createMock(IResult::class);
		$qb->method('select')
			->willReturn($qb);
		$qb->method('from')
			->willReturn($qb);
		$qb->method('andWhere')
			->willReturn($qb);
		$qb->method('expr')
			->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('executeQuery')
			->willReturn($result);
		$this->connection->method('getQueryBuilder')
			->willReturn($qb);
		$result->method('fetchAssociative')
			->willReturnOnConsecutiveCalls(
				['uid_initiator' => 'userB', 'share_type' => IShare::TYPE_USER, 'uid_owner' => 'userA', 'file_source' => 42],
				['uid_initiator' => 'userC', 'share_type' => IShare::TYPE_USER, 'uid_owner' => 'userA', 'file_source' => 42],
				false,
			);

		self::invokePrivate($manager, 'promoteReshares', [$share]);
	}

	public function testGetShareById(): void {
		$share = $this->createMock(IShare::class);

		$this->defaultProvider
			->expects($this->once())
			->method('getShareById')
			->with(42)
			->willReturn($share);

		$this->assertEquals($share, $this->manager->getShareById('default:42'));
	}

	public function testGetShareByIdOfDisabledInitiatorAsShareOwner(): void {
		$this->config->method('getAppValue')
			->willReturnMap([
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_USER)
			->setShareOwner('owner')
			->setSharedBy('initiator')
			->setSharedWith('recipient');

		$this->userManager->method('get')->willReturnMap([
			['owner', $this->createEnabledUser(true)],
			['initiator', $this->createEnabledUser(false)],
		]);

		$this->defaultProvider
			->expects($this->once())
			->method('getShareById')
			->with('42', 'owner')
			->willReturn($share);

		$this->assertSame($share, $this->manager->getShareById('default:42', 'owner'));
	}

	public function testGetShareByIdOfDisabledInitiatorAsOtherUser(): void {
		$this->expectException(ShareNotFound::class);
		$this->expectExceptionMessage('The requested share does not exist anymore');

		$this->config->method('getAppValue')
			->willReturnMap([
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_USER)
			->setShareOwner('owner')
			->setSharedBy('initiator')
			->setSharedWith('recipient');

		$this->userManager->method('get')->willReturnMap([
			['owner', $this->createEnabledUser(true)],
			['initiator', $this->createEnabledUser(false)],
		]);

		$this->defaultProvider
			->expects($this->once())
			->method('getShareById')
			->with('42', 'recipient')
			->willReturn($share);

		$this->manager->getShareById('default:42', 'recipient');
	}

	public function testGetExpiredShareById(): void {
		$this->expectException(ShareNotFound::class);

		$manager = $this->createManagerMock()
			->onlyMethods(['deleteShare'])
			->getMock();

		$date = new \DateTime();
		$date->setTime(0, 0, 0);
		$date->sub(new \DateInterval('P1D'));

		$share = $this->manager->newShare();
		$share->setExpirationDate($date)
			->setShareType(IShare::TYPE_LINK);

		$this->defaultProvider->expects($this->once())
			->method('getShareById')
			->with('42')
			->willReturn($share);

		$manager->expects($this->once())
			->method('deleteShare')
			->with($share);

		$manager->getShareById('default:42');
	}

	public function testVerifyPasswordNullButEnforced(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Passwords are enforced for link and mail shares');

		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', ''],
		]);

		$this->appConfig->method('getValueBool')->willReturnMap([
			['core', 'shareapi_enable_link_password_by_default', true],
			['core', 'shareapi_enforce_links_password', true],
		]);

		self::invokePrivate($this->manager, 'verifyPassword', [null, null]);
	}

	public function testVerifyPasswordEnforcedWithoutDefaultPrompt(): void {
		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', ''],
		]);

		$this->appConfig->method('getValueBool')->willReturnMap([
			['core', 'shareapi_enable_link_password_by_default', false],
			['core', 'shareapi_enforce_links_password', true],
		]);

		$result = self::invokePrivate($this->manager, 'verifyPassword', [null, null]);
		$this->assertNull($result);
	}

	public function testVerifyPasswordNotEnforcedGroup(): void {
		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', '["admin"]'],
			['core', 'shareapi_enforce_links_password', 'no', 'yes'],
		]);

		$this->appConfig->method('getValueBool')->willReturnMap([
			['core', 'shareapi_enable_link_password_by_default', true],
			['core', 'shareapi_enforce_links_password', true],
		]);

		// Create admin user
		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->method('getUserGroupIds')->with($user)->willReturn(['admin']);

		$result = self::invokePrivate($this->manager, 'verifyPassword', [null, null]);
		$this->assertNull($result);
	}

	public function testVerifyPasswordNotEnforcedMultipleGroups(): void {
		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', '["admin", "special"]'],
			['core', 'shareapi_enforce_links_password', 'no', 'yes'],
		]);

		$this->appConfig->method('getValueBool')->willReturnMap([
			['core', 'shareapi_enable_link_password_by_default', true],
			['core', 'shareapi_enforce_links_password', true],
		]);

		// Create admin user
		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->method('getUserGroupIds')->with($user)->willReturn(['special']);

		$result = self::invokePrivate($this->manager, 'verifyPassword', [null, null]);
		$this->assertNull($result);
	}

	public function testVerifyPasswordNull(): void {
		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', ''],
			['core', 'shareapi_enforce_links_password', 'no', 'no'],
		]);

		$result = self::invokePrivate($this->manager, 'verifyPassword', [null, null]);
		$this->assertNull($result);
	}

	public function testVerifyPasswordHook(): void {
		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', ''],
			['core', 'shareapi_enforce_links_password', 'no', 'no'],
		]);

		$this->dispatcher->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(function (Event $event): void {
				$this->assertInstanceOf(ValidatePasswordPolicyEvent::class, $event);
				/** @var ValidatePasswordPolicyEvent $event */
				$this->assertSame('password', $event->getPassword());
			}
			);

		$result = self::invokePrivate($this->manager, 'verifyPassword', ['password', null]);
		$this->assertNull($result);
	}

	public function testVerifyPasswordHookFails(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('password not accepted');

		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', ''],
			['core', 'shareapi_enforce_links_password', 'no', 'no'],
		]);

		$this->dispatcher->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(function (Event $event): void {
				$this->assertInstanceOf(ValidatePasswordPolicyEvent::class, $event);
				/** @var ValidatePasswordPolicyEvent $event */
				$this->assertSame('password', $event->getPassword());
				throw new HintException('password not accepted');
			}
			);

		self::invokePrivate($this->manager, 'verifyPassword', ['password', null]);
	}

	public function testCreateShareGivesOneTimePasswordShareAnInternalPassword(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['generalChecks', 'pathCreateChecks', 'validateExpirationDateLink', 'verifyPassword', 'setLinkParent'])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');
		$storage = $this->createMock(IStorage::class);
		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getId')->willReturn(1);
		$path->method('getStorage')->willReturn($storage);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_LINK)
			->setNode($path)
			->setSharedBy('sharedBy')
			->setPermissions(Constants::PERMISSION_ALL)
			->setOneTimePassword((new OneTimePassword('mock', 'someone@example.com'))->setId(5));

		$manager->method('validateExpirationDateLink')->willReturnArgument(0);
		$this->secureRandom->method('generate')->willReturn('internal-password');
		$this->defaultProvider->method('create')->willReturnCallback(fn (Share $share) => $share->setId(42));

		$created = $manager->createShare($share);

		$this->assertTrue($created->isPasswordHashed());
		$this->assertTrue(Server::get(IHasher::class)->verify('internal-password', $created->getPassword()));
	}

	public function testVerifyPasswordSkipsChecksForOneTimePasswords(): void {
		$this->config->method('getAppValue')->willReturnMap([
			['core', 'shareapi_enforce_links_password_excluded_groups', '', ''],
			['core', 'shareapi_enforce_links_password', 'no', 'yes'],
		]);

		$this->dispatcher->expects($this->never())->method('dispatchTyped');

		$result = self::invokePrivate($this->manager, 'verifyPassword', ['internal password', new OneTimePassword('mock', 'rec')]);
		$this->assertNull($result);
	}

	public function createShare($id, int $type, ?Node $node, $sharedWith, $sharedBy, $shareOwner,
		int $permissions, $expireDate = null, $password = null, $attributes = null): IShare&MockObject {
		$share = $this->createMock(IShare::class);

		$share->method('getShareType')->willReturn($type);
		$share->method('getSharedWith')->willReturn($sharedWith);
		$share->method('getSharedBy')->willReturn($sharedBy);
		$share->method('getShareOwner')->willReturn($shareOwner);
		if ($node) {
			$share->method('getNode')->willReturn($node);
			if ($node->getId()) {
				$share->method('getNodeId')->willReturn($node->getId());
			}
		} else {
			$share->method('getNode')->willReturnCallback(function (): never {
				throw new NotFoundException();
			});
		}
		$share->method('getPermissions')->willReturn($permissions);
		$share->method('getAttributes')->willReturn($attributes);
		$share->method('getExpirationDate')->willReturn($expireDate);
		$share->method('getPassword')->willReturn($password);
		$share->method('isPasswordProtected')->willReturn(!empty($password));

		return $share;
	}

	private function createEnabledUser(bool $enabled): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn($enabled);

		return $user;
	}

	public static function dataGeneralChecks(): array {
		$user0 = 'user0';
		$user2 = 'user1';
		$group0 = 'group0';

		$file = [
			File::class,
			[
				'getId' => 108,
			],
			'default',
		];

		$node = [
			Node::class,
			[
				'getId' => 108,
			],
			'default',
		];

		$data = [
			[[null, IShare::TYPE_USER, $file, null, $user0, $user0, 31, null, null], 'Share recipient is not a valid user', true],
			[[null, IShare::TYPE_USER, $file, $group0, $user0, $user0, 31, null, null], 'Share recipient is not a valid user', true],
			[[null, IShare::TYPE_USER, $file, 'foo@bar.com', $user0, $user0, 31, null, null], 'Share recipient is not a valid user', true],
			[[null, IShare::TYPE_GROUP, $file, null, $user0, $user0, 31, null, null], 'Share recipient is not a valid group', true],
			[[null, IShare::TYPE_GROUP, $file, $user2, $user0, $user0, 31, null, null], 'Share recipient is not a valid group', true],
			[[null, IShare::TYPE_GROUP, $file, 'foo@bar.com', $user0, $user0, 31, null, null], 'Share recipient is not a valid group', true],
			[[null, IShare::TYPE_LINK, $file, $user2, $user0, $user0, 31, null, null], 'Share recipient should be empty', true],
			[[null, IShare::TYPE_LINK, $file, $group0, $user0, $user0, 31, null, null], 'Share recipient should be empty', true],
			[[null, IShare::TYPE_LINK, $file, 'foo@bar.com', $user0, $user0, 31, null, null], 'Share recipient should be empty', true],
			[[null, -1, $file, null, $user0, $user0, 31, null, null], 'Unknown share type', true],

			[[null, IShare::TYPE_USER, $file, $user2, null, $user0, 31, null, null], 'Share initiator must be set', true],
			[[null, IShare::TYPE_GROUP, $file, $group0, null, $user0, 31, null, null], 'Share initiator must be set', true],
			[[null, IShare::TYPE_LINK, $file, null, null, $user0, 31, null, null], 'Share initiator must be set', true],

			[[null, IShare::TYPE_USER, $file, $user0, $user0, $user0, 31, null, null], 'Cannot share with yourself', true],

			[[null, IShare::TYPE_USER, null, $user2, $user0, $user0, 31, null, null], 'Shared path must be set', true],
			[[null, IShare::TYPE_GROUP, null, $group0, $user0, $user0, 31, null, null], 'Shared path must be set', true],
			[[null, IShare::TYPE_LINK, null, null, $user0, $user0, 31, null, null], 'Shared path must be set', true],

			[[null, IShare::TYPE_USER, $node, $user2, $user0, $user0, 31, null, null], 'Shared path must be either a file or a folder', true],
			[[null, IShare::TYPE_GROUP, $node, $group0, $user0, $user0, 31, null, null], 'Shared path must be either a file or a folder', true],
			[[null, IShare::TYPE_LINK, $node, null, $user0, $user0, 31, null, null], 'Shared path must be either a file or a folder', true],
		];

		$nonShareAble = [
			Folder::class,
			[
				'getId' => 108,
				'isShareable' => false,
				'getPermissions' => Constants::PERMISSION_READ,
				'getPath' => 'path',
				'getName' => 'name',
				'getOwner' => $user0,
			],
			'default',
		];

		$data[] = [[null, IShare::TYPE_USER, $nonShareAble, $user2, $user0, $user0, 31, null, null], 'You are not allowed to share "name".', true];
		$data[] = [[null, IShare::TYPE_GROUP, $nonShareAble, $group0, $user0, $user0, 31, null, null], 'You are not allowed to share "name".', true];
		$data[] = [[null, IShare::TYPE_LINK, $nonShareAble, null, $user0, $user0, 31, null, null], 'You are not allowed to share "name".', true];

		$limitedPermissions = [
			File::class,
			[
				'isShareable' => true,
				'getPermissions' => Constants::PERMISSION_READ | Constants::PERMISSION_SHARE,
				'getId' => 108,
				'getPath' => 'path',
				'getName' => 'name',
				'getOwner' => $user0,
			],
			'default',
		];

		$limitedPermissions[1]['getMountPoint'] = IMovableMount::class;

		// increase permissions of a re-share
		$data[] = [[null, IShare::TYPE_GROUP, $limitedPermissions, $group0, $user0, $user0, 19, null, null], 'You cannot share "path" with more permission than you have yourself.', true];
		$data[] = [[null, IShare::TYPE_USER, $limitedPermissions, $user2, $user0, $user0, 3, null, null], 'You cannot share "path" with more permission than you have yourself.', true];

		$nonMoveableMountPermissions = [
			Folder::class,
			[
				'isShareable' => true,
				'getPermissions' => Constants::PERMISSION_READ,
				'getId' => 108,
				'getPath' => 'path',
				'getName' => 'name',
				'getInternalPath' => '',
				'getOwner' => $user0,
			],
			'allPermissions',
		];

		$data[] = [[null, IShare::TYPE_USER, $nonMoveableMountPermissions, $user2, $user0, $user0, 11, null, null], 'You cannot share "path" with more permission than you have yourself.', false];
		$data[] = [[null, IShare::TYPE_GROUP, $nonMoveableMountPermissions, $group0, $user0, $user0, 11, null, null], 'You cannot share "path" with more permission than you have yourself.', false];

		$rootFolder = [
			Folder::class,
			[
				'isShareable' => true,
				'getPermissions' => Constants::PERMISSION_ALL,
				'getId' => 42,
			],
			'none',
		];

		$data[] = [[null, IShare::TYPE_USER, $rootFolder, $user2, $user0, $user0, 30, null, null], 'You cannot share your home folder.', true];
		$data[] = [[null, IShare::TYPE_GROUP, $rootFolder, $group0, $user0, $user0, 2, null, null], 'You cannot share your home folder.', true];
		$data[] = [[null, IShare::TYPE_LINK, $rootFolder, null, $user0, $user0, 16, null, null], 'You cannot share your home folder.', true];

		$allPermissionsFiles = [
			File::class,
			[
				'isShareable' => true,
				'getPermissions' => Constants::PERMISSION_ALL,
				'getId' => 108,
				'getOwner' => $user0,
			],
			'default',
		];

		// test invalid CREATE or DELETE permissions
		$data[] = [[null, IShare::TYPE_USER, $allPermissionsFiles, $user2, $user0, $user0, Constants::PERMISSION_ALL, null, null], 'File cannot be shared with delete permission.', true];
		$data[] = [[null, IShare::TYPE_GROUP, $allPermissionsFiles, $group0, $user0, $user0, Constants::PERMISSION_READ | Constants::PERMISSION_CREATE, null, null], 'File cannot be shared with create permission.', true];
		$data[] = [[null, IShare::TYPE_LINK, $allPermissionsFiles, null, $user0, $user0, Constants::PERMISSION_READ | Constants::PERMISSION_DELETE, null, null], 'File cannot be shared with delete permission.', true];

		$allPermissions = [
			Folder::class,
			[
				'isShareable' => true,
				'getPermissions' => Constants::PERMISSION_ALL,
				'getId' => 108,
				'getOwner' => $user0,
			],
			'default',
		];

		$data[] = [[null, IShare::TYPE_USER, $allPermissions, $user2, $user0, $user0, 30, null, null], 'File share needs at least read permission.', true];
		$data[] = [[null, IShare::TYPE_GROUP, $allPermissions, $group0, $user0, $user0, 2, null, null], 'File share needs at least read permission.', true];

		// test invalid permissions
		$data[] = [[null, IShare::TYPE_USER, $allPermissions, $user2, $user0, $user0, 32, null, null], 'Valid permissions are required for sharing', true];
		$data[] = [[null, IShare::TYPE_GROUP, $allPermissions, $group0, $user0, $user0, 63, null, null], 'Valid permissions are required for sharing', true];
		$data[] = [[null, IShare::TYPE_LINK, $allPermissions, null, $user0, $user0, -1, null, null], 'Valid permissions are required for sharing', true];

		// working shares
		$data[] = [[null, IShare::TYPE_USER, $allPermissions, $user2, $user0, $user0, 31, null, null], null, false];
		$data[] = [[null, IShare::TYPE_GROUP, $allPermissions, $group0, $user0, $user0, 3, null, null], null, false];
		$data[] = [[null, IShare::TYPE_LINK, $allPermissions, null, $user0, $user0, 17, null, null], null, false];

		$remoteFile = [
			Folder::class,
			[
				'isShareable' => true,
				'getPermissions' => Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE | Constants::PERMISSION_SHARE,
				'getId' => 108,
				'getOwner' => $user0,
			],
			'remote',
		];

		$data[] = [[null, IShare::TYPE_REMOTE, $remoteFile, $user2, $user0, $user0, 1, null, null], null, false];
		$data[] = [[null, IShare::TYPE_REMOTE, $remoteFile, $user2, $user0, $user0, 3, null, null], null, false];
		$data[] = [[null, IShare::TYPE_REMOTE, $remoteFile, $user2, $user0, $user0, 31, null, null], 'You cannot share "" with more permission than you have yourself.', true];

		return $data;
	}

	private function createNodeMock(string $class, array $methods, string $storageType): MockObject {
		$mock = $this->createMock($class);
		foreach ($methods as $methodName => $return) {
			if ($methodName === 'getOwner') {
				$uid = $return;
				$return = $this->createMock(IUser::class);
				$return->method('getUID')
					->willReturn($uid);
			} elseif ($methodName === 'getMountPoint') {
				$return = $this->createMock($return);
			}
			$mock->method($methodName)->willReturn($return);
		}
		switch ($storageType) {
			case 'default':
				$storage = $this->createMock(IStorage::class);
				$storage->method('instanceOfStorage')
					->with('\OCA\Files_Sharing\External\Storage')
					->willReturn(false);
				break;
			case 'allPermissions':
				$storage = $this->createMock(IStorage::class);
				$storage->method('instanceOfStorage')
					->with('\OCA\Files_Sharing\External\Storage')
					->willReturn(false);
				$storage->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
				break;
			case 'none':
				$storage = false;
				break;
			case 'remote':
				$storage = $this->createMock(IStorage::class);
				$storage->method('instanceOfStorage')
					->with('\OCA\Files_Sharing\External\Storage')
					->willReturn(true);
				break;
			default:
				throw new \Exception('Unknown storage type ' . $storageType);
		}
		if ($storage === false) {
			$mock->expects(self::never())->method('getStorage');
		} else {
			$mock->method('getStorage')
				->willReturn($storage);
		}

		return $mock;
	}

	#[DataProvider('dataGeneralChecks')]
	public function testGeneralChecks(array $shareParams, ?string $exceptionMessage, bool $exception): void {
		if ($shareParams[2] !== null) {
			$shareParams[2] = $this->createNodeMock(...$shareParams[2]);
		}
		$share = $this->createShare(...$shareParams);

		$thrown = null;

		$this->userManager->method('userExists')->willReturnCallBack(fn (string $userId) => $userId === 'user0' || $userId === 'user1');

		$this->userManager->method('get')->willReturnMap([
			['user0', $this->createEnabledUser(true)],
			['user1', $this->createEnabledUser(true)],
		]);

		$this->groupManager->method('groupExists')->willReturnMap([
			['group0', true],
		]);

		$userFolder = $this->createMock(IUserFolder::class);

		$userFolder
			->method('getId')
			->willReturn(42);

		$userFolder
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);

		// Id 108 is used in the data to refer to the node of the share.
		try {
			$node = $share->getNode();
		} catch (NotFoundException $e) {
			$node = null;
		}

		$userFolder
			->method('getById')
			->willReturnMap([
				[108, $node !== null ? [$node] : []],
				[42, [$userFolder]],
			]);

		$userFolder
			->method('getFirstNodeById')
			->willReturnMap([
				[108, $node],
				[42, $userFolder],
			]);

		$userFolder
			->method('getRelativePath')
			->willReturnArgument(0);

		$this->rootFolder
			->method('getUserFolder')
			->willReturn($userFolder);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_group_sharing', 'yes', 'yes'],
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '[]'],
				['files_sharing', 'outgoing_server2server_share_enabled', 'yes', 'yes'],
			]);

		try {
			self::invokePrivate($this->manager, 'generalChecks', [$share]);
			$thrown = false;
		} catch (GenericShareException $e) {
			$this->assertEquals($exceptionMessage, $e->getHint());
			$thrown = true;
		} catch (\InvalidArgumentException $e) {
			$this->assertEquals($exceptionMessage, $e->getMessage());
			$thrown = true;
		}

		$this->assertSame($exception, $thrown);
	}

	public function testGeneralCheckShareRoot(): void {
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('You cannot share your home folder.');

		$this->userManager->method('userExists')->willReturnMap([
			['user0', true],
			['user1', true],
		]);

		$this->userManager->method('get')->willReturnMap([
			['user0', $this->createEnabledUser(true)],
			['user1', $this->createEnabledUser(true)],
		]);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('isSubNode')
			->with($userFolder)
			->willReturn(false);
		$userFolder
			->method('getId')
			->willReturn(42);
		$userFolder
			->method('getById')
			->with(42)
			->willReturn([$userFolder]);
		$userFolder
			->method('getFirstNodeById')
			->with(42)
			->willReturn($userFolder);
		$userFolder
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$userFolder
			->method('isShareable')
			->willReturn(true);

		$this->rootFolder
			->method('getUserFolder')
			->willReturn($userFolder);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_USER)
			->setSharedWith('user0')
			->setSharedBy('user1')
			->setNode($userFolder)
			->setPermissions(Constants::PERMISSION_ALL);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public static function validateExpirationDateInternalProvider() {
		return [[IShare::TYPE_USER], [IShare::TYPE_REMOTE], [IShare::TYPE_REMOTE_GROUP]];
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalInPast($shareType): void {
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('Expiration date is in the past');

		// Expire date in the past
		$past = new \DateTime();
		$past->sub(new \DateInterval('P1D'));

		$share = $this->manager->newShare();
		$share->setShareType($shareType);
		$share->setExpirationDate($past);

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalEnforceButNotSet($shareType): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Expiration date is enforced');

		$share = $this->manager->newShare();
		$share->setProviderId('foo')->setId('bar');
		$share->setShareType($shareType);
		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_enforce_internal_expire_date', 'no', 'yes'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_enforce_remote_expire_date', 'no', 'yes'],
				]);
		}

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalEnforceButNotEnabledAndNotSet($shareType): void {
		$share = $this->manager->newShare();
		$share->setProviderId('foo')->setId('bar');
		$share->setShareType($shareType);

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_internal_expire_date', 'no', 'yes'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_remote_expire_date', 'no', 'yes'],
				]);
		}

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertNull($share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalEnforceButNotSetNewShare($shareType): void {
		$share = $this->manager->newShare();
		$share->setShareType($shareType);

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_internal_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
					['core', 'internal_defaultExpDays', '3', '3'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_remote_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
					['core', 'remote_defaultExpDays', '3', '3'],
				]);
		}

		$expected = new \DateTime('now', $this->timezone);
		$expected->setTime(23, 59, 59);
		$expected->add(new \DateInterval('P3D'));

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertNotNull($share->getExpirationDate());
		$this->assertEquals($expected, $share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalEnforceRelaxedDefaultButNotSetNewShare($shareType): void {
		$share = $this->manager->newShare();
		$share->setShareType($shareType);

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_internal_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
					['core', 'internal_defaultExpDays', '3', '1'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_remote_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
					['core', 'remote_defaultExpDays', '3', '1'],
				]);
		}

		$expected = new \DateTime('now', $this->timezone);
		$expected->setTime(23, 59, 59);
		$expected->add(new \DateInterval('P1D'));

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertNotNull($share->getExpirationDate());
		$this->assertEquals($expected, $share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalEnforceTooFarIntoFuture($shareType): void {
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('Cannot set expiration date more than 3 days in the future');

		$future = new \DateTime();
		$future->add(new \DateInterval('P7D'));

		$share = $this->manager->newShare();
		$share->setShareType($shareType);
		$share->setExpirationDate($future);

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_internal_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_remote_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
				]);
		}

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalEnforceValid($shareType): void {
		$future = new \DateTime('now', $this->dateTimeZone->getTimeZone());
		$future->add(new \DateInterval('P2D'));
		$future->setTime(1, 2, 3);

		$share = $this->manager->newShare();
		$share->setShareType($shareType);
		$share->setExpirationDate($future);

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_internal_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_enforce_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_remote_expire_after_n_days', '7', '3'],
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
				]);
		}

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertEquals($future, $share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalNoDefault($shareType): void {
		$date = new \DateTime('now', $this->dateTimeZone->getTimeZone());
		$date->add(new \DateInterval('P5D'));
		$date->setTime(1, 2, 3);

		$share = $this->manager->newShare();
		$share->setShareType($shareType);
		$share->setExpirationDate($date);

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertEquals($date, $share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalNoDateNoDefault($shareType): void {

		$share = $this->manager->newShare();
		$share->setShareType($shareType);
		$share->setPassword('password');

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertNull($share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalNoDateDefault($shareType): void {
		$share = $this->manager->newShare();
		$share->setShareType($shareType);

		$expected = new \DateTime('now', $this->timezone);
		$expected->setTime(23, 59, 59);
		$expected->add(new \DateInterval('P3D'));
		$expected->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_internal_expire_after_n_days', '7', '3'],
					['core', 'internal_defaultExpDays', '3', '3'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_remote_expire_after_n_days', '7', '3'],
					['core', 'remote_defaultExpDays', '3', '3'],
				]);
		}

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertEquals($expected, $share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalDefault($shareType): void {
		$future = new \DateTime('now', $this->timezone);
		$future->add(new \DateInterval('P5D'));
		$future->setTime(1, 2, 3);

		$share = $this->manager->newShare();
		$share->setShareType($shareType);
		$share->setExpirationDate($future);

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_internal_expire_after_n_days', '7', '3'],
					['core', 'internal_defaultExpDays', '3', '1'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_remote_expire_after_n_days', '7', '3'],
					['core', 'remote_defaultExpDays', '3', '1'],
				]);
		}

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertEquals($future, $share->getExpirationDate());
	}

	#[DataProvider('validateExpirationDateInternalProvider')]
	public function testValidateExpirationDateInternalExistingShareNoDefault($shareType): void {
		$share = $this->manager->newShare();
		$share->setShareType($shareType);
		$share->setId('42')->setProviderId('foo');

		if ($shareType === IShare::TYPE_USER) {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_internal_expire_date', 'no', 'yes'],
					['core', 'shareapi_internal_expire_after_n_days', '7', '6'],
				]);
		} else {
			$this->config->method('getAppValue')
				->willReturnMap([
					['core', 'shareapi_default_remote_expire_date', 'no', 'yes'],
					['core', 'shareapi_remote_expire_after_n_days', '7', '6'],
				]);
		}

		self::invokePrivate($this->manager, 'validateExpirationDateInternal', [$share]);

		$this->assertEquals(null, $share->getExpirationDate());
	}

	public function testValidateExpirationDateInPast(): void {
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('Expiration date is in the past');

		// Expire date in the past
		$past = new \DateTime();
		$past->sub(new \DateInterval('P1D'));

		$share = $this->manager->newShare();
		$share->setExpirationDate($past);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);
	}

	public function testValidateExpirationDateEnforceButNotSet(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Expiration date is enforced');

		$share = $this->manager->newShare();
		$share->setProviderId('foo')->setId('bar');

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', true],
			]);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);
	}

	public function testValidateExpirationDateEnforceButNotEnabledAndNotSet(): void {
		$share = $this->manager->newShare();
		$share->setProviderId('foo')->setId('bar');

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enforce_expire_date', 'no', 'yes'],
			]);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertNull($share->getExpirationDate());
	}

	public function testValidateExpirationDateEnforceButNotSetNewShare(): void {
		$share = $this->manager->newShare();

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '3'],
				['core', 'link_defaultExpDays', '3', '3'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', true],
			]);

		$expected = new \DateTime('now', $this->timezone);
		$expected->setTime(23, 59, 59);
		$expected->add(new \DateInterval('P3D'));

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertNotNull($share->getExpirationDate());
		$this->assertEquals($expected, $share->getExpirationDate());
	}

	public function testValidateExpirationDateEnforceRelaxedDefaultButNotSetNewShare(): void {
		$share = $this->manager->newShare();

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '3'],
				['core', 'link_defaultExpDays', '3', '1'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', true],
			]);

		$expected = new \DateTime('now', $this->timezone);
		$expected->setTime(23, 59, 59);
		$expected->add(new \DateInterval('P1D'));

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertNotNull($share->getExpirationDate());
		$this->assertEquals($expected, $share->getExpirationDate());
	}

	public function testValidateExpirationDateEnforceTooFarIntoFuture(): void {
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('Cannot set expiration date more than 3 days in the future');

		$future = new \DateTime();
		$future->add(new \DateInterval('P7D'));

		$share = $this->manager->newShare();
		$share->setExpirationDate($future);

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '3'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', true],
			]);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);
	}

	public function testValidateExpirationDateEnforceValid(): void {
		$future = new \DateTime('now', $this->timezone);
		$future->add(new \DateInterval('P2D'));
		$future->setTime(1, 2, 3);

		$share = $this->manager->newShare();
		$share->setExpirationDate($future);

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '3'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', true],
			]);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertEquals($future, $share->getExpirationDate());
	}

	public function testValidateExpirationDateNoDefault(): void {
		$date = new \DateTime('now', $this->timezone);
		$date->add(new \DateInterval('P5D'));
		$date->setTime(1, 2, 3);

		$expected = clone $date;
		$expected->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		$share = $this->manager->newShare();
		$share->setExpirationDate($date);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertEquals($expected, $share->getExpirationDate());
	}

	public function testValidateExpirationDateNoDateNoDefault(): void {

		$share = $this->manager->newShare();
		$share->setPassword('password');

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertNull($share->getExpirationDate());
	}

	public function testValidateExpirationDateNoDateDefault(): void {
		$share = $this->manager->newShare();

		$expected = new \DateTime('now', $this->timezone);
		$expected->add(new \DateInterval('P3D'));
		$expected->setTime(23, 59, 59);
		$expected->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '3'],
				['core', 'link_defaultExpDays', '3', '3'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', false],
			]);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertEquals($expected, $share->getExpirationDate());
	}

	public function testValidateExpirationDateDefault(): void {
		$future = new \DateTime('now', $this->timezone);
		$future->add(new \DateInterval('P5D'));
		$future->setTime(1, 2, 3);

		$expected = clone $future;
		$expected->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		$share = $this->manager->newShare();
		$share->setExpirationDate($future);

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '3'],
				['core', 'link_defaultExpDays', '3', '1'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', false],
			]);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertEquals($expected, $share->getExpirationDate());
	}

	public function testValidateExpirationNegativeOffsetTimezone(): void {
		$this->timezone = new \DateTimeZone('Pacific/Tahiti');
		$future = new \DateTime();
		$future->add(new \DateInterval('P5D'));

		$expected = clone $future;
		$expected->setTimezone($this->timezone);
		$expected->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		$share = $this->manager->newShare();
		$share->setExpirationDate($future);

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '3'],
				['core', 'link_defaultExpDays', '3', '1'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', false],
			]);

		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertEquals($expected, $share->getExpirationDate());
	}

	public function testValidateExpirationDateExistingShareNoDefault(): void {
		$share = $this->manager->newShare();

		$share->setId('42')->setProviderId('foo');

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_expire_after_n_days', '7', '6'],
			]);

		$this->appConfig->method('getValueBool')
			->willReturnMap([
				['core', 'shareapi_default_expire_date', true],
				['core', 'shareapi_enforce_expire_date', false],
			]);
		self::invokePrivate($this->manager, 'validateExpirationDateLink', [$share]);

		$this->assertEquals(null, $share->getExpirationDate());
	}

	public function testUserCreateChecksShareWithGroupMembersOnlyDifferentGroups(): void {
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('Sharing is only allowed with group members');

		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('sharedBy')
			->willReturn($userFolder);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_USER)
			->setSharedBy('sharedBy')
			->setSharedWith('sharedWith')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_ALL);

		$sharedBy = $this->createEnabledUser(true);
		$sharedWith = $this->createEnabledUser(true);

		$this->groupManager
			->method('getUserGroupIds')
			->willReturnMap(
				[
					[$sharedBy, ['group1']],
					[$sharedWith, ['group2']],
				]
			);

		$this->userManager->method('userExists')->willReturnMap([
			['sharedBy', true],
			['sharedWith', true],
		]);

		$this->userManager->method('get')->willReturnMap([
			['sharedBy', $sharedBy],
			['sharedWith', $sharedWith],
		]);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_only_share_with_group_members', 'no', 'yes'],
				['core', 'shareapi_only_share_with_group_members_exclude_group_list', '', '[]'],
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testUserCreateChecksShareWithGroupMembersOnlySharedGroup(): void {
		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('sharedBy')
			->willReturn($userFolder);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_USER)
			->setSharedBy('sharedBy')
			->setSharedWith('sharedWith')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_ALL);

		$sharedBy = $this->createEnabledUser(true);
		$sharedBy
			->method('getUID')
			->willReturn('sharedBy');
		$sharedWith = $this->createEnabledUser(true);

		$this->groupManager
			->method('getUserGroupIds')
			->willReturnMap(
				[
					[$sharedBy, ['group1', 'group3']],
					[$sharedWith, ['group2', 'group3']],
				]
			);

		$this->userManager
			->method('get')
			->willReturnMap([
				['sharedBy', $sharedBy],
				['sharedWith', $sharedWith],
			]);

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['sharedBy', true],
				['sharedWith', true],
			]);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_only_share_with_group_members', 'no', 'yes'],
				['core', 'shareapi_only_share_with_group_members_exclude_group_list', '', '[]'],
			]);

		$this->defaultProvider
			->method('getSharesByPath')
			->with($node)
			->willReturn([]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testUserCreateChecksIdenticalShareExists(): void {
		$this->expectException(AlreadySharedException::class);
		$this->expectExceptionMessage('Sharing name.txt failed, because this item is already shared with the account user');

		$share = $this->manager->newShare();
		$share->setSharedWithDisplayName('user');
		$share2 = $this->manager->newShare();

		$sharedWith = $this->createMock(IUser::class);
		$path = $this->createMock(Node::class);

		$share->setSharedWith('sharedWith')->setNode($path)
			->setProviderId('foo')->setId('bar');

		$share2->setSharedWith('sharedWith')->setNode($path)
			->setProviderId('foo')->setId('baz');

		$this->defaultProvider
			->method('getSharesByPath')
			->with($path)
			->willReturn([$share2]);

		$path->method('getName')
			->willReturn('name.txt');

		self::invokePrivate($this->manager, 'userCreateChecks', [$share]);
	}

	public function testUserCreateChecksIdenticalPathSharedViaGroup(): void {
		$this->expectException(AlreadySharedException::class);
		$this->expectExceptionMessage('Sharing name2.txt failed, because this item is already shared with the account userName');

		$share = $this->manager->newShare();

		$sharedWith = $this->createMock(IUser::class);
		$sharedWith->method('getUID')->willReturn('sharedWith');

		$this->userManager->method('get')->with('sharedWith')->willReturn($sharedWith);

		$path = $this->createMock(Node::class);

		$share->setSharedWith('sharedWith')
			->setNode($path)
			->setShareOwner('shareOwner')
			->setSharedWithDisplayName('userName')
			->setProviderId('foo')
			->setId('bar');

		$share2 = $this->manager->newShare();
		$share2->setShareType(IShare::TYPE_GROUP)
			->setShareOwner('shareOwner2')
			->setProviderId('foo')
			->setId('baz')
			->setSharedWith('group');

		$group = $this->createMock(IGroup::class);
		$group->method('inGroup')
			->with($sharedWith)
			->willReturn(true);

		$this->groupManager->method('get')->with('group')->willReturn($group);

		$this->defaultProvider
			->method('getSharesByPath')
			->with($path)
			->willReturn([$share2]);

		$path->method('getName')
			->willReturn('name2.txt');

		self::invokePrivate($this->manager, 'userCreateChecks', [$share]);
	}

	public function testUserCreateChecksIdenticalPathSharedViaDeletedGroup(): void {
		$share = $this->manager->newShare();

		$sharedWith = $this->createMock(IUser::class);
		$sharedWith->method('getUID')->willReturn('sharedWith');

		$this->userManager->method('get')->with('sharedWith')->willReturn($sharedWith);

		$path = $this->createMock(Node::class);

		$share->setSharedWith('sharedWith')
			->setNode($path)
			->setShareOwner('shareOwner')
			->setProviderId('foo')
			->setId('bar');

		$share2 = $this->manager->newShare();
		$share2->setShareType(IShare::TYPE_GROUP)
			->setShareOwner('shareOwner2')
			->setProviderId('foo')
			->setId('baz')
			->setSharedWith('group');

		$this->groupManager->method('get')->with('group')->willReturn(null);

		$this->defaultProvider
			->method('getSharesByPath')
			->with($path)
			->willReturn([$share2]);

		$this->assertNull($this->invokePrivate($this->manager, 'userCreateChecks', [$share]));
	}

	public function testUserCreateChecksIdenticalPathNotSharedWithUser(): void {
		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('sharedBy')
			->willReturn($userFolder);

		$share = $this->manager->newShare();
		$share
			->setShareType(IShare::TYPE_USER)
			->setSharedBy('sharedBy')
			->setSharedWith('sharedWith')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_ALL)
			->setProviderId('foo')
			->setId('bar');

		$sharedWith = $this->createEnabledUser(true);
		$sharedBy = $this->createEnabledUser(true);
		$sharedBy
			->method('getUID')
			->willReturn('sharedBy');

		$this->userManager
			->method('get')
			->willReturnMap([
				['sharedWith', $sharedWith],
				['sharedBy', $sharedBy],
			]);

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['sharedWith', true],
				['sharedBy', true],
			]);

		$share2 = $this->manager->newShare();
		$share2->setShareType(IShare::TYPE_GROUP)
			->setShareOwner('shareOwner2')
			->setProviderId('foo')
			->setId('baz');

		$group = $this->createMock(IGroup::class);
		$group->method('inGroup')
			->with($sharedWith)
			->willReturn(false);

		$this->groupManager->method('get')->with('group')->willReturn($group);

		$share2->setSharedWith('group');

		$this->defaultProvider
			->method('getSharesByPath')
			->with($node)
			->willReturn([$share2]);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testGroupCreateChecksShareWithGroupMembersGroupSharingNotAllowed(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group sharing is not allowed');

		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['user1', true],
			]);

		$this->userManager
			->method('get')
			->willReturnMap([
				['user1', $this->createMock(IUser::class)],
			]);

		$this->groupManager
			->method('groupExists')
			->willReturnMap([
				['group1', true],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_GROUP)
			->setSharedBy('user1')
			->setSharedWith('group1')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_ALL);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_group_sharing', 'yes', 'no'],
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testGroupCreateChecksShareWithGroupMembersOnlyNotInGroup(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Sharing is only allowed within your own groups');

		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user')
			->willReturn($userFolder);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_GROUP)
			->setSharedBy('user')
			->setSharedWith('group')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_ALL);

		$user = $this->createMock(IUser::class);

		$group = $this->createMock(IGroup::class);
		$group
			->method('inGroup')
			->with($user)
			->willReturn(false);

		$this->groupManager
			->method('groupExists')
			->with('group')
			->willReturn(true);

		$this->groupManager
			->method('get')
			->with('group')
			->willReturn($group);

		$this->userManager
			->method('get')
			->with('user')
			->willReturn($user);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_only_share_with_group_members', 'no', 'yes'],
				['core', 'shareapi_allow_group_sharing', 'yes', 'yes'],
				['core', 'shareapi_only_share_with_group_members_exclude_group_list', '', '[]'],
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testGroupCreateChecksShareWithGroupMembersOnlyInGroup(): void {
		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user')
			->willReturn($userFolder);

		$share = $this->manager->newShare();
		$share
			->setShareType(IShare::TYPE_GROUP)
			->setSharedBy('user')
			->setSharedWith('group')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_ALL);

		$user = $this->createMock(IUser::class);
		$user
			->method('getUID')
			->willReturn('user');
		$group = $this->createMock(IGroup::class);

		$this->userManager
			->method('get')
			->with('user')
			->willReturn($user);

		$this->groupManager
			->method('groupExists')
			->with('group')
			->willReturn(true);

		$this->groupManager
			->method('get')
			->with('group')
			->willReturn($group);

		$group
			->method('inGroup')
			->with($user)
			->willReturn(true);

		$this->defaultProvider->method('getSharesByPath')
			->with($node)
			->willReturn([]);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_only_share_with_group_members', 'no', 'yes'],
				['core', 'shareapi_allow_group_sharing', 'yes', 'yes'],
				['core', 'shareapi_only_share_with_group_members_exclude_group_list', '', '[]'],
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testGroupCreateChecksPathAlreadySharedWithSameGroup(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Path is already shared with this group');

		$share = $this->manager->newShare();

		$path = $this->createMock(Node::class);
		$share->setSharedWith('sharedWith')
			->setNode($path)
			->setProviderId('foo')
			->setId('bar');

		$share2 = $this->manager->newShare();
		$share2->setSharedWith('sharedWith')
			->setProviderId('foo')
			->setId('baz');

		$this->defaultProvider->method('getSharesByPath')
			->with($path)
			->willReturn([$share2]);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_group_sharing', 'yes', 'yes'],
			]);

		self::invokePrivate($this->manager, 'groupCreateChecks', [$share]);
	}

	public function testGroupCreateChecksPathAlreadySharedWithDifferentGroup(): void {
		$share = $this->manager->newShare();

		$share->setSharedWith('sharedWith');

		$path = $this->createMock(Node::class);
		$share->setNode($path);

		$share2 = $this->manager->newShare();
		$share2->setSharedWith('sharedWith2');

		$this->defaultProvider->method('getSharesByPath')
			->with($path)
			->willReturn([$share2]);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_group_sharing', 'yes', 'yes'],
			]);

		self::invokePrivate($this->manager, 'groupCreateChecks', [$share]);
	}

	public function testLinkCreateChecksNoLinkSharesAllowed(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Public link sharing is not allowed.');

		$node = $this->createMock(File::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['user1', true],
			]);

		$this->userManager
			->method('get')
			->willReturnMap([
				['user1', $this->createMock(IUser::class)],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('user1')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_SHARE);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_links', 'yes', 'no'],
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testFileLinkCreateChecksNoPublicUpload(): void {
		$node = $this->createMock(File::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$user1 = $this->createMock(IUser::class);
		$user1
			->method('getUID')
			->willReturn('user1');

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['user1', true],
			]);

		$this->userManager
			->method('get')
			->willReturnMap([
				['user1', $user1],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('user1')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '[]'],
				['core', 'shareapi_allow_public_upload', 'yes', 'no']
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testFolderLinkCreateChecksNoPublicUpload(): void {
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('Public upload is not allowed.');

		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$user1 = $this->createMock(IUser::class);
		$user1
			->method('getUID')
			->willReturn('user1');

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['user1', true],
			]);

		$this->userManager
			->method('get')
			->willReturnMap([
				['user1', $user1],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('user1')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '[]'],
				['core', 'shareapi_allow_public_upload', 'yes', 'no'],
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testLinkCreateChecksPublicUpload(): void {
		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$user1 = $this->createMock(IUser::class);
		$user1
			->method('getUID')
			->willReturn('user1');

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['user1', true],
			]);

		$this->userManager
			->method('get')
			->willReturnMap([
				['user1', $user1],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('user1')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '[]'],
				['core', 'shareapi_allow_public_upload', 'yes', 'yes']
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testLinkCreateChecksReadOnly(): void {
		$node = $this->createMock(Folder::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['user1', true],
			]);

		$user1 = $this->createMock(IUser::class);
		$user1
			->method('getUID')
			->willReturn('user1');

		$this->userManager
			->method('get')
			->willReturnMap([
				['user1', $user1],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('user1')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_READ);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '[]'],
				['core', 'shareapi_allow_public_upload', 'yes', 'yes']
			]);

		self::invokePrivate($this->manager, 'generalChecks', [$share]);
	}

	public function testPathCreateChecksContainsSharedMount(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('You cannot share a folder that contains other shares');

		$path = $this->createMock(Folder::class);
		$path->method('getPath')->willReturn('path');

		$mount = $this->createMock(IMountPoint::class);
		$storage = $this->createMock(IStorage::class);
		$mount->method('getStorage')->willReturn($storage);
		$storage->method('instanceOfStorage')->with('\OCA\Files_Sharing\ISharedStorage')->willReturn(true);

		$this->mountManager->method('findIn')->with('path')->willReturn([$mount]);

		self::invokePrivate($this->manager, 'pathCreateChecks', [$path]);
	}

	public function testPathCreateChecksContainsNoSharedMount(): void {
		$path = $this->createMock(Folder::class);
		$path->method('getPath')->willReturn('path');

		$mount = $this->createMock(IMountPoint::class);
		$storage = $this->createMock(IStorage::class);
		$mount->method('getStorage')->willReturn($storage);
		$storage->method('instanceOfStorage')->with('\OCA\Files_Sharing\ISharedStorage')->willReturn(false);

		$this->mountManager->method('findIn')->with('path')->willReturn([$mount]);

		self::invokePrivate($this->manager, 'pathCreateChecks', [$path]);
	}

	#[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
	public function testPathCreateChecksContainsNoFolder(): void {
		$path = $this->createMock(File::class);

		self::invokePrivate($this->manager, 'pathCreateChecks', [$path]);
	}

	public static function dataIsSharingDisabledForUser(): array {
		$legacyList = 'group1,group2';
		$jsonList = json_encode(['group1', 'group2']);

		return [
			// No group restrictions configured
			'no restrictions, user without groups' => ['no', null, null, [], false],
			'no restrictions, user with groups' => ['no', null, null, ['group1'], false],

			// Empty legacy list, converted to json
			'block list, empty list, user without groups' => ['yes', '', json_encode(['']), [], false],
			'allow list, empty list, user without groups' => ['allow', '', json_encode(['']), [], true],
			'block list, empty list, user with groups' => ['yes', '', json_encode(['']), ['group1', 'group2'], false],
			'allow list, empty list, user with groups' => ['allow', '', json_encode(['']), ['group1', 'group2'], true],

			// Legacy comma separated list, converted to json
			'block list, legacy list, user without groups' => ['yes', $legacyList, $jsonList, [], false],
			'allow list, legacy list, user without groups' => ['allow', $legacyList, $jsonList, [], true],
			'block list, legacy list, user not in list' => ['yes', $legacyList, $jsonList, ['group3'], false],
			'allow list, legacy list, user not in list' => ['allow', $legacyList, $jsonList, ['group3'], true],
			'block list, legacy list, user partly in list' => ['yes', $legacyList, $jsonList, ['group1', 'group3'], true],
			'allow list, legacy list, user partly in list' => ['allow', $legacyList, $jsonList, ['group1', 'group3'], false],
			'block list, legacy list, user only in list' => ['yes', $legacyList, $jsonList, ['group1'], true],
			'allow list, legacy list, user only in list' => ['allow', $legacyList, $jsonList, ['group1'], false],

			// Json encoded list
			'block list, user without groups' => ['yes', $jsonList, null, [], false],
			'allow list, user without groups' => ['allow', $jsonList, null, [], true],
			'block list, user not in list' => ['yes', $jsonList, null, ['group3'], false],
			'allow list, user not in list' => ['allow', $jsonList, null, ['group3'], true],
			'block list, user partly in list' => ['yes', $jsonList, null, ['group1', 'group3'], true],
			'allow list, user partly in list' => ['allow', $jsonList, null, ['group1', 'group3'], false],
			'block list, user only in list' => ['yes', $jsonList, null, ['group2'], true],
			'allow list, user only in list' => ['allow', $jsonList, null, ['group2'], false],
		];
	}

	/**
	 * @param string $excludeGroups Value of the `shareapi_exclude_groups` setting
	 * @param ?string $groupList Value of the `shareapi_exclude_groups_list` setting
	 * @param ?string $setList Expected value the group list is migrated to, or null if no migration is expected
	 * @param string[] $groupIds Groups of the user
	 * @param bool $expected Whether sharing is expected to be disabled for the user
	 */
	#[DataProvider('dataIsSharingDisabledForUser')]
	public function testIsSharingDisabledForUser(string $excludeGroups, ?string $groupList, ?string $setList, array $groupIds, bool $expected): void {
		$user = $this->createMock(IUser::class);

		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_exclude_groups', 'no', $excludeGroups],
				['core', 'shareapi_exclude_groups_list', '', $groupList],
			]);

		if ($setList !== null) {
			$this->config->expects($this->once())
				->method('setAppValue')
				->with('core', 'shareapi_exclude_groups_list', $setList);
		} else {
			$this->config->expects($this->never())
				->method('setAppValue');
		}

		$this->groupManager->method('getUserGroupIds')
			->with($user)
			->willReturn($groupIds);

		$this->userManager->method('get')->with('user')->willReturn($user);

		$res = $this->manager->sharingDisabledForUser('user');
		$this->assertEquals($expected, $res);
	}

	public static function dataCanShare() {
		$data = [];

		/*
		 * [expected, sharing enabled, disabled for user]
		 */

		$data[] = [false, 'no', false];
		$data[] = [false, 'no', true];
		$data[] = [true, 'yes', false];
		$data[] = [false, 'yes', true];

		return $data;
	}

	/**
	 *
	 * @param bool $expected
	 * @param string $sharingEnabled
	 * @param bool $disabledForUser
	 */
	#[DataProvider('dataCanShare')]
	public function testCanShare($expected, $sharingEnabled, $disabledForUser): void {
		$this->config->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', $sharingEnabled],
			]);

		$manager = $this->createManagerMock()
			->onlyMethods(['sharingDisabledForUser'])
			->getMock();

		$manager->method('sharingDisabledForUser')
			->with('user1')
			->willReturn($disabledForUser);

		$this->overwriteService(IManager::class, $manager);
		self::invokePrivate(Server::get(\OC\Core\Listener\RestrictInteractionListener::class), 'manager', [$manager]);

		$node = $this->createMock(File::class);
		$node
			->method('getId')
			->willReturn(108);
		$node
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_ALL);
		$node
			->method('isShareable')
			->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getById')
			->with(108)
			->willReturn([$node]);
		$userFolder
			->method('getFirstNodeById')
			->with(108)
			->willReturn($node);

		$this->rootFolder
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$user1 = $this->createEnabledUser(true);
		$user1
			->method('getUID')
			->willReturn('user1');

		$this->userManager
			->method('get')
			->willReturnMap([
				['user1', $user1],
				['user2', $this->createEnabledUser(true)],
			]);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_USER)
			->setSharedBy('user1')
			->setSharedWith('user2')
			->setNode($node)
			->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_SHARE);

		$this->userManager
			->method('userExists')
			->willReturnMap([
				['user1', true],
				['user2', true],
			]);

		$exception = false;
		try {
			$res = self::invokePrivate($manager, 'generalChecks', [$share]);
		} catch (\Exception $e) {
			$exception = true;
		}

		$this->assertEquals($expected, !$exception);

		$this->restoreService(IManager::class);
		self::invokePrivate(Server::get(\OC\Core\Listener\RestrictInteractionListener::class), 'manager', [Server::get(IManager::class)]);
	}

	public function testCreateShareUser(): void {
		/** @var Manager&MockObject $manager */
		$manager = $this->createManagerMock()
			->onlyMethods(['generalChecks', 'userCreateChecks', 'pathCreateChecks', 'validateExpirationDateInternal'])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$storage = $this->createMock(IStorage::class);
		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getStorage')->willReturn($storage);

		$share = $this->createShare(
			null,
			IShare::TYPE_USER,
			$path,
			'sharedWith',
			'sharedBy',
			null,
			Constants::PERMISSION_ALL);

		$manager->expects($this->once())
			->method('generalChecks')
			->with($share);
		$manager->expects($this->once())
			->method('userCreateChecks')
			->with($share);
		$manager->expects($this->once())
			->method('pathCreateChecks')
			->with($path);
		$manager->expects($this->once())
			->method('validateExpirationDateInternal')
			->with($share)
			->willReturnArgument(0);

		$this->defaultProvider
			->expects($this->once())
			->method('create')
			->with($share)
			->willReturnArgument(0);

		$share->expects($this->once())
			->method('setShareOwner')
			->with('shareOwner');
		$share->expects($this->exactly(2))
			->method('getTarget')
			->willReturn('');
		$share->expects($this->exactly(2))
			->method('setTarget')
			->with('/target');

		$manager->createShare($share);
	}

	public function testCreateShareUserAlreadySharedReusesExistingShare(): void {
		/** @var Manager&MockObject $manager */
		$manager = $this->createManagerMock()
			->onlyMethods(['generalChecks', 'userCreateChecks', 'pathCreateChecks'])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getStorage')->willReturn($this->createMock(IStorage::class));

		$share = $this->createShare(null, IShare::TYPE_USER, $path, 'sharedWith', 'sharedBy', null, Constants::PERMISSION_ALL);
		$existingShare = $this->createShare('42', IShare::TYPE_USER, $path, 'sharedWith', 'shareOwner', 'shareOwner', Constants::PERMISSION_READ);

		$this->config->method('getAppValue')
			->willReturnMap([
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);
		$this->userManager->method('get')->willReturnMap([
			['shareOwner', $this->createEnabledUser(true)],
		]);

		$manager->method('userCreateChecks')
			->willThrowException(new AlreadySharedException('Already shared', $existingShare));

		$this->defaultProvider->expects($this->never())
			->method('create');

		$existingShare->expects($this->once())
			->method('setNode')
			->with($path);

		$this->assertSame($existingShare, $manager->createShare($share));
	}

	public function testCreateShareUserAlreadySharedByDisabledInitiator(): void {
		$this->expectException(AlreadySharedException::class);

		/** @var Manager&MockObject $manager */
		$manager = $this->createManagerMock()
			->onlyMethods(['generalChecks', 'userCreateChecks', 'pathCreateChecks'])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getStorage')->willReturn($this->createMock(IStorage::class));

		$share = $this->createShare(null, IShare::TYPE_USER, $path, 'sharedWith', 'shareOwner', null, Constants::PERMISSION_ALL);
		$existingShare = $this->createShare('42', IShare::TYPE_USER, $path, 'sharedWith', 'initiator', 'shareOwner', Constants::PERMISSION_READ);

		$this->config->method('getAppValue')
			->willReturnMap([
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);
		$this->userManager->method('get')->willReturnMap([
			['shareOwner', $this->createEnabledUser(true)],
			['initiator', $this->createEnabledUser(false)],
		]);

		$manager->method('userCreateChecks')
			->willThrowException(new AlreadySharedException('Already shared', $existingShare));

		$this->defaultProvider->expects($this->never())
			->method('create');
		$this->dispatcher->expects($this->never())
			->method('dispatchTyped');

		$manager->createShare($share);
	}

	public function testCreateShareGroup(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['generalChecks', 'groupCreateChecks', 'pathCreateChecks', 'validateExpirationDateInternal'])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$storage = $this->createMock(IStorage::class);
		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getStorage')->willReturn($storage);

		$share = $this->createShare(
			null,
			IShare::TYPE_GROUP,
			$path,
			'sharedWith',
			'sharedBy',
			null,
			Constants::PERMISSION_ALL);

		$manager->expects($this->once())
			->method('generalChecks')
			->with($share);
		$manager->expects($this->once())
			->method('groupCreateChecks')
			->with($share);
		$manager->expects($this->once())
			->method('pathCreateChecks')
			->with($path);
		$manager->expects($this->once())
			->method('validateExpirationDateInternal')
			->with($share)
			->willReturnArgument(0);

		$this->defaultProvider
			->expects($this->once())
			->method('create')
			->with($share)
			->willReturnArgument(0);

		$share->expects($this->once())
			->method('setShareOwner')
			->with('shareOwner');
		$share->expects($this->exactly(2))
			->method('getTarget')
			->willReturn('');
		$share->expects($this->exactly(2))
			->method('setTarget')
			->with('/target');

		$manager->createShare($share);
	}

	public function testCreateShareLink(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'generalChecks',
				'pathCreateChecks',
				'validateExpirationDateLink',
				'verifyPassword',
				'setLinkParent',
			])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$storage = $this->createMock(IStorage::class);
		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getId')->willReturn(1);
		$path->method('getStorage')->willReturn($storage);

		$date = new \DateTime();

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_LINK)
			->setNode($path)
			->setSharedBy('sharedBy')
			->setPermissions(Constants::PERMISSION_ALL)
			->setExpirationDate($date)
			->setPassword('password');

		$manager->expects($this->once())
			->method('generalChecks')
			->with($share);
		$manager->expects($this->once())
			->method('pathCreateChecks')
			->with($path);
		$manager->expects($this->once())
			->method('validateExpirationDateLink')
			->with($share)
			->willReturn($share);
		$manager->expects($this->once())
			->method('verifyPassword')
			->with('password', null);
		$manager->expects($this->once())
			->method('setLinkParent')
			->with($share);

		$this->secureRandom->method('generate')
			->willReturn('token');

		$this->defaultProvider
			->expects($this->once())
			->method('create')
			->with($share)
			->willReturnCallback(function (Share $share) {
				return $share->setId(42);
			});

		$calls = [
			BeforeShareCreatedEvent::class,
			ShareCreatedEvent::class,
		];
		$this->dispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(function ($event) use (&$calls, $date, $path): void {
				$expected = array_shift($calls);
				$this->assertInstanceOf($expected, $event);
				$share = $event->getShare();

				$this->assertEquals(IShare::TYPE_LINK, $share->getShareType(), 'getShareType');
				$this->assertEquals($path, $share->getNode(), 'getNode');
				$this->assertEquals('sharedBy', $share->getSharedBy(), 'getSharedBy');
				$this->assertEquals(Constants::PERMISSION_ALL, $share->getPermissions(), 'getPermissions');
				$this->assertEquals($date, $share->getExpirationDate(), 'getExpirationDate');
				$this->assertEquals('hashed', $share->getPassword(), 'getPassword');
				$this->assertEquals('token', $share->getToken(), 'getToken');

				if ($expected === ShareCreatedEvent::class) {
					$this->assertEquals('42', $share->getId(), 'getId');
					$this->assertEquals('/target', $share->getTarget(), 'getTarget');
				}
			});

		/** @var IShare $share */
		$share = $manager->createShare($share);

		$this->assertSame('shareOwner', $share->getShareOwner());
		$this->assertEquals('/target', $share->getTarget());
		$this->assertSame($date, $share->getExpirationDate());
		$this->assertEquals('token', $share->getToken());
		$this->assertTrue($share->isPasswordHashed());
		$this->assertNotEmpty($share->getPassword());
	}

	public function testCreateShareMail(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'generalChecks',
				'pathCreateChecks',
				'validateExpirationDateLink',
				'verifyPassword',
				'setLinkParent',
			])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$storage = $this->createMock(IStorage::class);
		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getId')->willReturn(1);
		$path->method('getStorage')->willReturn($storage);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_EMAIL)
			->setNode($path)
			->setSharedBy('sharedBy')
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())
			->method('generalChecks')
			->with($share);

		$manager->expects($this->once())
			->method('pathCreateChecks')
			->with($path);
		$manager->expects($this->once())
			->method('validateExpirationDateLink')
			->with($share)
			->willReturn($share);
		$manager->expects($this->once())
			->method('verifyPassword');
		$manager->expects($this->once())
			->method('setLinkParent');

		$this->secureRandom->method('generate')
			->willReturn('token');

		$this->defaultProvider
			->expects($this->once())
			->method('create')
			->with($share)
			->willReturnCallback(function (Share $share) {
				return $share->setId(42);
			});

		$calls = [
			BeforeShareCreatedEvent::class,
			ShareCreatedEvent::class,
		];
		$this->dispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(function ($event) use (&$calls, $path): void {
				$expected = array_shift($calls);
				$this->assertInstanceOf($expected, $event);
				$share = $event->getShare();

				$this->assertEquals(IShare::TYPE_EMAIL, $share->getShareType(), 'getShareType');
				$this->assertEquals($path, $share->getNode(), 'getNode');
				$this->assertEquals('sharedBy', $share->getSharedBy(), 'getSharedBy');
				$this->assertEquals(Constants::PERMISSION_ALL, $share->getPermissions(), 'getPermissions');
				$this->assertNull($share->getExpirationDate(), 'getExpirationDate');
				$this->assertNull($share->getPassword(), 'getPassword');
				$this->assertEquals('token', $share->getToken(), 'getToken');

				if ($expected === ShareCreatedEvent::class) {
					$this->assertEquals('42', $share->getId(), 'getId');
					$this->assertEquals('/target', $share->getTarget(), 'getTarget');
				}
			});

		/** @var IShare $share */
		$share = $manager->createShare($share);

		$this->assertSame('shareOwner', $share->getShareOwner());
		$this->assertEquals('/target', $share->getTarget());
		$this->assertEquals('token', $share->getToken());
	}

	public function testCreateShareMailSendsClearPassword(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'generalChecks',
				'pathCreateChecks',
				'validateExpirationDateLink',
				'verifyPassword',
				'setLinkParent',
			])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getId')->willReturn(1);
		$path->method('getStorage')->willReturn($this->createMock(IStorage::class));

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_EMAIL)
			->setNode($path)
			->setSharedBy('sharedBy')
			->setPermissions(Constants::PERMISSION_ALL)
			->setMailSend(true)
			->setPassword('password');

		$manager->method('validateExpirationDateLink')->willReturnArgument(0);
		$manager->expects($this->once())
			->method('verifyPassword')
			->with('password');

		$this->secureRandom->method('generate')
			->willReturn('token');
		$this->config->method('getSystemValueBool')
			->with('sharing.enable_share_mail', true)
			->willReturn(true);

		$storedPassword = null;
		$this->defaultProvider
			->expects($this->once())
			->method('create')
			->willReturnCallback(function (Share $share) use (&$storedPassword): Share {
				$storedPassword = $share->getPassword();
				$storedShare = clone $share;
				return $storedShare->setId('42');
			});

		$mailedPassword = null;
		$this->defaultProvider
			->expects($this->once())
			->method('sendMailNotification')
			->willReturnCallback(function (IShare $share) use (&$mailedPassword): bool {
				$mailedPassword = $share->getPassword();
				return true;
			});

		$createdShare = $manager->createShare($share);

		$this->assertTrue(Server::get(IHasher::class)->verify('password', $storedPassword));
		$this->assertSame('password', $mailedPassword);
		$this->assertSame($storedPassword, $createdShare->getPassword());
		$this->assertTrue($createdShare->isPasswordHashed());
	}

	public function testCreateShareHookError(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('I won\'t let you share');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'generalChecks',
				'userCreateChecks',
				'pathCreateChecks',
				'validateExpirationDateInternal',
			])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$storage = $this->createMock(IStorage::class);
		$path = $this->createMock(File::class);
		$path->method('getOwner')->willReturn($shareOwner);
		$path->method('getName')->willReturn('target');
		$path->method('getStorage')->willReturn($storage);

		$share = $this->createShare(
			null,
			IShare::TYPE_USER,
			$path,
			'sharedWith',
			'sharedBy',
			null,
			Constants::PERMISSION_ALL);

		$manager->expects($this->once())
			->method('generalChecks')
			->with($share);
		$manager->expects($this->once())
			->method('userCreateChecks')
			->with($share);
		$manager->expects($this->once())
			->method('pathCreateChecks')
			->with($path);
		$manager->expects($this->once())
			->method('validateExpirationDateInternal')
			->with($share)
			->willReturnArgument(0);

		$share->expects($this->once())
			->method('setShareOwner')
			->with('shareOwner');
		$share->expects($this->once())
			->method('setTarget')
			->with('/target');

		// Pre share
		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with(
				$this->isInstanceOf(BeforeShareCreatedEvent::class)
			)->willReturnCallback(function (BeforeShareCreatedEvent $e): void {
				$e->setError('I won\'t let you share!');
				$e->stopPropagation();
			}
			);

		$manager->createShare($share);
	}

	public function testCreateShareOfIncomingFederatedShare(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['generalChecks', 'userCreateChecks', 'pathCreateChecks', 'validateExpirationDateInternal'])
			->getMock();

		$shareOwner = $this->createMock(IUser::class);
		$shareOwner->method('getUID')->willReturn('shareOwner');

		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->with('OCA\Files_Sharing\External\Storage')
			->willReturn(true);

		$storage2 = $this->createMock(IStorage::class);
		$storage2->method('instanceOfStorage')
			->with('OCA\Files_Sharing\External\Storage')
			->willReturn(false);

		$path = $this->createMock(File::class);
		$path->expects($this->never())->method('getOwner');
		$path->method('getName')->willReturn('target');
		$path->method('getStorage')->willReturn($storage);

		$parent = $this->createMock(Folder::class);
		$parent->method('getStorage')->willReturn($storage);

		$parentParent = $this->createMock(Folder::class);
		$parentParent->method('getStorage')->willReturn($storage2);
		$parentParent->method('getOwner')->willReturn($shareOwner);

		$path->method('getParent')->willReturn($parent);
		$parent->method('getParent')->willReturn($parentParent);

		$share = $this->createShare(
			null,
			IShare::TYPE_USER,
			$path,
			'sharedWith',
			'sharedBy',
			null,
			Constants::PERMISSION_ALL);

		$manager->expects($this->once())
			->method('generalChecks')
			->with($share);
		$manager->expects($this->once())
			->method('userCreateChecks')
			->with($share);
		$manager->expects($this->once())
			->method('pathCreateChecks')
			->with($path);
		$manager->expects($this->once())
			->method('validateExpirationDateInternal')
			->with($share)
			->willReturnArgument(0);

		$this->defaultProvider
			->expects($this->once())
			->method('create')
			->with($share)
			->willReturnArgument(0);

		$share->expects($this->once())
			->method('setShareOwner')
			->with('shareOwner');
		$share->expects($this->exactly(2))
			->method('getTarget')
			->willReturn('');
		$share->expects($this->exactly(2))
			->method('setTarget')
			->with('/target');

		$manager->createShare($share);
	}

	public function testGetSharesBy(): void {
		$share = $this->manager->newShare();

		$node = $this->createMock(Folder::class);

		$this->defaultProvider->expects($this->once())
			->method('getSharesBy')
			->with(
				$this->equalTo('user'),
				$this->equalTo(IShare::TYPE_USER),
				$this->equalTo($node),
				$this->equalTo(true),
				$this->equalTo(1),
				$this->equalTo(1)
			)->willReturn([$share]);

		$shares = $this->manager->getSharesBy('user', IShare::TYPE_USER, $node, true, 1, 1);

		$this->assertCount(1, $shares);
		$this->assertSame($share, $shares[0]);
	}

	public function testGetSharesByOwnerless(): void {
		$mount = $this->createMock(IShareOwnerlessMount::class);

		$node = $this->createMock(Folder::class);
		$node
			->expects($this->once())
			->method('getMountPoint')
			->willReturn($mount);

		$share = $this->manager->newShare();
		$share->setNode($node);
		$share->setShareType(IShare::TYPE_USER);

		$this->defaultProvider
			->expects($this->once())
			->method('getSharesByPath')
			->with($this->equalTo($node))
			->willReturn([$share]);

		$shares = $this->manager->getSharesBy('user', IShare::TYPE_USER, $node, true, 1, 1);

		$this->assertCount(1, $shares);
		$this->assertSame($share, $shares[0]);
	}

	public function testGetSharesByOfDisabledInitiatorAsShareOwner(): void {
		$this->config->method('getAppValue')
			->willReturnMap([
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_USER)
			->setShareOwner('owner')
			->setSharedBy('initiator')
			->setSharedWith('recipient');

		$this->userManager->method('get')->willReturnMap([
			['owner', $this->createEnabledUser(true)],
			['initiator', $this->createEnabledUser(false)],
		]);

		$this->defaultProvider->expects($this->once())
			->method('getSharesBy')
			->willReturn([$share]);

		$shares = $this->manager->getSharesBy('owner', IShare::TYPE_USER, $this->createMock(Folder::class), true, -1, 0);

		$this->assertCount(1, $shares);
		$this->assertSame($share, $shares[0]);
	}

	public function testGetSharesByOfDisabledInitiatorAsOtherUser(): void {
		$this->config->method('getAppValue')
			->willReturnMap([
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_USER)
			->setShareOwner('owner')
			->setSharedBy('initiator')
			->setSharedWith('recipient');

		$this->userManager->method('get')->willReturnMap([
			['owner', $this->createEnabledUser(true)],
			['initiator', $this->createEnabledUser(false)],
			['resharer', $this->createEnabledUser(true)],
		]);

		$this->defaultProvider->expects($this->once())
			->method('getSharesBy')
			->willReturn([$share]);

		$shares = $this->manager->getSharesBy('resharer', IShare::TYPE_USER, $this->createMock(Folder::class), true, -1, 0);

		$this->assertCount(0, $shares);
	}

	public function testGetSharedWithOfDisabledInitiator(): void {
		$this->config->method('getAppValue')
			->willReturnMap([
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_USER)
			->setShareOwner('owner')
			->setSharedBy('initiator')
			->setSharedWith('recipient');

		$this->userManager->method('get')->willReturnMap([
			['owner', $this->createEnabledUser(true)],
			['initiator', $this->createEnabledUser(false)],
		]);

		$this->defaultProvider->expects($this->once())
			->method('getSharedWith')
			->willReturn([$share]);

		$shares = $this->manager->getSharedWith('recipient', IShare::TYPE_USER);

		$this->assertCount(0, $shares);
	}

	/**
	 * Test to ensure we correctly remove expired link shares
	 *
	 * We have 8 Shares and we want the 3 first valid shares.
	 * share 3-6 and 8 are expired. Thus at the end of this test we should
	 * have received share 1,2 and 7. And from the manager. Share 3-6 should be
	 * deleted (as they are evaluated). but share 8 should still be there.
	 */
	public function testGetSharesByExpiredLinkShares(): void {
		$manager = $this->createManagerMock()
			->onlyMethods(['deleteShare'])
			->getMock();

		/** @var IShare[] $shares */
		$shares = [];

		/*
		 * This results in an array of 8 IShare elements
		 */
		for ($i = 0; $i < 8; $i++) {
			$share = $this->manager->newShare();
			$share->setId($i);
			$shares[] = $share;
		}

		$yesterday = new \DateTime();
		$yesterday->setTime(0, 0, 0);
		$yesterday->sub(new \DateInterval('P1D'));

		/*
		 * Set the expiration date to today for some shares
		 */
		$shares[2]->setExpirationDate($yesterday);
		$shares[3]->setExpirationDate($yesterday);
		$shares[4]->setExpirationDate($yesterday);
		$shares[5]->setExpirationDate($yesterday);

		/** @var IShare[] $i */
		$shares2 = [];
		for ($i = 0; $i < 8; $i++) {
			$shares2[] = clone $shares[$i];
		}

		$node = $this->createMock(File::class);

		/*
		 * Simulate the getSharesBy call.
		 */
		$this->defaultProvider
			->method('getSharesBy')
			->willReturnCallback(function ($uid, $type, $node, $reshares, $limit, $offset) use (&$shares2) {
				return array_slice($shares2, $offset, $limit);
			});

		/*
		 * Simulate the deleteShare call.
		 */
		$manager->method('deleteShare')
			->willReturnCallback(function ($share) use (&$shares2): void {
				for ($i = 0; $i < count($shares2); $i++) {
					if ($shares2[$i]->getId() === $share->getId()) {
						array_splice($shares2, $i, 1);
						break;
					}
				}
			});

		$res = $manager->getSharesBy('user', IShare::TYPE_LINK, $node, true, 3, 0);

		$this->assertCount(3, $res);
		$this->assertEquals($shares[0]->getId(), $res[0]->getId());
		$this->assertEquals($shares[1]->getId(), $res[1]->getId());
		$this->assertEquals($shares[6]->getId(), $res[2]->getId());

		$this->assertCount(4, $shares2);
		$this->assertEquals(0, $shares2[0]->getId());
		$this->assertEquals(1, $shares2[1]->getId());
		$this->assertEquals(6, $shares2[2]->getId());
		$this->assertEquals(7, $shares2[3]->getId());
		$this->assertSame($yesterday, $shares[3]->getExpirationDate());
	}

	public function testGetShareByToken(): void {
		$this->config
			->expects($this->exactly(2))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['files_sharing', 'hide_disabled_user_shares', 'no', 'no'],
			]);

		$factory = $this->createMock(IProviderFactory::class);

		$manager = $this->createManager($factory);

		$share = $this->createMock(IShare::class);

		$factory->expects($this->once())
			->method('getProviderForType')
			->with(IShare::TYPE_LINK)
			->willReturn($this->defaultProvider);

		$this->defaultProvider->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$ret = $manager->getShareByToken('token');
		$this->assertSame($share, $ret);
	}

	public function testGetShareByTokenRoom(): void {
		$this->config
			->expects($this->exactly(2))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'no'],
				['files_sharing', 'hide_disabled_user_shares', 'no', 'no'],
			]);

		$factory = $this->createMock(IProviderFactory::class);

		$manager = $this->createManager($factory);

		$share = $this->createMock(IShare::class);

		$roomShareProvider = $this->createMock(IShareProvider::class);

		$factory->expects($this->any())
			->method('getProviderForType')
			->willReturnCallback(function ($shareType) use ($roomShareProvider) {
				if ($shareType !== IShare::TYPE_ROOM) {
					throw new ProviderException();
				}

				return $roomShareProvider;
			});

		$roomShareProvider->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$ret = $manager->getShareByToken('token');
		$this->assertSame($share, $ret);
	}

	public function testGetShareByTokenWithException(): void {
		$this->config
			->expects($this->exactly(2))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['files_sharing', 'hide_disabled_user_shares', 'no', 'no'],
			]);

		$factory = $this->createMock(IProviderFactory::class);

		$manager = $this->createManager($factory);

		$share = $this->createMock(IShare::class);

		$calls = [
			[IShare::TYPE_LINK],
			[IShare::TYPE_REMOTE],
		];
		$factory->expects($this->exactly(2))
			->method('getProviderForType')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				return $this->defaultProvider;
			});

		$this->defaultProvider->expects($this->exactly(2))
			->method('getShareByToken')
			->with('token')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new ShareNotFound()),
				$share
			);

		$ret = $manager->getShareByToken('token');
		$this->assertSame($share, $ret);
	}

	public function testGetShareByTokenHideDisabledUser(): void {
		$this->expectException(ShareNotFound::class);
		$this->expectExceptionMessage('The requested share does not exist anymore');

		$this->config
			->expects($this->exactly(2))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['files_sharing', 'hide_disabled_user_shares', 'yes', 'yes'],
			]);

		$this->l->expects($this->once())
			->method('t')
			->willReturnArgument(0);

		$manager = $this->createManagerMock()
			->onlyMethods(['deleteShare'])
			->getMock();

		$date = new \DateTime();
		$date->setTime(0, 0, 0);
		$date->add(new \DateInterval('P2D'));
		$share = $this->manager->newShare();
		$share->setExpirationDate($date);
		$share->setShareOwner('owner');
		$share->setSharedBy('sharedBy');

		$sharedBy = $this->createMock(IUser::class);
		$owner = $this->createMock(IUser::class);

		$this->userManager->method('get')->willReturnMap([
			['sharedBy', $sharedBy],
			['owner', $owner],
		]);

		$owner->expects($this->once())
			->method('isEnabled')
			->willReturn(true);
		$sharedBy->expects($this->once())
			->method('isEnabled')
			->willReturn(false);

		$this->defaultProvider->expects($this->once())
			->method('getShareByToken')
			->with('expiredToken')
			->willReturn($share);

		$manager->expects($this->never())
			->method('deleteShare');

		$manager->getShareByToken('expiredToken');
	}

	public function testGetShareByTokenExpired(): void {
		$this->expectException(ShareNotFound::class);
		$this->expectExceptionMessage('The requested share does not exist anymore');

		$this->config
			->expects($this->once())
			->method('getAppValue')
			->with('core', 'shareapi_allow_links', 'yes')
			->willReturn('yes');

		$this->l->expects($this->once())
			->method('t')
			->willReturnArgument(0);

		$manager = $this->createManagerMock()
			->onlyMethods(['deleteShare'])
			->getMock();

		$date = new \DateTime();
		$date->setTime(0, 0, 0);
		$date->sub(new \DateInterval('P1D'));
		$share = $this->manager->newShare();
		$share->setExpirationDate($date);

		$this->defaultProvider->expects($this->once())
			->method('getShareByToken')
			->with('expiredToken')
			->willReturn($share);

		$manager->expects($this->once())
			->method('deleteShare')
			->with($this->equalTo($share));

		$manager->getShareByToken('expiredToken');
	}

	public function testGetShareByTokenNotExpired(): void {
		$this->config
			->expects($this->exactly(2))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['files_sharing', 'hide_disabled_user_shares', 'no', 'no'],
			]);

		$date = new \DateTime();
		$date->setTime(0, 0, 0);
		$date->add(new \DateInterval('P2D'));
		$share = $this->manager->newShare();
		$share->setExpirationDate($date);

		$this->defaultProvider->expects($this->once())
			->method('getShareByToken')
			->with('expiredToken')
			->willReturn($share);

		$res = $this->manager->getShareByToken('expiredToken');

		$this->assertSame($share, $res);
	}

	public function testGetShareByTokenWithPublicLinksDisabled(): void {
		$this->expectException(ShareNotFound::class);

		$this->config
			->expects($this->once())
			->method('getAppValue')
			->with('core', 'shareapi_allow_links', 'yes')
			->willReturn('no');
		$this->manager->getShareByToken('validToken');
	}

	public function testGetShareByTokenPublicUploadDisabled(): void {
		$this->config
			->expects($this->exactly(5))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['core', 'shareapi_allow_public_upload', 'yes', 'no'],
				['files_sharing', 'hide_disabled_user_shares', 'no', 'no'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '[]'],
			]);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_LINK)
			->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE);
		$share->setSharedWith('sharedWith');
		$share->setShareOwner('shareOwner');
		$folder = $this->createMock(\OC\Files\Node\Folder::class);
		$share->setNode($folder);

		$shareOwner = $this->createMock(IUser::class);
		$this->userManager->expects($this->once())
			->method('get')
			->with('shareOwner')
			->willReturn($shareOwner);

		$this->defaultProvider->expects($this->once())
			->method('getShareByToken')
			->willReturn('validToken')
			->willReturn($share);

		$res = $this->manager->getShareByToken('validToken');

		$this->assertSame(Constants::PERMISSION_READ, $res->getPermissions());
	}

	public function testGetShareByTokenShareOwnerExcludedFromLinkShares(): void {
		$this->expectException(ShareNotFound::class);
		$this->expectExceptionMessage('The requested share does not exist anymore');

		$this->config
			->expects($this->exactly(4))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['files_sharing', 'hide_disabled_user_shares', 'no', 'no'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '["excludedGroup"]'],
			]);

		$this->l->expects($this->once())
			->method('t')
			->willReturnArgument(0);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_LINK)
			->setPermissions(Constants::PERMISSION_READ);
		$share->setShareOwner('shareOwner');
		$file = $this->createMock(File::class);
		$share->setNode($file);

		$shareOwner = $this->createMock(IUser::class);
		$this->userManager->expects($this->once())
			->method('get')
			->with('shareOwner')
			->willReturn($shareOwner);

		$this->groupManager->expects($this->once())
			->method('getUserGroupIds')
			->with($shareOwner)
			->willReturn(['excludedGroup', 'otherGroup']);

		$this->defaultProvider->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$this->manager->getShareByToken('token');
	}

	public function testGetShareByTokenShareOwnerNotExcludedFromLinkShares(): void {
		$this->config
			->expects($this->exactly(4))
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['files_sharing', 'hide_disabled_user_shares', 'no', 'no'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '["excludedGroup"]'],
			]);

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_LINK)
			->setPermissions(Constants::PERMISSION_READ);
		$share->setShareOwner('shareOwner');
		$file = $this->createMock(File::class);
		$share->setNode($file);

		$shareOwner = $this->createMock(IUser::class);
		$this->userManager->expects($this->once())
			->method('get')
			->with('shareOwner')
			->willReturn($shareOwner);

		$this->groupManager->expects($this->once())
			->method('getUserGroupIds')
			->with($shareOwner)
			->willReturn(['allowedGroup', 'otherGroup']);

		$this->defaultProvider->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$res = $this->manager->getShareByToken('token');

		$this->assertSame($share, $res);
	}

	public function testCheckPasswordNoLinkShare(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_USER);
		$this->assertFalse($this->manager->checkPassword($share, 'password'));
	}

	public function testCheckPasswordNoPassword(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$this->assertFalse($this->manager->checkPassword($share, 'password'));

		$share->method('getPassword')->willReturn('password');
		$share->method('isPasswordProtected')->willReturn(true);
		$this->assertFalse($this->manager->checkPassword($share, null));
	}

	public function testCheckPasswordInvalidPassword(): void {
		$passwordHash = Server::get(IHasher::class)->hash('password');

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setPasswordHash($passwordHash);

		$this->assertFalse($this->manager->checkPassword($share, 'invalidpassword'));
	}

	public function testCheckPasswordValidPassword(): void {
		$passwordHash = Server::get(IHasher::class)->hash('password');

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setPasswordHash($passwordHash);

		$this->assertTrue($this->manager->checkPassword($share, 'password'));
	}

	public static function dataHasherAlgorithm(): array {
		$algorithms = [
			PASSWORD_BCRYPT,
		];

		if (\defined('PASSWORD_ARGON2I')) {
			$algorithms[] = PASSWORD_ARGON2I;
		}

		if (\defined('PASSWORD_ARGON2ID')) {
			$algorithms[] = PASSWORD_ARGON2ID;
		}

		return array_map(static fn (string $algorithm): array => [$algorithm], $algorithms);
	}

	#[DataProvider('dataHasherAlgorithm')]
	public function testCheckPasswordUpdateShareNoRehash(string $algorithm): void {
		$hasher = Server::get(IHasher::class);
		$this->invokePrivate($hasher, 'forcedAlgorithm', [$algorithm]);

		$passwordHash = $hasher->hash('password');
		$this->assertEquals((match ($algorithm) {
			PASSWORD_ARGON2ID => 3,
			PASSWORD_ARGON2I => 2,
			PASSWORD_BCRYPT => 1,
		}), (int)(explode('|', $passwordHash)[0]));

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setPasswordHash($passwordHash);

		$this->defaultProvider->expects($this->never())->method('update');

		$this->assertTrue($this->manager->checkPassword($share, 'password'));

		$this->invokePrivate($hasher, 'forcedAlgorithm', [null]);
	}

	#[DataProvider('dataHasherAlgorithm')]
	public function testCheckPasswordUpdateShare(string $algorithm): void {
		$hasher = Server::get(IHasher::class);
		$this->invokePrivate($hasher, 'forcedAlgorithm', [$algorithm]);

		$passwordHash = $hasher->hash('password');
		$this->assertEquals((match ($algorithm) {
			PASSWORD_ARGON2ID => 3,
			PASSWORD_ARGON2I => 2,
			PASSWORD_BCRYPT => 1,
		}), (int)(explode('|', $passwordHash)[0]));

		$previousHasherOptions = $this->invokePrivate($hasher, 'options');

		// Make sure the hasher wants to rehash the password
		$this->invokePrivate(
			$hasher,
			'options',
			[
				[
					'threads' => $previousHasherOptions['threads'] ?? 1,
					'memory_cost' => ($previousHasherOptions['memory_cost'] ?? PASSWORD_ARGON2_DEFAULT_MEMORY_COST) + 1,
					'time_cost' => ($previousHasherOptions['time_cost'] ?? PASSWORD_ARGON2_DEFAULT_TIME_COST) + 1,
					'cost' => ($previousHasherOptions['cost'] ?? PASSWORD_BCRYPT_DEFAULT_COST) + 1,
				],
			],
		);

		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setPasswordHash($passwordHash);

		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($this->callback(function (IShare $share) use ($passwordHash) {
				return $share->getPassword() !== null && $share->isPasswordHashed() && $share->getPassword() !== $passwordHash;
			}));

		$this->assertTrue($this->manager->checkPassword($share, 'password'));

		$this->invokePrivate($hasher, 'options', [$previousHasherOptions]);
		$this->invokePrivate($hasher, 'forcedAlgorithm', [null]);
	}

	public static function dataTestCheckPasswordOTP() {
		$hasher = Server::get(IHasher::class);
		return [
			[null, (new OneTimePassword('mock', 'rec'))->setPassword(null), 'password', false],
			[null, (new OneTimePassword('mock', 'rec'))->setPassword($hasher->hash('password')), 'password', true],
			[$hasher->hash('password'), (new OneTimePassword('mock', 'rec'))->setPassword(null), 'password', false], // OTP should take precedence
		];
	}

	#[DataProvider('dataTestCheckPasswordOTP')]
	public function testCheckPasswordOTP(?string $pwHash, ?OneTimePassword $otp, string $password, bool $expected): void {
		$share = $this->manager->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setPassword($pwHash)
			->setOneTimePassword($otp);

		$this->otpManager->method('validateOTP')->willReturnCallback(function (OneTimePassword $otp, ?string $password) use ($expected): bool {
			if ($otp->getPassword() === null) {
				return false;
			}
			return Server::get(IHasher::class)->verify($password, $otp->getPassword(), $newHash);
		});

		$actual = $this->manager->checkPassword($share, $password);
		$this->assertEquals($expected, $actual, 'Password check ' . ($actual ? 'succeeded' : 'failed') . ' unexpectedly');
	}

	public function testUpdateShareCantChangeShareType(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Cannot change share type');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById'
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_GROUP);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);

		$share = $this->manager->newShare();
		$attrs = $this->manager->newShare()->newAttributes();
		$attrs->setAttribute('app1', 'perm1', true);
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_USER);

		$manager->updateShare($share);
	}

	public function testUpdateShareCantChangeRecipientForGroupShare(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Can only update recipient on user shares');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById'
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('origGroup');

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('newGroup');

		$manager->updateShare($share);
	}

	public function testUpdateShareCantShareWithOwner(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Cannot share with the share owner');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById'
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_USER)
			->setSharedWith('sharedWith');

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_USER)
			->setSharedWith('newUser')
			->setShareOwner('newUser');

		$manager->updateShare($share);
	}

	public function testUpdateShareUser(): void {
		$this->userManager->expects($this->any())->method('userExists')->willReturn(true);

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'userCreateChecks',
				'pathCreateChecks',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_USER)
			->setSharedWith('origUser')
			->setPermissions(1);

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(100);
		$node->method('getPath')->willReturn('/newUser/files/myPath');

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);

		$share = $this->manager->newShare();
		$attrs = $this->manager->newShare()->newAttributes();
		$attrs->setAttribute('app1', 'perm1', true);
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_USER)
			->setSharedWith('origUser')
			->setShareOwner('newUser')
			->setSharedBy('sharer')
			->setPermissions(31)
			->setAttributes($attrs)
			->setNode($node);

		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share)
			->willReturn($share);

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getRelativePath')->with('/newUser/files/myPath')->willReturn('/myPath');
		$this->rootFolder->method('getUserFolder')->with('newUser')->willReturn($userFolder);

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener2, 'post');
		$hookListener2->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'shareType' => IShare::TYPE_USER,
			'shareWith' => 'origUser',
			'uidOwner' => 'sharer',
			'permissions' => 31,
			'path' => '/myPath',
			'attributes' => $attrs->toArray(),
		]);

		$manager->updateShare($share);
	}

	public function testUpdateShareGroup(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'groupCreateChecks',
				'pathCreateChecks',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('origUser')
			->setPermissions(31);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);

		$node = $this->createMock(File::class);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('origUser')
			->setShareOwner('owner')
			->setNode($node)
			->setPermissions(31);

		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share)
			->willReturn($share);

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareLink(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'pathCreateChecks',
				'verifyPassword',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_LINK)
			->setPermissions(15);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_LINK)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('password')
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(15);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('validateExpirationDateLink')->with($share);
		$manager->expects($this->once())->method('verifyPassword')->with('password', null);

		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share)
			->willReturn($share);

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'date' => $tomorrow,
			'uidOwner' => 'owner',
		]);

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'uidOwner' => 'owner',
			'token' => 'token',
			'disabled' => false,
		]);

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareLinkEnableSendPasswordByTalkWithNoPassword(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot enable sending the password by Talk with an empty password');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'pathCreateChecks',
				'verifyPassword',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_LINK)
			->setPermissions(15);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_LINK)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword(null)
			->setSendPasswordByTalk(true)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(15);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->never())->method('verifyPassword');
		$manager->expects($this->never())->method('pathCreateChecks');
		$manager->expects($this->never())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->never())
			->method('update');

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareLogsAttributesAndTokenChanges(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'pathCreateChecks',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_LINK)
			->setToken('oldtoken')
			->setPermissions(1);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$attributes = $this->manager->newShare()->newAttributes();
		$attributes->setAttribute('permissions', 'download', false);
		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_LINK)
			->setToken('newtoken')
			->setHideDownload(true)
			->setAttributes($attributes)
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setNode($file)
			->setPermissions(1);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share)
			->willReturn($share);

		$auditEvents = [];
		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$auditEvents): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditEvents[$event->getOperation()] = $event;
				}
			});

		$manager->updateShare($share);

		$this->assertSame(['sharing.share.attributes_updated', 'sharing.share.token_updated'], array_keys($auditEvents));
		$this->assertSame(
			'The attributes of the share of the %s with ID "%s" were updated: hide download "%s", attributes "%s" (Share ID: %s)',
			$auditEvents['sharing.share.attributes_updated']->getLogMessage(),
		);
		$this->assertSame([
			'itemType' => 'file',
			'itemSource' => 100,
			'hideDownload' => 'enabled',
			'attributes' => 'permissions.download=false',
			'id' => '42',
			'shareType' => IShare::TYPE_LINK,
		], $auditEvents['sharing.share.attributes_updated']->getParameters());
		$this->assertSame(
			'The link token of the share of the %s with ID "%s" was changed (Share ID: %s)',
			$auditEvents['sharing.share.token_updated']->getLogMessage(),
		);
		$this->assertSame([
			'itemType' => 'file',
			'itemSource' => 100,
			'id' => '42',
			'shareType' => IShare::TYPE_LINK,
		], $auditEvents['sharing.share.token_updated']->getParameters());
	}

	public function testUpdateShareWithoutAttributesOrTokenChangeDoesNotLog(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'pathCreateChecks',
			])
			->getMock();

		$attributes = $this->manager->newShare()->newAttributes();
		$attributes->setAttribute('permissions', 'download', false);
		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_LINK)
			->setToken('token')
			->setHideDownload(true)
			->setAttributes($attributes)
			->setPermissions(1);

		$sameAttributes = $this->manager->newShare()->newAttributes();
		$sameAttributes->setAttribute('permissions', 'download', false);
		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_LINK)
			->setToken('token')
			->setHideDownload(true)
			->setAttributes($sameAttributes)
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setNode($this->createMock(File::class))
			->setPermissions(1);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share)
			->willReturn($share);

		$this->dispatcher->expects($this->once())->method('dispatchTyped')->with(self::callback(static fn (Event $event): bool => $event instanceof ShareUpdatedEvent));

		$manager->updateShare($share);
	}

	public function testUpdateShareMail(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('password')
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->once())->method('verifyPassword')->with('password', null);
		$manager->expects($this->once())->method('pathCreateChecks')->with($file);
		$manager->expects($this->once())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share, 'password')
			->willReturn($share);

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'date' => $tomorrow,
			'uidOwner' => 'owner',
		]);

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'uidOwner' => 'owner',
			'token' => 'token',
			'disabled' => false,
		]);

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailEnableSendPasswordByTalk(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword(null)
			->setSendPasswordByTalk(false);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->once())->method('verifyPassword')->with('password', null);
		$manager->expects($this->once())->method('pathCreateChecks')->with($file);
		$manager->expects($this->once())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share, 'password')
			->willReturn($share);

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'date' => $tomorrow,
			'uidOwner' => 'owner',
		]);

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'uidOwner' => 'owner',
			'token' => 'token',
			'disabled' => false,
		]);

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailEnableSendPasswordByTalkWithDifferentPassword(): void {
		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword('anotherPasswordHash')
			->setSendPasswordByTalk(false);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->once())->method('verifyPassword')->with('password', null);
		$manager->expects($this->once())->method('pathCreateChecks')->with($file);
		$manager->expects($this->once())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->once())
			->method('update')
			->with($share, 'password')
			->willReturn($share);

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'date' => $tomorrow,
			'uidOwner' => 'owner',
		]);

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->once())->method('post')->with([
			'itemType' => 'file',
			'itemSource' => 100,
			'uidOwner' => 'owner',
			'token' => 'token',
			'disabled' => false,
		]);

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailEnableSendPasswordByTalkWithNoPassword(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot enable sending the password by Talk with an empty password');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword(null)
			->setSendPasswordByTalk(false);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword(null)
			->setSendPasswordByTalk(true)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->never())->method('verifyPassword');
		$manager->expects($this->never())->method('pathCreateChecks');
		$manager->expects($this->never())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->never())
			->method('update');

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailEnableSendPasswordByTalkRemovingPassword(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot enable sending the password by Talk with an empty password');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword('passwordHash')
			->setSendPasswordByTalk(false);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword(null)
			->setSendPasswordByTalk(true)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->once())->method('verifyPassword');
		$manager->expects($this->never())->method('pathCreateChecks');
		$manager->expects($this->never())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->never())
			->method('update');

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailEnableSendPasswordByTalkRemovingPasswordWithEmptyString(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot enable sending the password by Talk with an empty password');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword('passwordHash')
			->setSendPasswordByTalk(false);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('')
			->setSendPasswordByTalk(true)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->once())->method('verifyPassword');
		$manager->expects($this->never())->method('pathCreateChecks');
		$manager->expects($this->never())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->never())
			->method('update');

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailEnableSendPasswordByTalkWithPreviousPassword(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot enable sending the password by Talk without setting a new password');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword('password')
			->setSendPasswordByTalk(false);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->never())->method('verifyPassword');
		$manager->expects($this->never())->method('pathCreateChecks');
		$manager->expects($this->never())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->never())
			->method('update');

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailDisableSendPasswordByTalkWithPreviousPassword(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot disable sending the password by Talk without setting a new password');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword('passwordHash')
			->setSendPasswordByTalk(true);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('passwordHash')
			->setSendPasswordByTalk(false)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->never())->method('verifyPassword');
		$manager->expects($this->never())->method('pathCreateChecks');
		$manager->expects($this->never())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->never())
			->method('update');

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testUpdateShareMailDisableSendPasswordByTalkWithoutChangingPassword(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot disable sending the password by Talk without setting a new password');

		$manager = $this->createManagerMock()
			->onlyMethods([
				'getShareById',
				'generalChecks',
				'verifyPassword',
				'pathCreateChecks',
				'validateExpirationDateLink',
			])
			->getMock();

		$originalShare = $this->manager->newShare();
		$originalShare->setShareType(IShare::TYPE_EMAIL)
			->setPermissions(Constants::PERMISSION_ALL)
			->setPassword('passwordHash')
			->setSendPasswordByTalk(true);

		$tomorrow = new \DateTime();
		$tomorrow->setTime(0, 0, 0);
		$tomorrow->add(new \DateInterval('P1D'));

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(100);

		$share = $this->manager->newShare();
		$share->setProviderId('foo')
			->setId('42')
			->setShareType(IShare::TYPE_EMAIL)
			->setToken('token')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPassword('passwordHash')
			->setSendPasswordByTalk(false)
			->setExpirationDate($tomorrow)
			->setNode($file)
			->setPermissions(Constants::PERMISSION_ALL);

		$manager->expects($this->once())->method('getShareById')->with('foo:42')->willReturn($originalShare);
		$manager->expects($this->once())->method('generalChecks')->with($share);
		$manager->expects($this->never())->method('verifyPassword');
		$manager->expects($this->never())->method('pathCreateChecks');
		$manager->expects($this->never())->method('validateExpirationDateLink');

		$this->defaultProvider->expects($this->never())
			->method('update');

		$hookListener = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_set_expiration_date', $hookListener, 'post');
		$hookListener->expects($this->never())->method('post');

		$hookListener2 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_password', $hookListener2, 'post');
		$hookListener2->expects($this->never())->method('post');

		$hookListener3 = $this->createMock(DummyShareManagerListener::class);
		Util::connectHook('OCP\Share', 'post_update_permissions', $hookListener3, 'post');
		$hookListener3->expects($this->never())->method('post');

		$manager->updateShare($share);
	}

	public function testMoveShareLink(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot change target of link share');

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_LINK);

		$this->manager->moveShare($share, 'recipient');
	}

	public function testMoveShareUserNotRecipient(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid share recipient');

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_USER);

		$share->setSharedWith('sharedWith');

		$this->manager->moveShare($share, 'recipient');
	}

	public function testMoveShareUser(): void {
		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_USER)
			->setId('42')
			->setProviderId('foo');
		$this->userManager->method('get')
			->with('recipient')
			->willReturn($this->createMock(IUser::class));

		$share->setSharedWith('recipient');

		$this->defaultProvider->method('move')->with($share, 'recipient')->willReturnArgument(0);

		$this->manager->moveShare($share, 'recipient');
	}

	public function testMoveShareGroupNotRecipient(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid share recipient');

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_GROUP);

		$sharedWith = $this->createMock(IGroup::class);
		$share->setSharedWith('shareWith');

		$recipient = $this->createMock(IUser::class);
		$sharedWith->method('inGroup')->with($recipient)->willReturn(false);

		$this->groupManager->method('get')->with('shareWith')->willReturn($sharedWith);
		$this->userManager->method('get')->with('recipient')->willReturn($recipient);

		$this->manager->moveShare($share, 'recipient');
	}

	public function testMoveShareGroupNull(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Group "shareWith" does not exist');

		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_GROUP);
		$share->setSharedWith('shareWith');

		$recipient = $this->createMock(IUser::class);

		$this->groupManager->method('get')->with('shareWith')->willReturn(null);
		$this->userManager->method('get')->with('recipient')->willReturn($recipient);

		$this->manager->moveShare($share, 'recipient');
	}

	public function testMoveShareGroup(): void {
		$share = $this->manager->newShare();
		$share->setShareType(IShare::TYPE_GROUP)
			->setId('42')
			->setProviderId('foo');

		$group = $this->createMock(IGroup::class);
		$share->setSharedWith('group');

		$recipient = $this->createMock(IUser::class);
		$group->method('inGroup')->with($recipient)->willReturn(true);

		$this->groupManager->method('get')->with('group')->willReturn($group);
		$this->userManager->method('get')->with('recipient')->willReturn($recipient);

		$this->defaultProvider->method('move')->with($share, 'recipient')->willReturnArgument(0);

		$this->manager->moveShare($share, 'recipient');
	}

	#[DataProvider('dataTestShareProviderExists')]
	public function testShareProviderExists($shareType, $expected): void {
		$factory = $this->getMockBuilder('OCP\Share\IProviderFactory')->getMock();
		$factory->expects($this->any())->method('getProviderForType')
			->willReturnCallback(function ($id) {
				if ($id === IShare::TYPE_USER) {
					return true;
				}
				throw new ProviderException();
			});

		$manager = $this->createManager($factory);
		$this->assertSame($expected,
			$manager->shareProviderExists($shareType)
		);
	}

	public static function dataTestShareProviderExists() {
		return [
			[IShare::TYPE_USER, true],
			[42, false],
		];
	}

	public function testGetSharesInFolder(): void {
		$factory = new DummyFactory2($this->createMock(ContainerInterface::class));

		$manager = $this->createManager($factory);

		$factory->setProvider($this->defaultProvider);
		$extraProvider = $this->createMock(IShareProvider::class);
		$factory->setSecondProvider($extraProvider);

		$share1 = $this->createMock(IShare::class);
		$share2 = $this->createMock(IShare::class);
		$share3 = $this->createMock(IShare::class);
		$share4 = $this->createMock(IShare::class);

		$folder = $this->createMock(Folder::class);

		$this->defaultProvider->method('getSharesInFolder')
			->with(
				$this->equalTo('user'),
				$this->equalTo($folder),
				$this->equalTo(false)
			)->willReturn([
				1 => [$share1],
				2 => [$share2],
			]);

		$extraProvider->method('getSharesInFolder')
			->with(
				$this->equalTo('user'),
				$this->equalTo($folder),
				$this->equalTo(false)
			)->willReturn([
				2 => [$share3],
				3 => [$share4],
			]);

		$result = $manager->getSharesInFolder('user', $folder, false);

		$expects = [
			1 => [$share1],
			2 => [$share2, $share3],
			3 => [$share4],
		];

		$this->assertSame($expects, $result);
	}

	public function testGetSharesInFolderOwnerless(): void {
		$factory = new DummyFactory2($this->createMock(ContainerInterface::class));

		$manager = $this->createManager($factory);

		$factory->setProvider($this->defaultProvider);
		$extraProvider = $this->createMock(IShareProviderSupportsAllSharesInFolder::class);
		$factory->setSecondProvider($extraProvider);

		$share1 = $this->createMock(IShare::class);
		$share2 = $this->createMock(IShare::class);

		$mount = $this->createMock(IShareOwnerlessMount::class);

		$folder = $this->createMock(Folder::class);
		$folder
			->method('getMountPoint')
			->willReturn($mount);

		$this->defaultProvider
			->method('getAllSharesInFolder')
			->with($folder)
			->willReturn([1 => [$share1]]);

		$extraProvider
			->method('getAllSharesInFolder')
			->with($folder)
			->willReturn([1 => [$share2]]);

		$this->assertSame([
			1 => [$share1, $share2],
		], $manager->getSharesInFolder('user', $folder));
	}

	public function testGetAccessList(): void {
		$factory = new DummyFactory2($this->createMock(ContainerInterface::class));

		$manager = $this->createManager($factory);

		$factory->setProvider($this->defaultProvider);
		$extraProvider = $this->createMock(IShareProvider::class);
		$factory->setSecondProvider($extraProvider);

		$nodeOwner = $this->createMock(IUser::class);
		$nodeOwner->expects($this->once())
			->method('getUID')
			->willReturn('user1');

		$node = $this->createMock(Node::class);
		$node->expects($this->once())
			->method('getOwner')
			->willReturn($nodeOwner);
		$node->method('getId')
			->willReturn(42);

		$userFolder = $this->createMock(IUserFolder::class);
		$file = $this->createMock(File::class);
		$folder = $this->createMock(Folder::class);

		$owner = $this->createMock(IUser::class);
		$owner->expects($this->once())
			->method('getUID')
			->willReturn('owner');

		$file->method('getParent')
			->willReturn($folder);
		$file->method('getPath')
			->willReturn('/owner/files/folder/file');
		$file->method('getOwner')
			->willReturn($owner);
		$file->method('getId')
			->willReturn(23);
		$folder->method('getParent')
			->willReturn($userFolder);
		$folder->method('getPath')
			->willReturn('/owner/files/folder');
		$userFolder->method('getFirstNodeById')
			->with($this->equalTo(42))
			->willReturn($file);
		$userFolder->method('getPath')
			->willReturn('/user1/files');

		$this->userManager->method('userExists')
			->with($this->equalTo('user1'))
			->willReturn(true);

		$this->defaultProvider->method('getAccessList')
			->with(
				$this->equalTo([$file, $folder]),
				false
			)
			->willReturn([
				'users' => [
					'user1',
					'user2',
					'user3',
					'123456',
				],
				'public' => true,
			]);

		$extraProvider->method('getAccessList')
			->with(
				$this->equalTo([$file, $folder]),
				false
			)
			->willReturn([
				'users' => [
					'user3',
					'user4',
					'user5',
					'234567',
				],
				'remote' => true,
			]);

		$this->rootFolder->method('getUserFolder')
			->with($this->equalTo('user1'))
			->willReturn($userFolder);

		$expected = [
			'users' => ['owner', 'user1', 'user2', 'user3', '123456', 'user4', 'user5', '234567'],
			'remote' => true,
			'public' => true,
		];

		$result = $manager->getAccessList($node, true, false);

		$this->assertSame($expected['public'], $result['public']);
		$this->assertSame($expected['remote'], $result['remote']);
		$this->assertSame($expected['users'], $result['users']);
	}

	public function testGetAccessListWithCurrentAccess(): void {
		$factory = new DummyFactory2($this->createMock(ContainerInterface::class));

		$manager = $this->createManager($factory);

		$factory->setProvider($this->defaultProvider);
		$extraProvider = $this->createMock(IShareProvider::class);
		$factory->setSecondProvider($extraProvider);

		$nodeOwner = $this->createMock(IUser::class);
		$nodeOwner->expects($this->once())
			->method('getUID')
			->willReturn('user1');

		$node = $this->createMock(Node::class);
		$node->expects($this->once())
			->method('getOwner')
			->willReturn($nodeOwner);
		$node->method('getId')
			->willReturn(42);

		$userFolder = $this->createMock(IUserFolder::class);
		$file = $this->createMock(File::class);

		$owner = $this->createMock(IUser::class);
		$owner->expects($this->once())
			->method('getUID')
			->willReturn('owner');
		$folder = $this->createMock(Folder::class);

		$file->method('getParent')
			->willReturn($folder);
		$file->method('getPath')
			->willReturn('/owner/files/folder/file');
		$file->method('getOwner')
			->willReturn($owner);
		$file->method('getId')
			->willReturn(23);
		$folder->method('getParent')
			->willReturn($userFolder);
		$folder->method('getPath')
			->willReturn('/owner/files/folder');
		$userFolder->method('getFirstNodeById')
			->with($this->equalTo(42))
			->willReturn($file);
		$userFolder->method('getPath')
			->willReturn('/user1/files');

		$this->userManager->method('userExists')
			->with($this->equalTo('user1'))
			->willReturn(true);

		$this->defaultProvider->method('getAccessList')
			->with(
				$this->equalTo([$file, $folder]),
				true
			)
			->willReturn([
				'users' => [
					'user1' => [],
					'user2' => [],
					'user3' => [],
					'123456' => [],
				],
				'public' => true,
			]);

		$extraProvider->method('getAccessList')
			->with(
				$this->equalTo([$file, $folder]),
				true
			)
			->willReturn([
				'users' => [
					'user3' => [],
					'user4' => [],
					'user5' => [],
					'234567' => [],
				],
				'remote' => [
					'remote1',
				],
			]);

		$this->rootFolder->method('getUserFolder')
			->with($this->equalTo('user1'))
			->willReturn($userFolder);

		$expected = [
			'users' => [
				'owner' => [
					'node_id' => 23,
					'node_path' => '/folder/file'
				]
				, 'user1' => [], 'user2' => [], 'user3' => [], '123456' => [], 'user4' => [], 'user5' => [], '234567' => []],
			'remote' => [
				'remote1',
			],
			'public' => true,
		];

		$result = $manager->getAccessList($node, true, true);

		$this->assertSame($expected['public'], $result['public']);
		$this->assertSame($expected['remote'], $result['remote']);
		$this->assertSame($expected['users'], $result['users']);
	}

	public function testGetAllShares(): void {
		$factory = new DummyFactory2($this->createMock(ContainerInterface::class));

		$manager = $this->createManager($factory);

		$factory->setProvider($this->defaultProvider);
		$extraProvider = $this->createMock(IShareProvider::class);
		$factory->setSecondProvider($extraProvider);

		$share1 = $this->createMock(IShare::class);
		$share2 = $this->createMock(IShare::class);
		$share3 = $this->createMock(IShare::class);
		$share4 = $this->createMock(IShare::class);

		$this->defaultProvider->method('getAllShares')
			->willReturnCallback(function () use ($share1, $share2) {
				yield $share1;
				yield $share2;
			});
		$extraProvider->method('getAllShares')
			->willReturnCallback(function () use ($share3, $share4) {
				yield $share3;
				yield $share4;
			});

		// "yield from", used in "getAllShares()", does not reset the keys, so
		// "use_keys" has to be disabled to collect all the values while
		// ignoring the keys returned by the generator.
		$result = iterator_to_array($manager->getAllShares(), $use_keys = false);

		$expects = [$share1, $share2, $share3, $share4];

		$this->assertSame($expects, $result);
	}

	public static function dataCurrentUserCanEnumerateTargetUser(): array {
		return [
			'Full match guest' => [true, true, false, false, false, false, false, true],
			'Full match user' => [false, true, false, false, false, false, false, true],
			'Enumeration off guest' => [true, false, false, false, false, false, false, false],
			'Enumeration off user' => [false, false, false, false, false, false, false, false],
			'Enumeration guest' => [true, false, true, false, false, false, false, true],
			'Enumeration user' => [false, false, true, false, false, false, false, true],

			// Restricted enumerations guests never works
			'Guest phone' => [true, false, true, true, false, false, false, false],
			'Guest group' => [true, false, true, false, true, false, false, false],
			'Guest both' => [true, false, true, true, true, false, false, false],

			// Restricted enumerations users
			'User phone but not known' => [false, false, true, true, false, false, false, false],
			'User phone known' => [false, false, true, true, false, true, false, true],
			'User group but no match' => [false, false, true, false, true, false, false, false],
			'User group with match' => [false, false, true, false, true, false, true, true],
		];
	}

	/**
	 * @param bool $expected
	 */
	#[DataProvider('dataCurrentUserCanEnumerateTargetUser')]
	public function testCurrentUserCanEnumerateTargetUser(bool $currentUserIsGuest, bool $allowEnumerationFullMatch, bool $allowEnumeration, bool $limitEnumerationToPhone, bool $limitEnumerationToGroups, bool $isKnownToUser, bool $haveCommonGroup, bool $expected): void {
		/** @var IManager|MockObject $manager */
		$manager = $this->createManagerMock()
			->onlyMethods([
				'allowEnumerationFullMatch',
				'allowEnumeration',
				'limitEnumerationToPhone',
				'limitEnumerationToGroups',
			])
			->getMock();

		$manager->method('allowEnumerationFullMatch')
			->willReturn($allowEnumerationFullMatch);
		$manager->method('allowEnumeration')
			->willReturn($allowEnumeration);
		$manager->method('limitEnumerationToPhone')
			->willReturn($limitEnumerationToPhone);
		$manager->method('limitEnumerationToGroups')
			->willReturn($limitEnumerationToGroups);

		$this->knownUserService->method('isKnownToUser')
			->with('current', 'target')
			->willReturn($isKnownToUser);

		$currentUser = null;
		if (!$currentUserIsGuest) {
			$currentUser = $this->createMock(IUser::class);
			$currentUser->method('getUID')
				->willReturn('current');
		}
		$targetUser = $this->createMock(IUser::class);
		$targetUser->method('getUID')
			->willReturn('target');

		if ($haveCommonGroup) {
			$this->groupManager->method('getUserGroupIds')
				->willReturnMap([
					[$targetUser, ['gid1', 'gid2']],
					[$currentUser, ['gid2', 'gid3']],
				]);
		} else {
			$this->groupManager->method('getUserGroupIds')
				->willReturnMap([
					[$targetUser, ['gid1', 'gid2']],
					[$currentUser, ['gid3', 'gid4']],
				]);
		}

		$this->assertSame($expected, $manager->currentUserCanEnumerateTargetUser($currentUser, $targetUser));
	}

	public function testDuplicateCustomTokens(): void {
		$factory = new DummyFactory2($this->createMock(ContainerInterface::class));
		$manager = $this->createManager($factory);
		$factory->setProvider($this->defaultProvider);

		$this->config
			->method('getAppValue')
			->willReturnMap([
				['core', 'shareapi_enabled', 'yes', 'yes'],
				['core', 'shareapi_allow_links', 'yes', 'yes'],
				['core', 'shareapi_allow_links_exclude_groups', '[]', '[]'],
				['core', 'shareapi_enforce_links_password_excluded_groups', '', ''],
			]);

		$owner1 = $this->createMock(IUser::class);
		$owner1->method('getUID')->willReturn('alice');
		$owner1->method('isEnabled')->willReturn(true);

		$this->userManager->method('get')->willReturn($owner1);

		$storage1 = $this->createMock(IStorage::class);
		$storage1->method('instanceOfStorage')->willReturn(false);

		$node1 = $this->createMock(File::class);
		$node1->method('getId')->willReturn(1);
		$node1->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$node1->method('getStorage')->willReturn($storage1);

		$userFolder1 = $this->createMock(IUserFolder::class);
		$userFolder1->method('getById')->willReturn([$node1]);
		$userFolder1->method('getFirstNodeById')->willReturn($node1);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder1);

		$share1 = $manager->newShare();
		$share1->setId(1)
			->setProviderId('prov')
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('alice')
			->setShareOwner('alice')
			->setNode($node1)
			->setPermissions(Constants::PERMISSION_READ)
			->setToken('abc123');

		$owner2 = $this->createMock(IUser::class);
		$owner2->method('getUID')->willReturn('bob');
		$owner2->method('isEnabled')->willReturn(true);

		$this->userManager->method('get')->willReturn($owner2);

		$storage2 = $this->createMock(IStorage::class);
		$storage2->method('instanceOfStorage')->willReturn(false);

		$node2 = $this->createMock(File::class);
		$node2->method('getId')->willReturn(2);
		$node2->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$node2->method('getStorage')->willReturn($storage2);

		$userFolder2 = $this->createMock(IUserFolder::class);
		$userFolder2->method('getById')->willReturn([$node2]);
		$userFolder2->method('getFirstNodeById')->willReturn($node2);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder2);

		$share2 = $manager->newShare();
		$share2->setId(2)
			->setProviderId('prov')
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy('bob')
			->setShareOwner('bob')
			->setNode($node2)
			->setPermissions(Constants::PERMISSION_READ)
			->setToken('def456');

		$this->defaultProvider
			->method('create')
			->willReturnCallback(fn (IShare $share) => $share->getId() === $share2->getId() ? $share2 : $share1);
		$this->defaultProvider
			->method('getShareById')
			->willReturnCallback(fn ($id) => $id === '2' ? $share2 : $share1);
		$this->defaultProvider->method('update')
			->willReturnCallback(fn (IShare $share) => $share->getId() === $share2->getId() ? $share2 : $share1);
		$this->defaultProvider->method('getShareByToken')->with('abc123')->willReturn($share1);

		$this->manager->createShare($share1);

		// It is currently not possible to set a custome token on share creation
		// so emulate the behavior by creating the share first with a randomly
		// generated unique share token and then update the share with the
		// duplicate token
		$share2 = $manager->createShare($share2);
		$share2->setToken('abc123');

		$this->expectException(ShareTokenException::class);
		$share2 = $manager->updateShare($share2);

		$this->assertNotEquals($share1->getToken(), $share2->getToken());
	}

	public static function isExpiredData(): array {
		return [
			['P2D', false, false],
			['P2D', true, true],
			['PT5M', false, false],
			['PT5M', true, true],
		];
	}

	#[DataProvider('isExpiredData')]
	public function testIsExpired(string $duration, bool $past, bool $expired): void {
		$date = new \DateTime();
		$date->setTime(0, 0, 0);
		if ($past) {
			$date->sub(new \DateInterval($duration));
		} else {
			$date->add(new \DateInterval($duration));
		}
		$share = $this->manager->newShare();
		$share->setExpirationDate($date);

		$manager = $this->createManagerMock()
			->onlyMethods(['deleteShare'])
			->getMock();

		$this->defaultProvider->expects($this->once())
			->method('getShareById')
			->with('42')
			->willReturn($share);

		if ($expired) {
			$manager->expects($this->once())
				->method('deleteShare')
				->with($share);
			$this->expectException(ShareNotFound::class);
		}

		$res = $manager->getShareById('default:42');

		if (!$expired) {
			$this->assertSame($share, $res);
		}
	}
}

class DummyFactory implements IProviderFactory {
	/** @var IShareProvider */
	protected $provider;

	public function __construct(ContainerInterface $serverContainer) {
	}

	/**
	 * @param IShareProvider $provider
	 */
	public function setProvider($provider) {
		$this->provider = $provider;
	}

	/**
	 * @param string $id
	 * @return IShareProvider
	 */
	#[\Override]
	public function getProvider($id) {
		return $this->provider;
	}

	/**
	 * @param int $shareType
	 * @return IShareProvider
	 */
	#[\Override]
	public function getProviderForType($shareType) {
		return $this->provider;
	}

	/**
	 * @return IShareProvider[]
	 */
	#[\Override]
	public function getAllProviders() {
		return [$this->provider];
	}

	#[\Override]
	public function registerProvider(string $shareProvier): void {
	}
}

class DummyFactory2 extends DummyFactory {
	/** @var IShareProvider */
	private $provider2;

	/**
	 * @param IShareProvider $provider
	 */
	public function setSecondProvider($provider) {
		$this->provider2 = $provider;
	}

	#[\Override]
	public function getAllProviders() {
		return [$this->provider, $this->provider2];
	}

	#[\Override]
	public function registerProvider(string $shareProvier): void {
	}
}
