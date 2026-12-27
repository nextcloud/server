<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OC\Files\FileInfo;
use OC\Files\Filesystem;
use OC\Files\Mount\HomeMountPoint;
use OC\Files\Node\File;
use OC\Files\Node\Folder;
use OC\Files\Node\Node;
use OC\Files\Storage\Wrapper\Quota;
use OC\Files\View;
use OCA\DAV\Connector\Sabre\CachingTree;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\Exception\Forbidden;
use OCA\DAV\Connector\Sabre\Exception\InvalidPath;
use OCA\DAV\Connector\Sabre\Exception\StorageNotAvailable;
use OCA\DAV\Storage\PublicShareWrapper;
use OCA\Files_Sharing\External\Storage;
use OCP\Constants;
use OCP\Files\ForbiddenException;
use OCP\Files\InvalidPathException;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\ISharedMountPoint;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\Lock\ILockingProvider;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Exception\NotFound;
use Test\Traits\UserTrait;

class TestViewDirectory extends View {
	public function __construct(
		private $updatables,
		private $deletables,
		private $canRename = true,
	) {
	}

	public function isUpdatable($path) {
		return $this->updatables[$path];
	}

	public function isCreatable($path) {
		return $this->updatables[$path];
	}

	public function isDeletable($path) {
		return $this->deletables[$path];
	}

	public function rename($source, $target, array $options = []) {
		return $this->canRename;
	}

	public function getRelativePath($path): ?string {
		return $path;
	}
}

class DirectoryTest extends \Test\TestCase {
	use UserTrait;

	private View&MockObject $view;
	private FileInfo&MockObject $info;
	private IStorage&MockObject $storage;

	protected function setUp(): void {
		parent::setUp();

		$this->view = $this->createMock(View::class);
		$this->info = $this->createMock(FileInfo::class);
		$this->storage = $this->createMock(IStorage::class);
		$this->info->method('getStorage')
			->willReturn($this->storage);
		$this->info->method('isReadable')
			->willReturn(true);
		$this->info->method('getType')
			->willReturn(Node::TYPE_FOLDER);
		$this->info->method('getName')
			->willReturn('folder');
		$this->info->method('getPath')
			->willReturn('/admin/files/folder');
		$this->info->method('getPermissions')
			->willReturn(Constants::PERMISSION_READ);
	}

	private function getDir(string $path = '/'): Directory {
		$this->view->expects($this->once())
			->method('getRelativePath')
			->willReturn($path);

		$this->info->expects($this->once())
			->method('getPath')
			->willReturn($path);

		return new Directory($this->view, $this->info);
	}

