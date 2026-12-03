<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Node;

use OC\Files\FileInfo;
use OC\Files\Mount\Manager;
use OC\Files\Mount\MountPoint;
use OC\Files\Node\Root;
use OC\Files\Storage\Storage;
use OC\Files\View;
use OC\Memcache\ArrayCache;
use OCP\Cache\CappedMemoryCache;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\IUserFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Exceptions\UserNotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Class RootTest
 *
 * @package Test\Files\Node
 */
class RootTest extends \Test\TestCase {
	private IUser&MockObject $user;
	private Manager&MockObject $manager;
	private IUserMountCache&MockObject $userMountCache;
	private LoggerInterface&MockObject $logger;
	private IUserManager&MockObject $userManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	protected ICacheFactory&MockObject $cacheFactory;
	protected IAppConfig&MockObject $appConfig;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->user = $this->createMock(IUser::class);
		$this->manager = $this->getMockBuilder(Manager::class)
			->disableOriginalConstructor()
			->getMock();
		$this->userMountCache = $this->getMockBuilder('\OCP\Files\Config\IUserMountCache')
			->disableOriginalConstructor()
			->getMock();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createLocal')
			->willReturnCallback(function () {
				return new ArrayCache();
			});
		$this->appConfig = $this->createMock(IAppConfig::class);
	}

	/**
	 * @return View&MockObject $view
	 */
	protected function getRootViewMock() {
		$view = $this->createMock(View::class);
		$view->expects($this->any())
			->method('getRoot')
			->willReturn('');
		return $view;
	}

	public function testGet(): void {
		/**
		 * @var Storage $storage
		 */
		$storage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()
			->getMock();
		$view = $this->getRootViewMock();
		$root = new Root(
			$this->manager,
			$view,
			$this->user,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->appConfig,
		);

		$view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn(new FileInfo('', $this->createMock(IStorage::class), '', ['fileid' => 10, 'path' => 'bar/foo', 'name', 'mimetype' => 'text/plain'], $this->createMock(IMountPoint::class)));

		Server::get(Manager::class)->addMount(new MountPoint($storage, ''));
		$node = $root->get('/bar/foo');
		$this->assertEquals(10, $node->getId());
		$this->assertInstanceOf('\OC\Files\Node\File', $node);
	}

	public function testGetNotFound(): void {
		$this->expectException(NotFoundException::class);

		/**
		 * @var Storage $storage
		 */
		$storage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()
			->getMock();
		$view = $this->getRootViewMock();
		$root = new Root(
			$this->manager,
			$view,
			$this->user,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->appConfig,
		);

		$view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn(false);

		Server::get(Manager::class)->addMount(new MountPoint($storage, ''));
		$root->get('/bar/foo');
	}

	public function testGetInvalidPath(): void {
		$this->expectException(NotPermittedException::class);

		$view = $this->getRootViewMock();
		$root = new Root(
			$this->manager,
			$view,
			$this->user,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->appConfig,
		);

		$root->get('/../foo');
	}

	public function testGetNoStorages(): void {
		$this->expectException(NotFoundException::class);

		$view = $this->getRootViewMock();
		$root = new Root(
			$this->manager,
			$view,
			$this->user,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->appConfig,
		);

		$root->get('/bar/foo');
	}

	public function testGetUserFolder(): void {
		$root = new Root(
			$this->manager,
			$this->getRootViewMock(),
			$this->user,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->appConfig,
		);
		$user = $this->createMock(IUser::class);
		$user
			->expects($this->once())
			->method('getUID')
			->willReturn('MyUserId');
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('MyUserId')
			->willReturn($user);
		/** @var CappedMemoryCache&MockObject $cappedMemoryCache */
		$cappedMemoryCache = $this->createMock(CappedMemoryCache::class);
		$cappedMemoryCache
			->expects($this->once())
			->method('hasKey')
			->willReturn(true);
		$folder = $this->createMock(IUserFolder::class);
		$cappedMemoryCache
			->expects($this->once())
			->method('get')
			->with('MyUserId')
			->willReturn($folder);

		$this->invokePrivate($root, 'userFolderCache', [$cappedMemoryCache]);
		$this->assertEquals($folder, $root->getUserFolder('MyUserId'));
	}

	public function testGetUserFolderWithNoUserObj(): void {
		$this->expectException(UserNotFoundException::class);
		$this->expectExceptionMessage('Backends provided no user object');

		$root = new Root(
			$this->createMock(Manager::class),
			$this->getRootViewMock(),
			null,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->appConfig,
		);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('NotExistingUser')
			->willReturn(null);
		$this->logger
			->expects($this->once())
			->method('error')
			->with(
				'Backends provided no user object for NotExistingUser',
				$this->anything()
			);

		$root->getUserFolder('NotExistingUser');
	}

	private function getRootWithCachedPath(string $cachedPath): Root&MockObject {
		$cache = new ArrayCache();
		$cache->set('user::42', $cachedPath);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createLocal')
			->willReturn($cache);
		$this->user->method('getUID')
			->willReturn('user');

		return $this->getMockBuilder(Root::class)
			->setConstructorArgs([
				$this->manager,
				$this->getRootViewMock(),
				$this->user,
				$this->userMountCache,
				$this->logger,
				$this->userManager,
				$this->eventDispatcher,
				$cacheFactory,
				$this->appConfig,
			])
			->onlyMethods(['get', 'getByIdInPath'])
			->getMock();
	}

	public function testGetFirstNodeByIdInPathIgnoresCachedPathOutsidePath(): void {
		$root = $this->getRootWithCachedPath('/user/files_trashbin/files/a.txt.d123');
		$root->expects($this->never())
			->method('get');
		$root->expects($this->once())
			->method('getByIdInPath')
			->with(42, '/user/files')
			->willReturn([]);

		$this->assertNull($root->getFirstNodeByIdInPath(42, '/user/files'));
	}

	public function testGetFirstNodeByIdInPathUsesCachedPathInsidePath(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')
			->willReturn(42);
		$root = $this->getRootWithCachedPath('/user/files/a.txt');
		$root->expects($this->once())
			->method('get')
			->with('/user/files/a.txt')
			->willReturn($node);
		$root->expects($this->never())
			->method('getByIdInPath');

		$this->assertSame($node, $root->getFirstNodeByIdInPath(42, '/user/files'));
	}
}
