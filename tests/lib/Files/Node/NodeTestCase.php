<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Node;

use OC\Files\FileInfo;
use OC\Files\Mount\Manager;
use OC\Files\Node\File;
use OC\Files\Node\Folder;
use OC\Files\Node\Root;
use OC\Files\Storage\Storage;
use OC\Files\View;
use OC\Memcache\ArrayCache;
use OCP\Constants;
use OCP\EventDispatcher\GenericEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICache;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Class NodeTest
 *
 * @package Test\Files\Node
 */
abstract class NodeTestCase extends \Test\TestCase {
	protected IUser&MockObject $user;
	protected Manager&MockObject $manager;
	protected View&MockObject $view;
	protected Root&MockObject $root;
	protected IUserMountCache&MockObject $userMountCache;
	protected LoggerInterface&MockObject $logger;
	protected IUserManager&MockObject $userManager;
	protected IEventDispatcher&MockObject $eventDispatcher;
	protected ICacheFactory&MockObject $cacheFactory;
	protected IAppConfig&MockObject $appConfig;
	/** @var list<array{string, callable}> */
	private array $nodeHookListeners = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->user = $this->createMock(IUser::class);
		$this->manager = $this->getMockBuilder(Manager::class)
			->disableOriginalConstructor()
			->getMock();
		$this->view = $this->getMockBuilder(View::class)
			->disableOriginalConstructor()
			->getMock();
		$this->view->expects($this->any())
			->method('getRoot')
			->willReturn('');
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