	public function testDeleteRootFolderFails(): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);

		$this->info->expects($this->any())
			->method('isDeletable')
			->willReturn(true);
		$this->view->expects($this->never())
			->method('rmdir');
		$dir = $this->getDir();
		$dir->delete();
	}

	public function testDeleteForbidden(): void {
		$this->expectException(Forbidden::class);

		// deletion allowed
		$this->info->expects($this->once())
			->method('isDeletable')
			->willReturn(true);

		// but fails
		$this->view->expects($this->once())
			->method('rmdir')
			->with('sub')
			->willThrowException(new ForbiddenException('', true));

		$dir = $this->getDir('sub');
		$dir->delete();
	}

	public function testDeleteFolderWhenAllowed(): void {
		// deletion allowed
		$this->info->expects($this->once())
			->method('isDeletable')
			->willReturn(true);

		// but fails
		$this->view->expects($this->once())
			->method('rmdir')
			->with('sub')
			->willReturn(true);

		$dir = $this->getDir('sub');
		$dir->delete();
	}

	public function testDeleteFolderFailsWhenNotAllowed(): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);

		$this->info->expects($this->once())
			->method('isDeletable')
			->willReturn(false);

		$dir = $this->getDir('sub');
		$dir->delete();
	}

	public function testDeleteFolderThrowsWhenDeletionFailed(): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);

		// deletion allowed
		$this->info->expects($this->once())
			->method('isDeletable')
			->willReturn(true);

		// but fails
		$this->view->expects($this->once())
			->method('rmdir')
			->with('sub')
			->willReturn(false);

		$dir = $this->getDir('sub');
		$dir->delete();
	}

	public function testDeleteFolderThrowsWhenStorageNotAvailable(): void {
		$this->info->method('isDeletable')->willReturn(true);
		$this->view->expects($this->once())
			->method('rmdir')
			->with('sub')
			->willThrowException(new StorageNotAvailableException());

		$this->expectException(StorageNotAvailable::class);
		$this->expectExceptionMessage('Storage is temporarily not available');
		$this->getDir('sub')->delete();
	}

	public function testCreateDirectoryThrowsWhenStorageNotAvailable(): void {
		$this->info->method('isCreatable')->willReturn(true);
		$this->view->expects($this->once())
			->method('mkdir')
			->willThrowException(new StorageNotAvailableException());

		$this->expectException(StorageNotAvailable::class);
		$this->expectExceptionMessage('Storage is temporarily not available');
		$this->getDir('sub')->createDirectory('new');
	}

	#[Group('DB')]
	public function testMoveThrowsWhenStorageNotAvailable(): void {
		$view = new class(['a' => true, 'a/b' => true, 'b' => true, 'b/b' => false], ['a/b' => true]) extends TestViewDirectory {
			public function rename($source, $target, array $options = []) {
				throw new StorageNotAvailableException();
			}
		};
		$sourceNode = new Directory($view, new FileInfo('a/b', null, null, ['type' => FileInfo::TYPE_FOLDER], null));
		$targetNode = $this->getMockBuilder(Directory::class)
			->onlyMethods(['childExists'])
			->setConstructorArgs([$view, new FileInfo('b', null, null, ['type' => FileInfo::TYPE_FOLDER], null)])
			->getMock();
		$targetNode->method('childExists')->willReturn(false);

		$this->expectException(StorageNotAvailable::class);
		$this->expectExceptionMessage('Storage is temporarily not available');
		$targetNode->moveInto('b', 'a/b', $sourceNode);
	}

	/**
	 * A failed or interrupted upload must not leave the exclusive part-file
	 * lock behind. Otherwise every later upload to the same path keeps getting
	 * rejected with "423 Locked" until the lock TTL expires (up to an hour),
	 * createFile() therefore releases the locks in a finally block.
	 */
	public function testCreateFileReleasesPartFileLockOnFailure(): void {
		$name = 'foo.txt';

		$this->view->method('getRelativePath')->willReturnArgument(0);
		$this->view->method('getAbsolutePath')->willReturnArgument(0);
		$this->view->method('isCreatable')->willReturn(true);
		// the target does not exist yet
		$this->view->method('getFileInfo')->willReturn(false);
		// make File::put() fail right after the locks have been acquired
		$this->view->method('resolvePath')->willReturn([null, null]);

		$released = [];
		$this->view->method('unlockFile')
			->willReturnCallback(function (string $path, int $type) use (&$released): bool {
				$released[] = [$path, $type];
				return true;
			});

		$dir = new Directory($this->view, $this->info);
		$partLockPath = $dir->getPath() . '/' . $name . '.upload.part';

		try {
			$dir->createFile($name, 'test data');
			$this->fail('Expected the failing upload to throw');
		} catch (\Sabre\DAV\Exception\ServiceUnavailable) {
			// expected: File::put() cannot resolve the storage
		}

		$this->assertContains(
			[$partLockPath, ILockingProvider::LOCK_EXCLUSIVE],
			$released,
			'The exclusive .upload.part lock must be released after a failed upload',
		);
	}

	public function testGetChildren(): void {
		$info1 = $this->createMock(FileInfo::class);
		$info2 = $this->createMock(FileInfo::class);
		$info1->method('getName')
			->willReturn('first');
		$info1->method('getPath')
			->willReturn('folder/first');
		$info1->method('getEtag')
			->willReturn('abc');
		$info2->method('getName')
			->willReturn('second');
		$info2->method('getPath')
			->willReturn('folder/second');
		$info2->method('getEtag')
			->willReturn('def');

		$this->view->expects($this->once())
			->method('getDirectoryContent')
			->willReturn([$info1, $info2]);

		$this->view->expects($this->any())
			->method('getRelativePath')
			->willReturnCallback(function ($path) {
				return str_replace('/admin/files/', '', $path);
			});

		$this->view->expects($this->any())
			->method('getAbsolutePath')
			->willReturnCallback(function ($path) {
				return Filesystem::normalizePath('/admin/files' . $path);
			});

		$this->overwriteService(View::class, $this->view);

		$dir = new Directory($this->view, $this->info);
		$nodes = $dir->getChildren();

		$this->assertCount(2, $nodes);

		// calling a second time just returns the cached values,
		// does not call getDirectoryContents again
		$dir->getChildren();
	}

	public function testGetChildrenNoPermission(): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);

		$info = $this->createMock(FileInfo::class);
		$info->expects($this->any())
			->method('isReadable')
			->willReturn(false);
		$this->view
			->method('getRelativePath')
			->with(null)
			->willReturn('');

		$dir = new Directory($this->view, $info);
		$dir->getChildren();
	}

	public function testGetChildNoPermission(): void {
		$this->expectException(\Sabre\DAV\Exception\NotFound::class);

		$this->info->expects($this->any())
			->method('isReadable')
			->willReturn(false);
		$this->view
			->method('getRelativePath')
			->with('/admin/files/folder')
			->willReturn('');

		$dir = new Directory($this->view, $this->info);
		$dir->getChild('test');
	}

	public function testGetChildThrowStorageNotAvailableException(): void {
		$this->expectException(StorageNotAvailable::class);
		$this->expectExceptionMessage('Storage is temporarily not available');

		$this->view->expects($this->once())
			->method('getFileInfo')
			->willThrowException(new StorageNotAvailableException());
		$this->view
			->method('getRelativePath')
			->with('/admin/files/folder')
			->willReturn('');

		$dir = new Directory($this->view, $this->info);
		$dir->getChild('.');
	}

	public function testGetChildThrowInvalidPath(): void {
		$this->expectException(InvalidPath::class);

		$this->view->expects($this->once())
			->method('verifyPath')
			->willThrowException(new InvalidPathException());
		$this->view->expects($this->never())
			->method('getFileInfo');
		$this->view
			->method('getRelativePath')
			->with('/admin/files/folder')
			->willReturn('');

		$dir = new Directory($this->view, $this->info);
		$dir->getChild('.');
	}

	public static function ancestorProvider(): array {
		return [
			'virtual conversation folder' => [true],
			'hidden team folder' => [false, 'team'],
			'orphan inside a share' => [false, 'inside'],
			'missing parent of a user share' => [false, 'user'],
			'parent on another storage' => [false, 'external'],
			'existing but hidden home folder' => [false, 'exists'],
			'unreadable attachment' => [false, 'leaf'],
			'non-share storage' => [false, 'storage'],
			'room share without read access' => [false, 'share'],
			'unreadable mount root' => [false, 'mount'],
			'unreadable higher ancestor' => [false, 'ancestor'],
			'second missing ancestor' => [false, 'missing'],
		];
	}

	#[DataProvider('ancestorProvider')]
	public function testGetNodeForPathWithMissingAncestor(bool $allowed, string $case = 'room'): void {
		$root = $this->createStub(Folder::class);
		$root->method('getPath')->willReturn('/user/files');
		$root->method('getStorage')->willReturn($this->storage);
		$root->method('isReadable')->willReturn(true);
		$path = 'Talk/conversation/sender/attachment';
		$target = $this->createStub(File::class);
		$root->method('get')->willReturn($target);
		$target->method('getPath')->willReturn('/user/files/' . $path);
		$target->method('getMimeType')->willReturn('text/plain');
		$target->method('isReadable')->willReturn($case !== 'leaf');

		$mount = $case === 'team'
			? $this->createStub(IMountPoint::class)
			: $this->createStubForIntersectionOfInterfaces([IMountPoint::class, ISharedMountPoint::class]);
		$mount->method('getMountPoint')->willReturn($case === 'inside' ? '/user/files/Talk/' : '/user/files/Talk/conversation/sender/');
		$target->method('getMountPoint')->willReturn($mount);
		$storage = $this->createStub(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturn($case !== 'storage');
		$share = $this->createStub(IShare::class);
		$share->method('getShareType')->willReturn($case === 'user' ? IShare::TYPE_USER : IShare::TYPE_ROOM);
		$share->method('getPermissions')->willReturn($case === 'share' ? 0 : Constants::PERMISSION_READ);
		$storage->method('getShare')->willReturn($share);
		$target->method('getStorage')->willReturn($storage);

		$this->view->method('getRelativePath')->willReturnCallback(static fn (string $p) => substr($p, strlen('/user/files')));
		$this->view->method('getAbsolutePath')->willReturnCallback(static fn (string $p) => '/user/files' . $p);
		$this->view->method('getMount')->willReturn($this->createStub($case === 'external' ? IMountPoint::class : HomeMountPoint::class));
		$this->view->method('file_exists')->willReturn($case === 'exists');
		$sender = $this->createStub(Folder::class);
		$sender->method('isReadable')->willReturn($case !== 'mount');
		$talk = $this->createStub(Folder::class);
		$talk->method('isReadable')->willReturn($case !== 'ancestor');
		$this->view->method('getFileInfo')->willReturnMap([
			['/Talk/conversation/sender', false, $sender],
			['/Talk/conversation', false, false],
			['/Talk', false, $case === 'missing' ? false : $talk],
		]);

		$tree = new CachingTree(new Directory($this->view, $root));
		$directory = new Directory($this->view, $root, $tree);
		if ($allowed) {
			$node = $directory->getNodeForPath($path);
			$this->assertSame($target, $node->getNode());
			$this->assertSame($node, $tree->getNodeForPath($path));
			return;
		}

		try {
			$directory->getNodeForPath($path);
			$this->fail('The inaccessible path resolved');
		} catch (NotFound) {
			$this->expectException(NotFound::class);
			$tree->getNodeForPath($path);
		}
	}

	public function testGetNodeForPathInFileDrop(): void {
		$share = $this->createStub(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);
		$storage = $this->createStub(PublicShareWrapper::class);
		$storage->method('instanceOfStorage')->willReturn(true);
		$storage->method('getShare')->willReturn($share);
		$root = $this->createStub(Folder::class);
		$root->method('getPath')->willReturn('/');
		$root->method('getStorage')->willReturn($storage);
		$root->method('isReadable')->willReturn(false);
		$folder = $this->createStub(Folder::class);
		$folder->method('getPath')->willReturn('/nickname/subfolder');
		$folder->method('getMimeType')->willReturn(FileInfo::MIMETYPE_FOLDER);
		$file = $this->createStub(File::class);
		$file->method('getMimeType')->willReturn('text/plain');
		$root->method('get')->willReturnMap([
			['nickname/subfolder', $folder],
			['nickname/file', $file],
		]);
		$this->view->method('getRelativePath')->willReturnArgument(0);

		$directory = new Directory($this->view, $root);
		$this->assertSame($folder, $directory->getNodeForPath('nickname/subfolder')->getNode());
		$this->expectException(NotFound::class);
		$directory->getNodeForPath('nickname/file');
	}

	public function testGetNodeForPath(): void {
		$directoryNode = $this->createMock(Folder::class);
		$pathNode = $this->createMock(Folder::class);
		$pathParentNode = $this->createMock(Folder::class);
		$storage = $this->createMock(IStorage::class);

		$directoryNode->expects($this->once())
			->method('getStorage')
			->willReturn($storage);
		$storage->expects($this->once())
			->method('instanceOfStorage')
			->willReturn(false);

		$directoryNode->expects($this->once())
			->method('isReadable')
			->willReturn(true);
		$directoryNode->expects($this->once())
			->method('getPath')
			->willReturn('/admin/files/');
		$directoryNode->expects($this->once())
			->method('get')
			->willReturn($pathNode);

		$pathNode->expects($this->once())
			->method('getPath')
			->willReturn('/admin/files/my/deep/folder/');
		$pathNode->expects($this->once())
			->method('getMimetype')
			->willReturn(FileInfo::MIMETYPE_FOLDER);

		$this->view->method('getRelativePath')
			->willReturnCallback(function ($path) {
				return str_replace('/admin/files/', '', $path);
			});

		$this->view->expects($this->exactly(2))
			->method('getFileInfo')
			->willReturn($pathParentNode);

		$pathParentNode->expects($this->exactly(2))
			->method('isReadable')
			->willReturn(true);

		$dir = new Directory($this->view, $directoryNode);
		$dir->getNodeForPath('/my/deep/folder/');
	}

	public function testGetNodeForPathFailsWithNoReadPermissionsForParent(): void {
		$directoryNode = $this->createMock(Folder::class);
		$pathNode = $this->createMock(Folder::class);
		$pathParentNode = $this->createMock(Folder::class);
		$storage = $this->createMock(IStorage::class);

		$directoryNode->expects($this->once())
			->method('getStorage')
			->willReturn($storage);
		$storage->expects($this->once())
			->method('instanceOfStorage')
			->willReturn(false);

		$directoryNode->expects($this->once())
			->method('isReadable')
			->willReturn(true);
		$directoryNode->expects($this->once())
			->method('getPath')
			->willReturn('/admin/files/');
		$directoryNode->expects($this->once())
			->method('get')
			->willReturn($pathNode);

		$pathNode->expects($this->once())
			->method('getPath')
			->willReturn('/admin/files/my/deep/folder/');
		$pathNode->expects($this->once())
			->method('getMimetype')
			->willReturn(FileInfo::MIMETYPE_FOLDER);

		$this->view->method('getRelativePath')
			->willReturnCallback(function ($path) {
				return str_replace('/admin/files/', '', $path);
			});

		$this->view->expects($this->exactly(2))
			->method('getFileInfo')
			->willReturn($pathParentNode);

		$pathParentNode->expects($this->exactly(2))
			->method('isReadable')
			->willReturnOnConsecutiveCalls(true, false);

		$this->expectException(NotFound::class);

		$dir = new Directory($this->view, $directoryNode);
		$dir->getNodeForPath('/my/deep/folder/');
	}

	public function testGetNodeForPathFailsWithNoReadPermissionsForPath(): void {
		$this->view
			->method('getRelativePath')
			->with('/admin/files/')
			->willReturn('');

		$directoryNode = $this->createMock(Folder::class);
		$pathNode = $this->createMock(Folder::class);
		$storage = $this->createMock(IStorage::class);

		$directoryNode->expects($this->once())
			->method('getStorage')
			->willReturn($storage);
		$storage->expects($this->once())
			->method('instanceOfStorage')
			->willReturn(false);

		$invokedCount = $this->exactly(2);
		$directoryNode->expects($invokedCount)
			->method('isReadable')
			->willReturnCallback(function () use ($invokedCount) {
				return match ($invokedCount->numberOfInvocations()) {
					1 => true,
					2 => false,
				};
			});
		$directoryNode
			->method('getPath')
			->willReturn('/admin/files/');
		$directoryNode->expects($this->once())
			->method('get')
			->willReturn($pathNode);

		$this->expectException(\Sabre\DAV\Exception\NotFound::class);

		$dir = new Directory($this->view, $directoryNode);
		$dir->getNodeForPath('/my/deep/folder/');
	}

	#[Group('DB')]
	public function testGetQuotaInfoUnlimited(): void {
		$this->createUser('user', 'password');
		self::loginAsUser('user');
		$mountPoint = $this->createMock(IMountPoint::class);
		$storage = $this->createMock(Quota::class);
		$mountPoint->method('getStorage')
			->willReturn($storage);

		$storage->expects($this->any())
			->method('instanceOfStorage')
			->willReturnMap([
				['\OCA\Files_Sharing\SharedStorage', false],
				['\OC\Files\Storage\Wrapper\Quota', false],
				[Storage::class, false],
			]);

		$storage->expects($this->once())
			->method('getOwner')
			->willReturn('user');

		$storage->expects($this->never())
			->method('getQuota');

		$storage->expects($this->once())
			->method('free_space')
			->willReturn(800);

		$this->info->expects($this->any())
			->method('getPath')
			->willReturn('/admin/files/foo');

		$this->info->expects($this->once())
			->method('getSize')
			->willReturn(200);

		$this->info->expects($this->once())
			->method('getMountPoint')
			->willReturn($mountPoint);

		$this->view->expects($this->any())
			->method('getRelativePath')
			->willReturn('/foo');

		$this->info->expects($this->once())
			->method('getInternalPath')
			->willReturn('/foo');

		$mountPoint->method('getMountPoint')
			->willReturn('/user/files/mymountpoint');

		$dir = new Directory($this->view, $this->info);
		$this->assertEquals([200, -3], $dir->getQuotaInfo()); //200 used, unlimited
	}

	#[Group('DB')]
	public function testGetQuotaInfoSpecific(): void {
		$this->createUser('user', 'password');
		self::loginAsUser('user');
		$mountPoint = $this->createMock(IMountPoint::class);
		$storage = $this->createMock(Quota::class);
		$mountPoint->method('getStorage')
			->willReturn($storage);

		$storage->expects($this->any())
			->method('instanceOfStorage')
			->willReturnMap([
				['\OCA\Files_Sharing\SharedStorage', false],
				['\OC\Files\Storage\Wrapper\Quota', true],
				[Storage::class, false],
			]);

		$storage->expects($this->once())
			->method('getOwner')
			->willReturn('user');

		$storage->expects($this->once())
			->method('getQuota')
			->willReturn(1000);

		$storage->expects($this->once())
			->method('free_space')
			->willReturn(800);

		$storage->expects($this->once())
			->method('getSize')
			->willReturn(200);

		$this->info->expects($this->once())
			->method('getMountPoint')
			->willReturn($mountPoint);

		$this->info->expects($this->once())
			->method('getInternalPath')
			->willReturn('/foo');

		$mountPoint->method('getMountPoint')
			->willReturn('/user/files/mymountpoint');

		$this->view->expects($this->any())
			->method('getRelativePath')
			->willReturn('/foo');

		$dir = new Directory($this->view, $this->info);
		$this->assertEquals([200, 800], $dir->getQuotaInfo()); //200 used, 800 free
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'moveFailedProvider')]
	public function testMoveFailed(string $source, string $destination, array $updatables, array $deletables): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);

		$this->moveTest($source, $destination, $updatables, $deletables);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'moveSuccessProvider')]
	public function testMoveSuccess(string $source, string $destination, array $updatables, array $deletables): void {
		$this->moveTest($source, $destination, $updatables, $deletables);
		$this->addToAssertionCount(1);
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'moveFailedInvalidCharsProvider')]
	public function testMoveFailedInvalidChars(string $source, string $destination, array $updatables, array $deletables): void {
		$this->expectException(InvalidPath::class);

		$this->moveTest($source, $destination, $updatables, $deletables);
	}

	public static function moveFailedInvalidCharsProvider(): array {
		return [
			['a/valid', "a/i\nvalid", ['a' => true, 'a/valid' => true, 'a/c*' => false], []],
		];
	}

	public static function moveFailedProvider(): array {
		return [
			['a/b', 'a/c', ['a' => false, 'a/b' => false, 'a/c' => false], []],
			['a/b', 'b/b', ['a' => false, 'a/b' => false, 'b' => false, 'b/b' => false], []],
			['a/b', 'b/b', ['a' => false, 'a/b' => true, 'b' => false, 'b/b' => false], []],
			['a/b', 'b/b', ['a' => true, 'a/b' => true, 'b' => false, 'b/b' => false], []],
			['a/b', 'b/b', ['a' => true, 'a/b' => true, 'b' => true, 'b/b' => false], ['a/b' => false]],
			['a/b', 'a/c', ['a' => false, 'a/b' => true, 'a/c' => false], []],
		];
	}

	public static function moveSuccessProvider(): array {
		return [
			['a/b', 'b/b', ['a' => true, 'a/b' => true, 'b' => true, 'b/b' => false], ['a/b' => true]],
			// older files with special chars can still be renamed to valid names
			['a/b*', 'b/b', ['a' => true, 'a/b*' => true, 'b' => true, 'b/b' => false], ['a/b*' => true]],
		];
	}

	private function moveTest(string $source, string $destination, array $updatables, array $deletables): void {
		$view = new TestViewDirectory($updatables, $deletables);

		$sourceInfo = new FileInfo($source, null, null, [
			'type' => FileInfo::TYPE_FOLDER,
		], null);
		$targetInfo = new FileInfo(dirname($destination), null, null, [
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$sourceNode = new Directory($view, $sourceInfo);
		$targetNode = $this->getMockBuilder(Directory::class)
			->onlyMethods(['childExists'])
			->setConstructorArgs([$view, $targetInfo])
			->getMock();
		$targetNode->expects($this->any())->method('childExists')
			->with(basename($destination))
			->willReturn(false);
		$this->assertTrue($targetNode->moveInto(basename($destination), $source, $sourceNode));
	}

	public function testFailingMove(): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);
		$this->expectExceptionMessage('Could not copy directory b, target exists');

		$source = 'a/b';
		$destination = 'c/b';
		$updatables = ['a' => true, 'a/b' => true, 'b' => true, 'c/b' => false];
		$deletables = ['a/b' => true];

		$view = new TestViewDirectory($updatables, $deletables);

		$sourceInfo = new FileInfo($source, null, null, ['type' => FileInfo::TYPE_FOLDER], null);
		$targetInfo = new FileInfo(dirname($destination), null, null, ['type' => FileInfo::TYPE_FOLDER], null);

		$sourceNode = new Directory($view, $sourceInfo);
		$targetNode = $this->getMockBuilder(Directory::class)
			->onlyMethods(['childExists'])
			->setConstructorArgs([$view, $targetInfo])
			->getMock();
		$targetNode->expects($this->once())->method('childExists')
			->with(basename($destination))
			->willReturn(true);

		$targetNode->moveInto(basename($destination), $source, $sourceNode);
	}
}
