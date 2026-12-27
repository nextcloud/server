<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Tests\Trash;

use OC\AppFramework\Http\Request;
use OC\Files\Cache\Cache;
use OC\Files\Filesystem;
use OC\Files\Node\HookConnector;
use OC\Files\Storage\Temporary;
use OCA\Files_Trashbin\Events\BeforeNodeRestoredEvent;
use OCA\Files_Trashbin\Events\NodeMovedToTrashEvent;
use OCA\Files_Trashbin\Events\NodeRestoredEvent;
use OCA\Files_Trashbin\Tests\RefreshTrashbinTrait;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\TrashBackend;
use OCA\Files_Trashbin\Trashbin;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\Constants;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\GenericEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Exceptions\AbortedEventException;
use OCP\Files\Cache\ICache;
use OCP\Files\Events\Node\AbstractNodeEvent;
use OCP\Files\Events\Node\AbstractNodesEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeTouchedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use OCP\Share\IShareProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Covers the ITrashBackend contract of the default trash backend end to end,
 * on a real filesystem.
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class TrashBackendTest extends \Test\TestCase {
	use RefreshTrashbinTrait;

	private TrashBackend $backend;
	private IRootFolder $rootFolder;
	private IUser $user;
	/** @var list<string> */
	private array $createdUsers = [];

	protected function setUp(): void {
		parent::setUp();
		$this->refreshTrashbin();

		// files_versions reacts to node events, which are emitted from the legacy view hooks
		\OC_Hook::clear();
		Server::get(HookConnector::class)->viewToNode();

		$this->user = $this->createUser($this->getUniqueId('trash_user_'));
		$this->loginAsUser($this->user->getUID());

		$this->backend = Server::get(TrashBackend::class);
		$this->rootFolder = Server::get(IRootFolder::class);
	}

	protected function tearDown(): void {
		$this->logout();
		foreach ($this->createdUsers as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		\OC_Hook::clear();
		$this->restoreTrashbin();
		parent::tearDown();
	}

	private function createUser(string $uid): IUser {
		$user = Server::get(IUserManager::class)->createUser($uid, $uid);
		$this->createdUsers[] = $uid;
		return $user;
	}

	private function userFolder(?IUser $user = null): Folder {
		return $this->rootFolder->getUserFolder(($user ?? $this->user)->getUID());
	}

	/**
	 * @return array{0: ITrashItem, 1: int} the single root item and the time window start
	 */
	private function deleteAndGetRootItem(string $path): array {
		$before = time();
		$this->userFolder()->get($path)->delete();

		$items = $this->backend->listTrashRoot($this->user);
		$this->assertCount(1, $items);
		return [$items[0], $before];
	}

	private function shareFolderWithNewUser(string $path, int $permissions = Constants::PERMISSION_ALL): IUser {
		$recipient = $this->createUser($this->getUniqueId('trash_recipient_'));
		$shareManager = Server::get(IShareManager::class);
		$share = $shareManager->newShare();
		$share->setNode($this->userFolder()->get($path))
			->setShareType(IShare::TYPE_USER)
			->setSharedBy($this->user->getUID())
			->setSharedWith($recipient->getUID())
			->setPermissions($permissions);
		$share = $shareManager->createShare($share);
		$shareManager->acceptShare($share, $recipient->getUID());
		return $recipient;
	}

	private function findByName(array $items, string $name): ITrashItem {
		foreach ($items as $item) {
			if ($item->getName() === $name) {
				return $item;
			}
		}
		$this->fail('No trash item named ' . $name);
	}

	public function testListTrashRootWithoutTrashbin(): void {
		$this->assertSame([], $this->backend->listTrashRoot($this->user));
	}

	public function testListTrashRootMapsDeletedFile(): void {
		$this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo');

		[$item, $before] = $this->deleteAndGetRootItem('folder/test.txt');

		$deletedTime = $item->getDeletedTime();
		$this->assertGreaterThanOrEqual($before, $deletedTime);
		$this->assertLessThanOrEqual(time(), $deletedTime);
		$this->assertSame('test.txt', $item->getName());
		$this->assertSame('folder/test.txt', $item->getOriginalLocation());
		$this->assertSame('/test.txt.d' . $deletedTime, $item->getTrashPath());
		$this->assertTrue($item->isRootItem());
		$this->assertSame($deletedTime, (int)$item->getMtime());
		$this->assertSame('text/plain', $item->getMimetype());
		$this->assertSame(FileInfo::TYPE_FILE, $item->getType());
		$this->assertSame(3, (int)$item->getSize());
		$this->assertSame($this->user->getUID(), $item->getUser()->getUID());
		$this->assertSame($this->user->getUID(), $item->getDeletedBy()?->getUID());
	}

	public function testListTrashRootFileFromRootFolder(): void {
		$this->userFolder()->newFile('test.txt', 'foo');

		[$item] = $this->deleteAndGetRootItem('test.txt');

		$this->assertSame('test.txt', $item->getOriginalLocation());
	}

	public function testGetTrashRootItem(): void {
		$this->userFolder()->newFile('test.txt', 'foo');
		[$listed] = $this->deleteAndGetRootItem('test.txt');

		$item = $this->backend->getTrashRootItem($this->user, 'test.txt.d' . $listed->getDeletedTime());

		$this->assertNotNull($item);
		$this->assertSame($listed->getTrashPath(), $item->getTrashPath());
		$this->assertSame($listed->getOriginalLocation(), $item->getOriginalLocation());
		$this->assertSame($listed->getDeletedTime(), $item->getDeletedTime());
		$this->assertSame($listed->getId(), $item->getId());
	}

	public function testGetTrashRootItemWithSameNameDeletedTwice(): void {
		$time = time();
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturnCallback(function () use (&$time) {
			return $time;
		});
		$this->overwriteService(ITimeFactory::class, $timeFactory);
		$this->refreshTrashbin();

		$this->userFolder()->newFolder('a')->newFile('test.txt', 'a');
		$this->userFolder()->newFolder('b')->newFile('test.txt', 'b');
		$firstTime = $time;
		$this->userFolder()->get('a/test.txt')->delete();
		$time++;
		$this->userFolder()->get('b/test.txt')->delete();

		$first = $this->backend->getTrashRootItem($this->user, 'test.txt.d' . $firstTime);
		$second = $this->backend->getTrashRootItem($this->user, 'test.txt.d' . $time);

		$this->assertSame('a/test.txt', $first?->getOriginalLocation());
		$this->assertSame($firstTime, $first->getDeletedTime());
		$this->assertSame('b/test.txt', $second?->getOriginalLocation());
		$this->assertSame($time, $second->getDeletedTime());
		$metadata = $this->metadataMapper->findForItem($this->user->getUID(), $first->getId(), 'test.txt', $firstTime);
		$this->assertSame('a', $metadata?->location);
		$this->assertSame($this->user->getUID(), $metadata->deletedBy);
	}

	public function testGetTrashRootItemNotFound(): void {
		$this->userFolder()->newFile('test.txt', 'foo');
		$this->deleteAndGetRootItem('test.txt');

		$this->assertNull($this->backend->getTrashRootItem($this->user, 'missing.txt.d1'));
	}

	public function testListTrashFolderNested(): void {
		$folder = $this->userFolder()->newFolder('folder');
		$folder->newFile('inside.txt', 'bar');
		$folder->newFolder('sub')->newFile('deep.txt', 'baz');

		[$root] = $this->deleteAndGetRootItem('folder');
		$deletedTime = $root->getDeletedTime();

		$this->assertSame(FileInfo::TYPE_FOLDER, $root->getType());
		$this->assertSame('/folder.d' . $deletedTime, $root->getTrashPath());

		$children = $this->backend->listTrashFolder($root);
		$this->assertCount(2, $children);

		$inside = $this->findByName($children, 'inside.txt');
		$this->assertSame('folder/inside.txt', $inside->getOriginalLocation());
		$this->assertSame('/folder.d' . $deletedTime . '/inside.txt', $inside->getTrashPath());
		$this->assertSame($deletedTime, $inside->getDeletedTime());
		$this->assertFalse($inside->isRootItem());
		$this->assertSame($this->user->getUID(), $inside->getDeletedBy()?->getUID());

		$sub = $this->findByName($children, 'sub');
		$grandChildren = $this->backend->listTrashFolder($sub);
		$this->assertCount(1, $grandChildren);
		$deep = $grandChildren[0];
		$this->assertSame('deep.txt', $deep->getName());
		$this->assertSame('folder/sub/deep.txt', $deep->getOriginalLocation());
		$this->assertSame('/folder.d' . $deletedTime . '/sub/deep.txt', $deep->getTrashPath());
		$this->assertSame($deletedTime, $deep->getDeletedTime());
	}

	public function testGetTrashFilesMissingSubdirectoryThrows(): void {
		$this->userFolder()->newFile('test.txt', 'foo');
		$this->deleteAndGetRootItem('test.txt');

		$this->expectException(\Exception::class);
		$this->trashListing->getTrashFiles('/missing.d1', $this->user->getUID());
	}

	public function testRestoreItem(): void {
		$this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('folder/test.txt');

		$this->backend->restoreItem($item);

		$restored = $this->userFolder()->get('folder/test.txt');
		$this->assertInstanceOf(File::class, $restored);
		$this->assertSame('foo', $restored->getContent());
		$this->assertSame([], $this->backend->listTrashRoot($this->user));
		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
	}

	public function testRestoreItemWithMissingOriginalFolder(): void {
		$this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('folder/test.txt');
		$this->userFolder()->get('folder')->delete();

		$this->backend->restoreItem($item);

		$this->assertSame('foo', $this->userFolder()->get('test.txt')->getContent());
	}

	public function testRestoreItemDoesNotOverwriteExisting(): void {
		$this->userFolder()->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('test.txt');
		$this->userFolder()->newFile('test.txt', 'new');

		$this->backend->restoreItem($item);

		$this->assertSame('new', $this->userFolder()->get('test.txt')->getContent());
		$this->assertSame('foo', $this->userFolder()->get('test (restored).txt')->getContent());
	}

	public function testRestoreChildOfTrashedFolderGoesToRoot(): void {
		$this->userFolder()->newFolder('folder')->newFile('inside.txt', 'bar');
		[$root] = $this->deleteAndGetRootItem('folder');
		$inside = $this->findByName($this->backend->listTrashFolder($root), 'inside.txt');

		$this->backend->restoreItem($inside);

		$this->assertSame('bar', $this->userFolder()->get('inside.txt')->getContent());
		$this->assertSame([], $this->backend->listTrashFolder($root));
		$this->assertCount(1, $this->backend->listTrashRoot($this->user));
	}

	public function testRestoreItemRestoresVersions(): void {
		$file = $this->userFolder()->newFile('test.txt', 'v1');
		$file->putContent('v2');
		$versionsFolder = $this->userFolder()->getParent()->get('files_versions');
		$this->assertCount(1, $versionsFolder->getDirectoryListing());

		[$item] = $this->deleteAndGetRootItem('test.txt');
		$this->assertCount(0, $versionsFolder->getDirectoryListing());

		$this->backend->restoreItem($item);

		$versions = $versionsFolder->getDirectoryListing();
		$this->assertCount(1, $versions);
		$this->assertStringStartsWith('test.txt.v', $versions[0]->getName());
		$this->assertCount(0, $this->userFolder()->getParent()->get('files_trashbin/versions')->getDirectoryListing());
	}

	public function testVersionsMoveToAndFromTheTrashWithoutFileEvents(): void {
		$this->userFolder()->newFolder('share')->newFile('test.txt', 'v1')->putContent('v2');
		$recipient = $this->shareFolderWithNewUser('share');
		$this->loginAsUser($recipient->getUID());

		$paths = [];
		$record = function (Event $event) use (&$paths): void {
			$nodes = match (true) {
				$event instanceof AbstractNodesEvent => [$event->getSource(), $event->getTarget()],
				$event instanceof AbstractNodeEvent => [$event->getNode()],
				$event instanceof GenericEvent => is_array($event->getSubject()) ? $event->getSubject() : [$event->getSubject()],
				default => [],
			};
			foreach ($nodes as $node) {
				if ($node instanceof Node && preg_match('#^/[^/]+/files/#', $node->getPath()) !== 1) {
					$paths[] = $node->getPath();
				}
			}
		};
		$eventNames = [
			NodeCopiedEvent::class, NodeCreatedEvent::class, NodeRenamedEvent::class, NodeTouchedEvent::class, NodeWrittenEvent::class,
			'\\OCP\\Files::postCopy', '\\OCP\\Files::postCreate', '\\OCP\\Files::postRename', '\\OCP\\Files::postTouch', '\\OCP\\Files::postWrite',
		];
		$dispatcher = Server::get(IEventDispatcher::class);
		foreach ($eventNames as $eventName) {
			$dispatcher->addListener($eventName, $record);
		}
		try {
			$this->userFolder($recipient)->get('share/test.txt')->delete();
			$this->assertSame([], $paths, 'moving to the trash bin sends no events outside of the files of the users');
			$this->assertCount(1, $this->userFolder()->getParent()->get('files_trashbin/versions')->getDirectoryListing());
			$this->assertCount(1, $this->userFolder($recipient)->getParent()->get('files_trashbin/versions')->getDirectoryListing());

			[$item] = $this->backend->listTrashRoot($recipient);
			$this->backend->restoreItem($item);
		} finally {
			foreach ($eventNames as $eventName) {
				$dispatcher->removeListener($eventName, $record);
			}
		}

		$this->assertCount(1, $this->userFolder()->getParent()->get('files_versions/share')->getDirectoryListing());
		$this->assertSame([], preg_grep('#/(files_versions|files_trashbin/versions)/#', $paths), 'restoring sends no events for the versions');
	}

	public function testRestoreItemRestoresVersionsNextToTheRestoredPath(): void {
		$storage = new Temporary([]);
		$uid = $this->user->getUID();
		foreach (['first', 'second'] as $mountPoint) {
			Filesystem::mount($storage, [], '/' . $uid . '/files/' . $mountPoint);
		}
		$this->userFolder()->get('second')->newFile('test.txt', 'v1')->putContent('v2');
		[$item] = $this->deleteAndGetRootItem('second/test.txt');

		$this->backend->restoreItem($item);

		$userRoot = $this->userFolder()->getParent();
		$this->assertCount(1, $userRoot->get('files_versions/second')->getDirectoryListing());
		$this->assertFalse($userRoot->nodeExists('files_versions/first'));
	}

	public function testRestoreFolderRestoresVersions(): void {
		$file = $this->userFolder()->newFolder('folder')->newFile('test.txt', 'v1');
		$file->putContent('v2');
		[$item] = $this->deleteAndGetRootItem('folder');
		$userRoot = $this->userFolder()->getParent();
		$this->assertFalse($userRoot->nodeExists('files_versions/folder'));

		$this->backend->restoreItem($item);

		$versions = $userRoot->get('files_versions/folder')->getDirectoryListing();
		$this->assertCount(1, $versions);
		$this->assertStringStartsWith('test.txt.v', $versions[0]->getName());
		$this->assertCount(0, $userRoot->get('files_trashbin/versions')->getDirectoryListing());
	}

	public function testRestoreChildOfTrashedFolderRestoresVersions(): void {
		$file = $this->userFolder()->newFolder('folder')->newFile('inside.txt', 'v1');
		$file->putContent('v2');
		[$root] = $this->deleteAndGetRootItem('folder');
		$inside = $this->findByName($this->backend->listTrashFolder($root), 'inside.txt');

		$this->backend->restoreItem($inside);

		$versions = array_values(array_filter(
			$this->userFolder()->getParent()->get('files_versions')->getDirectoryListing(),
			fn ($node) => str_starts_with($node->getName(), 'inside.txt.v'),
		));
		$this->assertCount(1, $versions);
		$trashedVersions = $this->userFolder()->getParent()->get('files_trashbin/versions/' . $root->getTrashPath());
		$this->assertCount(0, $trashedVersions->getDirectoryListing());
	}

	public function testRemoveChildItemRemovesItsVersions(): void {
		$file = $this->userFolder()->newFolder('folder')->newFile('inside.txt', 'v1');
		$file->putContent('v2');
		[$root] = $this->deleteAndGetRootItem('folder');
		$trashedVersions = $this->userFolder()->getParent()->get('files_trashbin/versions/' . $root->getTrashPath());
		$this->assertCount(1, $trashedVersions->getDirectoryListing());
		$inside = $this->findByName($this->backend->listTrashFolder($root), 'inside.txt');

		$this->backend->removeItem($inside);

		$this->assertCount(0, $trashedVersions->getDirectoryListing());
	}

	public function testRestoreItemKeepsModificationTime(): void {
		$this->userFolder()->newFile('test.txt', 'foo')->touch(1000000);
		[$item] = $this->deleteAndGetRootItem('test.txt');

		$this->backend->restoreItem($item);

		$this->assertSame(1000000, $this->userFolder()->get('test.txt')->getMTime());
	}

	public function testRestoreItemDispatchesRestoredEvents(): void {
		$this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('folder/test.txt');
		$uid = $this->user->getUID();

		$events = [];
		$dispatcher = Server::get(IEventDispatcher::class);
		$listener = function (BeforeNodeRestoredEvent|NodeRestoredEvent $event) use (&$events): void {
			$events[] = [$event::class, $event->getSource()->getPath(), $event->getTarget()->getPath(), $this->userFolder()->nodeExists('folder/test.txt')];
		};
		$dispatcher->addListener(BeforeNodeRestoredEvent::class, $listener);
		$dispatcher->addListener(NodeRestoredEvent::class, $listener);
		try {
			$this->backend->restoreItem($item);
		} finally {
			$dispatcher->removeListener(BeforeNodeRestoredEvent::class, $listener);
			$dispatcher->removeListener(NodeRestoredEvent::class, $listener);
		}

		$trashPath = '/' . $uid . '/files_trashbin/files' . $item->getTrashPath();
		$this->assertSame([
			[BeforeNodeRestoredEvent::class, $trashPath, '/' . $uid . '/files/folder/test.txt', false],
			[NodeRestoredEvent::class, $trashPath, '/' . $uid . '/files/folder/test.txt', true],
		], $events);
	}

	public function testMoveToTrashDispatchesMovedToTrashEvent(): void {
		$fileId = $this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo')->getId();
		$uid = $this->user->getUID();

		$events = [];
		$dispatcher = Server::get(IEventDispatcher::class);
		$listener = function (NodeMovedToTrashEvent $event) use (&$events): void {
			$events[] = [$event->getSource()->getPath(), $event->getTarget()->getPath(), $event->getTarget()->getId()];
		};
		$dispatcher->addListener(NodeMovedToTrashEvent::class, $listener);
		try {
			$this->userFolder()->get('folder/test.txt')->delete();
		} finally {
			$dispatcher->removeListener(NodeMovedToTrashEvent::class, $listener);
		}

		[$item] = $this->backend->listTrashRoot($this->user);
		$this->assertSame([
			['/' . $uid . '/files/folder/test.txt', '/' . $uid . '/files_trashbin/files' . $item->getTrashPath(), $fileId],
		], $events);
	}

	public function testRestoreItemAbortedByListener(): void {
		$this->userFolder()->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('test.txt');

		$dispatcher = Server::get(IEventDispatcher::class);
		$listener = fn (BeforeNodeRestoredEvent $event) => $event->abortOperation();
		$dispatcher->addListener(BeforeNodeRestoredEvent::class, $listener);
		try {
			$this->backend->restoreItem($item);
		} finally {
			$dispatcher->removeListener(BeforeNodeRestoredEvent::class, $listener);
		}

		$this->assertFalse($this->userFolder()->nodeExists('test.txt'));
		$this->assertCount(1, $this->backend->listTrashRoot($this->user));
	}

	public function testRestoreItemDispatchesRenameEvents(): void {
		$this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('folder/test.txt');
		$uid = $this->user->getUID();

		$events = [];
		$dispatcher = Server::get(IEventDispatcher::class);
		$listener = function (BeforeNodeRenamedEvent|NodeRenamedEvent $event) use (&$events): void {
			$events[] = [$event::class, $event->getSource()->getPath(), $event->getTarget()->getPath(), $this->userFolder()->nodeExists('folder/test.txt')];
		};
		$dispatcher->addListener(BeforeNodeRenamedEvent::class, $listener);
		$dispatcher->addListener(NodeRenamedEvent::class, $listener);
		try {
			$this->backend->restoreItem($item);
		} finally {
			$dispatcher->removeListener(BeforeNodeRenamedEvent::class, $listener);
			$dispatcher->removeListener(NodeRenamedEvent::class, $listener);
		}

		$trashPath = '/' . $uid . '/files_trashbin/files' . $item->getTrashPath();
		$this->assertSame([
			[BeforeNodeRenamedEvent::class, $trashPath, '/' . $uid . '/files/folder/test.txt', false],
			[NodeRenamedEvent::class, $trashPath, '/' . $uid . '/files/folder/test.txt', true],
		], $events);
	}

	public function testRestoreItemAbortedByRenameListener(): void {
		$this->userFolder()->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('test.txt');

		$dispatcher = Server::get(IEventDispatcher::class);
		$listener = fn (BeforeNodeRenamedEvent $event) => throw new AbortedEventException();
		$dispatcher->addListener(BeforeNodeRenamedEvent::class, $listener);
		try {
			$this->backend->restoreItem($item);
		} finally {
			$dispatcher->removeListener(BeforeNodeRenamedEvent::class, $listener);
		}

		$this->assertFalse($this->userFolder()->nodeExists('test.txt'));
		$this->assertCount(1, $this->backend->listTrashRoot($this->user));
	}

	public function testMoveToTrashWithFailingListener(): void {
		$this->userFolder()->newFile('test.txt', 'foo');

		$dispatcher = Server::get(IEventDispatcher::class);
		$listener = fn (NodeMovedToTrashEvent $event) => throw new \RuntimeException('listener failure');
		$dispatcher->addListener(NodeMovedToTrashEvent::class, $listener);
		try {
			[$item] = $this->deleteAndGetRootItem('test.txt');
		} finally {
			$dispatcher->removeListener(NodeMovedToTrashEvent::class, $listener);
		}

		$this->assertFalse($this->userFolder()->nodeExists('test.txt'));
		$this->assertCount(1, $this->metadataMapper->findAllForUser($this->user->getUID()));

		// the trash bin item must not stay locked
		$this->backend->restoreItem($item);
		$this->assertTrue($this->userFolder()->nodeExists('test.txt'));
	}

	public function testMoveToTrashStoresTheFileIdOfTheTrashedNode(): void {
		// a trash bin cache that copies moved entries, which gives them a new file id
		$trashStorage = new class([]) extends Temporary {
			public function getCache(string $path = '', ?IStorage $storage = null): ICache {
				return $this->cache ??= new class($this) extends Cache {
					public function moveFromCache(ICache $sourceCache, $sourcePath, $targetPath) {
						$this->moveFromCacheFallback($sourceCache, $sourcePath, $targetPath);
					}
				};
			}
		};
		Filesystem::mount($trashStorage, [], '/' . $this->user->getUID() . '/files_trashbin');
		$fileId = $this->userFolder()->newFile('test.txt', 'foo')->getId();

		[$item] = $this->deleteAndGetRootItem('test.txt');

		$this->assertNotSame($fileId, $item->getId());
		$metadata = $this->metadataMapper->findAllForUser($this->user->getUID());
		$this->assertCount(1, $metadata);
		$this->assertSame($item->getId(), $metadata[0]->fileId);
	}

	public function testRemoveItemWithMissingFileRemovesMetadataAndVersions(): void {
		$this->userFolder()->newFile('test.txt', 'v1')->putContent('v2');
		[$item] = $this->deleteAndGetRootItem('test.txt');
		$trashRoot = $this->userFolder()->getParent()->get('files_trashbin');
		$this->assertCount(1, $trashRoot->get('versions')->getDirectoryListing());

		$trashed = $trashRoot->get('files' . $item->getTrashPath());
		$trashed->getStorage()->unlink($trashed->getInternalPath());
		$trashed->getStorage()->getCache()->remove($trashed->getInternalPath());

		$this->backend->removeItem($item);

		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
		$this->assertCount(0, $trashRoot->get('versions')->getDirectoryListing());
	}

	public function testRestoreItemWithMissingFileRemovesMetadataAndVersions(): void {
		$this->userFolder()->newFile('test.txt', 'v1')->putContent('v2');
		[$item] = $this->deleteAndGetRootItem('test.txt');
		$trashRoot = $this->userFolder()->getParent()->get('files_trashbin');
		$this->assertCount(1, $trashRoot->get('versions')->getDirectoryListing());

		$trashed = $trashRoot->get('files' . $item->getTrashPath());
		$trashed->getStorage()->unlink($trashed->getInternalPath());
		$trashed->getStorage()->getCache()->remove($trashed->getInternalPath());

		try {
			$this->backend->restoreItem($item);
			$this->fail('Restoring a missing item must fail');
		} catch (NotFoundException) {
		}

		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
		$this->assertCount(0, $trashRoot->get('versions')->getDirectoryListing());
		$this->assertFalse($this->userFolder()->nodeExists('test.txt'));
	}

	public function testRestoreLivePhotoRestoresBothFiles(): void {
		$jpg = $this->userFolder()->newFile('IMG.jpg', 'jpg');
		$mov = $this->userFolder()->newFile('IMG.mov', 'mov');
		$metadataManager = Server::get(IFilesMetadataManager::class);
		foreach ([[$jpg, $mov], [$mov, $jpg]] as [$file, $peer]) {
			$metadata = $metadataManager->getMetadata($file->getId(), true);
			$metadata->setString('files-live-photo', (string)$peer->getId());
			$metadataManager->saveMetadata($metadata);
		}

		$trashbin = Server::get(Trashbin::class);
		$this->assertTrue($trashbin->moveToTrash($jpg, $this->user->getUID()));
		$this->assertTrue($trashbin->moveToTrash($mov, $this->user->getUID()));
		$items = $this->backend->listTrashRoot($this->user);
		$this->assertEqualsCanonicalizing(['IMG.jpg', 'IMG.mov'], array_map(fn (ITrashItem $item) => $item->getName(), $items));

		$this->backend->restoreItem($this->findByName($items, 'IMG.jpg'));

		$this->assertSame([], $this->backend->listTrashRoot($this->user));
		$this->assertSame('jpg', $this->userFolder()->get('IMG.jpg')->getContent());
		$this->assertSame('mov', $this->userFolder()->get('IMG.mov')->getContent());
	}

	public function testRestoreItemIntoSharedFolder(): void {
		$this->userFolder()->newFolder('share')->newFile('test.txt', 'foo');
		$recipient = $this->shareFolderWithNewUser('share');

		$this->loginAsUser($recipient->getUID());
		$this->userFolder($recipient)->get('share/test.txt')->delete();
		$items = $this->backend->listTrashRoot($recipient);
		$this->assertCount(1, $items);

		$this->backend->restoreItem($items[0]);

		$this->assertSame('foo', $this->userFolder($recipient)->get('share/test.txt')->getContent());
		$this->assertSame('foo', $this->userFolder()->get('share/test.txt')->getContent());
		$this->assertSame([], $this->backend->listTrashRoot($recipient));
	}

	public function testRestoreItemIntoSharedFolderWithoutUpdatePermission(): void {
		$this->userFolder()->newFolder('share')->newFile('test.txt', 'foo')->touch(1000000);
		$recipient = $this->shareFolderWithNewUser('share', Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE);

		$this->loginAsUser($recipient->getUID());
		$this->userFolder($recipient)->get('share/test.txt')->delete();
		$items = $this->backend->listTrashRoot($recipient);
		$this->assertCount(1, $items);

		$this->backend->restoreItem($items[0]);

		$restored = $this->userFolder($recipient)->get('share/test.txt');
		$this->assertSame('foo', $restored->getContent());
		$this->assertSame(1000000, $restored->getMTime());
		$this->assertSame([], $this->backend->listTrashRoot($recipient));
	}

	public function testRemoveRootItemKeepsVersionsOfItemsWithSimilarNames(): void {
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(time());
		$this->overwriteService(ITimeFactory::class, $timeFactory);
		$this->refreshTrashbin();

		foreach (['test.txt', 'TEST.txt', 'test.txt.vtxt'] as $name) {
			$this->userFolder()->newFile($name, 'v1')->putContent('v2');
			$this->userFolder()->get($name)->delete();
		}
		$trashVersions = $this->userFolder()->getParent()->get('files_trashbin/versions');
		$this->assertCount(3, $trashVersions->getDirectoryListing());

		$this->backend->removeItem($this->findByName($this->backend->listTrashRoot($this->user), 'test.txt'));

		$this->assertCount(2, $trashVersions->getDirectoryListing());
	}

	/**
	 * @return array{IRequest, IShareProvider&MockObject}
	 */
	private function mockFederatedShareRequest(): array {
		$request = new Request(['server' => ['PHP_AUTH_USER' => 'share-token']], Server::get(IRequestId::class), Server::get(IConfig::class));
		$this->overwriteService(IRequest::class, $request);
		$provider = $this->createMock(IShareProvider::class);
		$providerFactory = $this->createMock(IProviderFactory::class);
		$providerFactory->method('getProviderForType')
			->with(IShare::TYPE_REMOTE)
			->willReturn($provider);
		$this->overwriteService(IProviderFactory::class, $providerFactory);
		$this->refreshTrashbin();
		return [$request, $provider];
	}

	public function testMoveToTrashByFederatedShareRecipient(): void {
		[, $provider] = $this->mockFederatedShareRequest();
		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn('recipient@remote.example');
		$provider->method('getShareByToken')->with('share-token')->willReturn($share);

		$this->userFolder()->newFile('test.txt', 'foo')->delete();

		[$metadata] = $this->metadataMapper->findAllForUser($this->user->getUID());
		$this->assertSame('recipient@remote.example', $metadata->deletedBy);
	}

	public function testMoveToTrashWithUnknownShareToken(): void {
		[, $provider] = $this->mockFederatedShareRequest();
		$provider->method('getShareByToken')->willThrowException(new ShareNotFound());

		$this->userFolder()->newFile('test.txt', 'foo')->delete();

		[$metadata] = $this->metadataMapper->findAllForUser($this->user->getUID());
		$this->assertSame($this->user->getUID(), $metadata->deletedBy);
	}

	public function testRemoveRootItem(): void {
		$file = $this->userFolder()->newFile('test.txt', 'v1');
		$file->putContent('v2');
		[$item] = $this->deleteAndGetRootItem('test.txt');

		$this->backend->removeItem($item);

		$this->assertSame([], $this->backend->listTrashRoot($this->user));
		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
		$this->assertCount(0, $this->userFolder()->getParent()->get('files_trashbin/versions')->getDirectoryListing());
	}

	public function testRemoveChildItem(): void {
		$folder = $this->userFolder()->newFolder('folder');
		$folder->newFile('inside.txt', 'bar');
		$folder->newFile('other.txt', 'baz');
		[$root] = $this->deleteAndGetRootItem('folder');
		$inside = $this->findByName($this->backend->listTrashFolder($root), 'inside.txt');

		$this->backend->removeItem($inside);

		$children = $this->backend->listTrashFolder($root);
		$this->assertCount(1, $children);
		$this->assertSame('other.txt', $children[0]->getName());
		$this->assertCount(1, $this->metadataMapper->findAllForUser($this->user->getUID()));
	}

	public function testTrashItemMetadataReferencesTheFileId(): void {
		$this->userFolder()->newFile('test.txt', 'foo');
		[$item] = $this->deleteAndGetRootItem('test.txt');

		$metadata = $this->metadataMapper->findAllForUser($this->user->getUID());
		$this->assertCount(1, $metadata);
		$this->assertSame($item->getId(), $metadata[0]->fileId);
	}

	public function testRemoveRootItemWithTruncatedTrashName(): void {
		$name = str_repeat('a', 240) . '.txt';
		$this->userFolder()->newFolder('folder')->newFile($name, 'foo');
		[$item] = $this->deleteAndGetRootItem('folder/' . $name);
		$this->assertSame('folder/' . $name, $item->getOriginalLocation());

		$this->backend->removeItem($item);

		$this->assertSame([], $this->backend->listTrashRoot($this->user));
		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
	}

	public function testRestoreItemWithTruncatedTrashName(): void {
		$name = str_repeat('a', 240) . '.txt';
		$this->userFolder()->newFolder('folder')->newFile($name, 'foo');
		[$item] = $this->deleteAndGetRootItem('folder/' . $name);

		$this->backend->restoreItem($item);

		$this->assertTrue($this->userFolder()->nodeExists('folder/' . $name));
		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
	}

	private function dropFileIdFromMetadata(): void {
		foreach ($this->metadataMapper->findAllForUser($this->user->getUID()) as $metadata) {
			$metadata->fileId = null;
			$this->metadataMapper->update($metadata);
		}
	}

	public function testItemWithoutFileIdInMetadata(): void {
		$this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo');
		$this->userFolder()->get('folder/test.txt')->delete();
		$this->dropFileIdFromMetadata();

		[$item] = $this->backend->listTrashRoot($this->user);
		$this->assertSame('folder/test.txt', $item->getOriginalLocation());
		$this->assertSame('folder/test.txt', $this->backend->getTrashRootItem($this->user, basename($item->getTrashPath()))?->getOriginalLocation());

		$this->backend->removeItem($item);

		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
	}

	public function testRestoreItemWithoutFileIdInMetadata(): void {
		$this->userFolder()->newFolder('folder')->newFile('test.txt', 'foo');
		$this->userFolder()->get('folder/test.txt')->delete();
		$this->dropFileIdFromMetadata();
		[$item] = $this->backend->listTrashRoot($this->user);

		$this->backend->restoreItem($item);

		$this->assertTrue($this->userFolder()->nodeExists('folder/test.txt'));
		$this->assertSame([], $this->metadataMapper->findAllForUser($this->user->getUID()));
	}

	public function testGetTrashNodeById(): void {
		$fileId = $this->userFolder()->newFile('test.txt', 'foo')->getId();
		$this->deleteAndGetRootItem('test.txt');

		$node = $this->backend->getTrashNodeById($this->user, $fileId);

		$this->assertNotNull($node);
		$this->assertSame($fileId, $node->getId());
		$this->assertStringStartsWith('test.txt.d', $node->getName());
	}

	public function testFileLargerThanTrashbinSizeIsDeletedDirectly(): void {
		Server::get(IUserConfig::class)->setValueString($this->user->getUID(), 'files_trashbin', 'trashbin_size', '2');
		$this->userFolder()->newFile('test.txt', 'foo');

		$this->userFolder()->get('test.txt')->delete();

		$this->assertFalse($this->userFolder()->nodeExists('test.txt'));
		$this->assertSame([], $this->backend->listTrashRoot($this->user));
	}

	public function testDeleteByShareRecipientLandsInBothTrashbins(): void {
		$this->userFolder()->newFolder('share')->newFile('test.txt', 'foo');
		$recipient = $this->shareFolderWithNewUser('share');

		$this->loginAsUser($recipient->getUID());
		$this->userFolder($recipient)->get('share/test.txt')->delete();

		$ownerItems = $this->backend->listTrashRoot($this->user);
		$this->assertCount(1, $ownerItems);
		$this->assertSame('share/test.txt', $ownerItems[0]->getOriginalLocation());
		$this->assertSame($recipient->getUID(), $ownerItems[0]->getDeletedBy()?->getUID());

		$recipientItems = $this->backend->listTrashRoot($recipient);
		$this->assertCount(1, $recipientItems);
		$this->assertSame('share/test.txt', $recipientItems[0]->getOriginalLocation());
		$this->assertSame($recipient->getUID(), $recipientItems[0]->getDeletedBy()?->getUID());
		$this->assertSame($ownerItems[0]->getDeletedTime(), $recipientItems[0]->getDeletedTime());
	}

	public function testDeleteOutsideOfTheSetUpFilesystemIsPermanent(): void {
		$other = $this->createUser($this->getUniqueId('trash_other_'));
		$this->userFolder($other)->newFile('test.txt', 'foo');

		$this->userFolder($other)->get('test.txt')->delete();

		$this->assertFalse($this->userFolder($other)->nodeExists('test.txt'));
		$this->assertSame([], $this->backend->listTrashRoot($other));
	}
}