		$this->root = $this->getMockBuilder(Root::class)
			->setConstructorArgs([$this->manager, $this->view, $this->user, $this->userMountCache, $this->logger, $this->userManager, $this->eventDispatcher, $this->cacheFactory, $this->appConfig])
			->getMock();
	}

	#[\Override]
	protected function tearDown(): void {
		$dispatcher = Server::get(IEventDispatcher::class);
		foreach ($this->nodeHookListeners as [$eventName, $listener]) {
			$dispatcher->removeListener($eventName, $listener);
		}
		$this->nodeHookListeners = [];
		parent::tearDown();
	}

	/**
	 * Listen to the `\OCP\Files::$hook` event sent by the node, the listener receives the affected nodes
	 */
	protected function listenToNodeHook(string $hook, callable $listener): void {
		$eventName = '\OCP\Files::' . $hook;
		$eventListener = static function (GenericEvent $event) use ($listener): void {
			$subject = $event->getSubject();
			$listener(...(is_array($subject) ? $subject : [$subject]));
		};
		Server::get(IEventDispatcher::class)->addListener($eventName, $eventListener);
		$this->nodeHookListeners[] = [$eventName, $eventListener];
	}

	/**
	 * @return View|\PHPUnit\Framework\MockObject\MockObject $view
	 */
	protected function getRootViewMock() {
		$view = $this->createMock(View::class);
		$view->expects($this->any())
			->method('getRoot')
			->willReturn('');
		return $view;
	}

	abstract protected function createTestNode(IRootFolder $root, View&MockObject $view, string $path, array $data = [], string $internalPath = '', ?IStorage $storage = null): Node;

	/**
	 * @return class-string<Node>
	 */
	abstract protected function getNodeClass(): string;

	/**
	 * @return class-string<Node>
	 */
	abstract protected function getNonExistingNodeClass(): string;

	/**
	 * @return string
	 */
	abstract protected function getViewDeleteMethod(): string;

	protected function getMockStorage(): IStorage&MockObject {
		$storage = $this->getMockBuilder(IStorage::class)
			->disableOriginalConstructor()
			->getMock();
		$storage->expects($this->any())
			->method('getId')
			->willReturn('home::someuser');
		$storage->method('getCache')
			->willReturn($this->createMock(ICache::class));
		return $storage;
	}

	protected function getFileInfo($data, $internalPath = '', ?IStorage $storage = null) {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getStorage')
			->willReturn($storage);
		return new FileInfo('', $this->getMockStorage(), $internalPath, $data, $mount);
	}

	public function testDelete(): void {
		$this->root->expects($this->never())
			->method('emit');
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL]));

		$this->view->expects($this->once())
			->method($this->getViewDeleteMethod())
			->with('/bar/foo')
			->willReturn(true);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$node->delete();
	}

	public function testDeleteHooks(): void {
		$test = $this;
		$hooksRun = 0;
		/**
		 * @param File $node
		 */
		$preListener = function ($node) use (&$test, &$hooksRun): void {
			$test->assertInstanceOf($this->getNodeClass(), $node);
			$test->assertEquals('foo', $node->getInternalPath());
			$test->assertEquals('/bar/files/foo', $node->getPath());
			$test->assertEquals(1, $node->getId());
			$hooksRun++;
		};

		/**
		 * @param File $node
		 */
		$postListener = function ($node) use (&$test, &$hooksRun): void {
			$test->assertInstanceOf($this->getNonExistingNodeClass(), $node);
			$test->assertEquals('foo', $node->getInternalPath());
			$test->assertEquals('/bar/files/foo', $node->getPath());
			$test->assertEquals(1, $node->getId());
			$test->assertEquals('text/plain', $node->getMimeType());
			$hooksRun++;
		};

		$root = new Root(
			$this->manager,
			$this->view,
			$this->user,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->createMock(IAppConfig::class),
		);

		$this->listenToNodeHook('preDelete', $preListener);
		$this->listenToNodeHook('postDelete', $postListener);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->with('/bar/files/foo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 1, 'mimetype' => 'text/plain'], 'foo'));

		$this->view->expects($this->once())
			->method($this->getViewDeleteMethod())
			->with('/bar/files/foo')
			->willReturn(true);

		$node = $this->createTestNode($root, $this->view, '/bar/files/foo');
		$node->delete();
		$this->assertEquals(2, $hooksRun);
	}

	public static function pathOutsideUserFilesProvider(): array {
		return [
			['/bar/files_versions/foo'],
			['/bar/filesfoo'],
			['/appdata_x/foo'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('pathOutsideUserFilesProvider')]
	public function testNoHooksOutsideUserFiles(string $path): void {
		$hooksRun = 0;
		$listener = function () use (&$hooksRun): void {
			$hooksRun++;
		};
		$this->listenToNodeHook('preDelete', $listener);
		$this->listenToNodeHook('postDelete', $listener);
		$this->listenToNodeHook('preTouch', $listener);
		$this->listenToNodeHook('postTouch', $listener);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 1, 'mimetype' => 'text/plain'], 'foo'));
		$this->view->expects($this->once())
			->method($this->getViewDeleteMethod())
			->with($path)
			->willReturn(true);
		$this->view->expects($this->once())
			->method('touch')
			->with($path, 100)
			->willReturn(true);

		$node = $this->createTestNode($this->root, $this->view, $path);
		$node->touch(100);
		$node->delete();
		$this->assertEquals(0, $hooksRun);
	}

	public function testNoDuplicateHooksWhenViewSendsThem(): void {
		$hooksRun = 0;
		$listener = function () use (&$hooksRun): void {
			$hooksRun++;
		};
		$this->listenToNodeHook('preDelete', $listener);
		$this->listenToNodeHook('postDelete', $listener);
		$this->listenToNodeHook('preTouch', $listener);
		$this->listenToNodeHook('postTouch', $listener);

		$this->view->method('shouldEmitHooks')
			->with('/bar/files/foo')
			->willReturn(true);
		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 1, 'mimetype' => 'text/plain'], 'foo'));
		$this->view->expects($this->once())
			->method($this->getViewDeleteMethod())
			->willReturn(true);
		$this->view->expects($this->once())
			->method('touch')
			->willReturn(true);

		$node = $this->createTestNode($this->root, $this->view, '/bar/files/foo');
		$node->touch(100);
		$node->delete();
		$this->assertEquals(0, $hooksRun);
	}

	public function testDeleteNotPermitted(): void {
		$this->expectException(NotPermittedException::class);

		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_READ]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$node->delete();
	}

	public function testStat(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$stat = [
			'fileid' => 1,
			'size' => 100,
			'etag' => 'qwerty',
			'mtime' => 50,
			'permissions' => 0
		];

		$this->view->expects($this->once())
			->method('stat')
			->with('/bar/foo')
			->willReturn($stat);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals($stat, $node->stat());
	}

	public function testGetId(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$stat = $this->getFileInfo([
			'fileid' => 1,
			'size' => 100,
			'etag' => 'qwerty',
			'mtime' => 50
		]);

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($stat);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals(1, $node->getId());
	}

	public function testGetSize(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$stat = $this->getFileInfo([
			'fileid' => 1,
			'size' => 100,
			'etag' => 'qwerty',
			'mtime' => 50
		]);

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($stat);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals(100, $node->getSize());
	}

	public function testGetEtag(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$stat = $this->getFileInfo([
			'fileid' => 1,
			'size' => 100,
			'etag' => 'qwerty',
			'mtime' => 50
		]);

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($stat);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals('qwerty', $node->getEtag());
	}

	public function testGetMTime(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$stat = $this->getFileInfo([
			'fileid' => 1,
			'size' => 100,
			'etag' => 'qwerty',
			'mtime' => 50
		]);

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($stat);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals(50, $node->getMTime());
	}

	public function testGetStorage(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);
		/**
		 * @var Storage|\PHPUnit\Framework\MockObject\MockObject $storage
		 */
		$storage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()
			->getMock();

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo', [], 'foo', $storage);
		$this->assertEquals($storage, $node->getStorage());
	}

	public function testGetPath(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals('/bar/foo', $node->getPath());
	}

	public function testGetInternalPath(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);
		/**
		 * @var Storage|\PHPUnit\Framework\MockObject\MockObject $storage
		 */
		$storage = $this->getMockBuilder('\OC\Files\Storage\Storage')
			->disableOriginalConstructor()
			->getMock();

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($this->getFileInfo([], 'foo'));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals('foo', $node->getInternalPath());
	}

	public function testGetName(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$this->assertEquals('foo', $node->getName());
	}

	public function testTouchSetMTime(): void {
		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$this->view->expects($this->once())
			->method('touch')
			->with('/bar/foo', 100)
			->willReturn(true);

		$this->view->expects($this->once())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$node->touch(100);
		$this->assertEquals(100, $node->getMTime());
	}

	public function testTouchHooks(): void {
		$test = $this;
		$hooksRun = 0;
		/**
		 * @param File $node
		 */
		$preListener = function ($node) use (&$test, &$hooksRun): void {
			$test->assertEquals('foo', $node->getInternalPath());
			$test->assertEquals('/bar/files/foo', $node->getPath());
			$hooksRun++;
		};

		/**
		 * @param File $node
		 */
		$postListener = function ($node) use (&$test, &$hooksRun): void {
			$test->assertEquals('foo', $node->getInternalPath());
			$test->assertEquals('/bar/files/foo', $node->getPath());
			$hooksRun++;
		};

		$root = new Root(
			$this->manager,
			$this->view,
			$this->user,
			$this->userMountCache,
			$this->logger,
			$this->userManager,
			$this->eventDispatcher,
			$this->cacheFactory,
			$this->createMock(IAppConfig::class),
		);
		$this->listenToNodeHook('preTouch', $preListener);
		$this->listenToNodeHook('postTouch', $postListener);

		$this->view->expects($this->once())
			->method('touch')
			->with('/bar/files/foo', 100)
			->willReturn(true);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->with('/bar/files/foo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL], 'foo'));

		$node = $this->createTestNode($root, $this->view, '/bar/files/foo');
		$node->touch(100);
		$this->assertEquals(2, $hooksRun);
	}

	public function testTouchNotPermitted(): void {
		$this->expectException(NotPermittedException::class);

		$this->root->expects($this->any())
			->method('getUser')
			->willReturn($this->user);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->with('/bar/foo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_READ]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$node->touch(100);
	}

	public function testInvalidPath(): void {
		$this->expectException(InvalidPathException::class);

		$node = $this->createTestNode($this->root, $this->view, '/../foo');
		$node->getFileInfo();
	}

	public function testCopySameStorage(): void {
		$this->view->expects($this->any())
			->method('copy')
			->with('/bar/foo', '/bar/asd')
			->willReturn(true);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 3]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new Folder($this->root, $this->view, '/bar');
		$newNode = $this->createTestNode($this->root, $this->view, '/bar/asd');

		$this->root->method('get')
			->willReturnMap([
				['/bar/asd', $newNode],
				['/bar', $parentNode]
			]);

		$target = $node->copy('/bar/asd');
		$this->assertInstanceOf($this->getNodeClass(), $target);
		$this->assertEquals(3, $target->getId());
	}

	public function testCopyNotPermitted(): void {
		$this->expectException(NotPermittedException::class);

		/**
		 * @var Storage|\PHPUnit\Framework\MockObject\MockObject $storage
		 */
		$storage = $this->createMock('\OC\Files\Storage\Storage');

		$this->root->expects($this->never())
			->method('getMount');

		$storage->expects($this->never())
			->method('copy');

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_READ, 'fileid' => 3]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new Folder($this->root, $this->view, '/bar');

		$this->root->expects($this->once())
			->method('get')
			->willReturnMap([
				['/bar', $parentNode]
			]);

		$node->copy('/bar/asd');
	}

	public function testCopyNoParent(): void {
		$this->expectException(NotFoundException::class);

		$this->view->expects($this->never())
			->method('copy');

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');

		$this->root->expects($this->once())
			->method('get')
			->with('/bar/asd')
			->willThrowException(new NotFoundException());

		$node->copy('/bar/asd/foo');
	}

	public function testCopyParentIsFile(): void {
		$this->expectException(NotPermittedException::class);

		$this->view->expects($this->never())
			->method('copy');

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new File($this->root, $this->view, '/bar');

		$this->root->expects($this->once())
			->method('get')
			->willReturnMap([
				['/bar', $parentNode]
			]);

		$node->copy('/bar/asd');
	}

	public function testMoveSameStorage(): void {
		$this->view->expects($this->any())
			->method('rename')
			->with('/bar/foo', '/bar/asd')
			->willReturn(true);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 1]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new Folder($this->root, $this->view, '/bar');

		$this->root->expects($this->any())
			->method('get')
			->willReturnMap([['/bar', $parentNode], ['/bar/asd', $node]]);

		$target = $node->move('/bar/asd');
		$this->assertInstanceOf($this->getNodeClass(), $target);
		$this->assertEquals(1, $target->getId());
		$this->assertEquals('/bar/asd', $node->getPath());
	}

	public static function moveOrCopyProvider(): array {
		return [
			['move', 'rename', 'preRename', 'postRename'],
			['copy', 'copy', 'preCopy', 'postCopy'],
		];
	}

	/**
	 * @param string $operationMethod
	 * @param string $viewMethod
	 * @param string $preHookName
	 * @param string $postHookName
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('moveOrCopyProvider')]
	public function testMoveCopyHooks($operationMethod, $viewMethod, $preHookName, $postHookName): void {
		/** @var IRootFolder|\PHPUnit\Framework\MockObject\MockObject $root */
		$root = $this->getMockBuilder(Root::class)
			->setConstructorArgs([$this->manager, $this->view, $this->user, $this->userMountCache, $this->logger, $this->userManager, $this->eventDispatcher, $this->cacheFactory, $this->appConfig])
			->onlyMethods(['get'])
			->getMock();

		$this->view->expects($this->any())
			->method($viewMethod)
			->with('/bar/files/foo', '/bar/files/asd')
			->willReturn(true);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 1]));

		/**
		 * @var File|\PHPUnit\Framework\MockObject\MockObject $node
		 */
		$node = $this->createTestNode($root, $this->view, '/bar/files/foo');
		$parentNode = new Folder($root, $this->view, '/bar/files');
		$targetTestNode = $this->createTestNode($root, $this->view, '/bar/files/asd');

		$root->expects($this->any())
			->method('get')
			->willReturnMap([['/bar/files', $parentNode], ['/bar/files/asd', $targetTestNode]]);

		$hooksRun = 0;

		$preListener = function (Node $sourceNode, Node $targetNode) use (&$hooksRun, $node): void {
			$this->assertSame($node, $sourceNode);
			$this->assertInstanceOf($this->getNodeClass(), $sourceNode);
			$this->assertInstanceOf($this->getNonExistingNodeClass(), $targetNode);
			$this->assertEquals('/bar/files/asd', $targetNode->getPath());
			$hooksRun++;
		};

		$postListener = function (Node $sourceNode, Node $targetNode) use (&$hooksRun, $node, $targetTestNode): void {
			$this->assertSame($node, $sourceNode);
			$this->assertNotSame($node, $targetNode);
			$this->assertSame($targetTestNode, $targetNode);
			$this->assertInstanceOf($this->getNodeClass(), $sourceNode);
			$this->assertInstanceOf($this->getNodeClass(), $targetNode);
			$hooksRun++;
		};

		$preWriteListener = function (Node $targetNode) use (&$hooksRun): void {
			$this->assertInstanceOf($this->getNonExistingNodeClass(), $targetNode);
			$this->assertEquals('/bar/files/asd', $targetNode->getPath());
			$hooksRun++;
		};

		$postWriteListener = function (Node $targetNode) use (&$hooksRun, $targetTestNode): void {
			$this->assertSame($targetTestNode, $targetNode);
			$hooksRun++;
		};

		$this->listenToNodeHook($preHookName, $preListener);
		$this->listenToNodeHook('preWrite', $preWriteListener);
		$this->listenToNodeHook($postHookName, $postListener);
		$root->listen('\OC\Files', 'postWrite', $postWriteListener);

		$node->$operationMethod('/bar/files/asd');

		$this->assertEquals(4, $hooksRun);
	}

	public function testMoveNotPermitted(): void {
		$this->expectException(NotPermittedException::class);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_READ]));

		$this->view->expects($this->never())
			->method('rename');

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new Folder($this->root, $this->view, '/bar');

		$this->root->expects($this->once())
			->method('get')
			->with('/bar')
			->willReturn($parentNode);

		$node->move('/bar/asd');
	}

	public static function moveSourcePermissionsProvider(): array {
		return [
			'move needs delete' => ['/other/asd', Constants::PERMISSION_ALL & ~Constants::PERMISSION_DELETE, false, false],
			'move with delete' => ['/other/asd', Constants::PERMISSION_READ | Constants::PERMISSION_DELETE, false, true],
			'move of a movable mount' => ['/other/asd', Constants::PERMISSION_READ, true, true],
			'rename needs update or delete' => ['/bar/asd', Constants::PERMISSION_READ, false, false],
			'rename with update' => ['/bar/asd', Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, false, true],
			'rename with delete' => ['/bar/asd', Constants::PERMISSION_READ | Constants::PERMISSION_DELETE, false, true],
			'rename of a movable mount' => ['/bar/asd', Constants::PERMISSION_READ, true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('moveSourcePermissionsProvider')]
	public function testMoveSourcePermissions(string $target, int $sourcePermissions, bool $sourceIsMovableMount, bool $allowed): void {
		$sourceMount = $sourceIsMovableMount
			? $this->createMockForIntersectionOfInterfaces([IMountPoint::class, IMovableMount::class])
			: $this->createMock(IMountPoint::class);
		$sourceMount->method('getStorage')
			->willReturn($this->getMockStorage());
		$sourceInfo = new FileInfo('', $this->getMockStorage(), $sourceIsMovableMount ? '' : 'foo', ['permissions' => $sourcePermissions, 'fileid' => 1], $sourceMount);
		$parentInfo = $this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 2], 'parent');

		$this->view->method('getFileInfo')
			->willReturnCallback(fn (string $path) => $path === '/bar/foo' ? $sourceInfo : $parentInfo);

		$this->view->expects($allowed ? $this->once() : $this->never())
			->method('rename')
			->with('/bar/foo', $target)
			->willReturn(true);

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new Folder($this->root, $this->view, dirname($target));

		$this->root->method('get')
			->willReturnMap([[dirname($target), $parentNode], [$target, $node]]);

		if (!$allowed) {
			$this->expectException(NotPermittedException::class);
		}
		$node->move($target);
		$this->assertEquals($target, $node->getPath());
	}

	public function testMoveNoParent(): void {
		$this->expectException(NotFoundException::class);

		/**
		 * @var Storage|\PHPUnit\Framework\MockObject\MockObject $storage
		 */
		$storage = $this->createMock('\OC\Files\Storage\Storage');

		$storage->expects($this->never())
			->method('rename');

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');

		$this->root->expects($this->once())
			->method('get')
			->with('/bar')
			->willThrowException(new NotFoundException());

		$node->move('/bar/asd');
	}

	public function testMoveParentIsFile(): void {
		$this->expectException(NotPermittedException::class);

		$this->view->expects($this->never())
			->method('rename');

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new File($this->root, $this->view, '/bar');

		$this->root->expects($this->once())
			->method('get')
			->with('/bar')
			->willReturn($parentNode);

		$node->move('/bar/asd');
	}

	public function testMoveFailed(): void {
		$this->expectException(NotPermittedException::class);

		$this->view->expects($this->any())
			->method('rename')
			->with('/bar/foo', '/bar/asd')
			->willReturn(false);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 1]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new Folder($this->root, $this->view, '/bar');

		$this->root->expects($this->any())
			->method('get')
			->willReturnMap([['/bar', $parentNode], ['/bar/asd', $node]]);

		$node->move('/bar/asd');
	}

	public function testCopyFailed(): void {
		$this->expectException(NotPermittedException::class);

		$this->view->expects($this->any())
			->method('copy')
			->with('/bar/foo', '/bar/asd')
			->willReturn(false);

		$this->view->expects($this->any())
			->method('getFileInfo')
			->willReturn($this->getFileInfo(['permissions' => Constants::PERMISSION_ALL, 'fileid' => 1]));

		$node = $this->createTestNode($this->root, $this->view, '/bar/foo');
		$parentNode = new Folder($this->root, $this->view, '/bar');

		$this->root->expects($this->any())
			->method('get')
			->willReturnMap([['/bar', $parentNode], ['/bar/asd', $node]]);

		$node->copy('/bar/asd');
	}
}
