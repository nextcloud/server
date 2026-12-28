<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use OC\AllConfig;
use OC\AppFramework\Bootstrap\BootContext;
use OC\AppFramework\DependencyInjection\DIContainer;
use OC\Files\Cache\Watcher;
use OC\Files\Filesystem;
use OC\Files\Storage\Local;
use OC\Files\View;
use OC\SystemConfig;
use OC\User\Database;
use OCA\Files_Sharing\AppInfo\Application;
use OCA\Files_Trashbin\AppInfo\Application as TrashbinApplication;
use OCA\Files_Trashbin\Expiration;
use OCA\Files_Trashbin\Storage;
use OCA\Files_Trashbin\Trash\TrashListing;
use OCA\Files_Trashbin\Trashbin;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Node;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class TrashbinTest extends \Test\TestCase {
	use \OCA\Files_Trashbin\Tests\RefreshTrashbinTrait;

	public const TEST_TRASHBIN_USER1 = 'test-trashbin-user1';
	public const TEST_TRASHBIN_USER2 = 'test-trashbin-user2';

	private $trashRoot1;
	private $trashRoot2;

	private static $rememberRetentionObligation;
	private static bool $trashBinStatus;
	private View $rootView;
	private IRootFolder $rootFolder;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		$appManager = Server::get(IAppManager::class);
		self::$trashBinStatus = $appManager->isEnabledForUser('files_trashbin');

		// reset backend
		Server::get(IUserManager::class)->clearBackends();
		Server::get(IUserManager::class)->registerBackend(new Database());

		// clear share hooks
		\OC_Hook::clear('OCP\\Share');
		\OC::registerShareHooks(Server::get(SystemConfig::class));

		// init files sharing
		new Application();

		//disable encryption
		Server::get(IAppManager::class)->disableApp('encryption');

		$config = Server::get(IConfig::class);
		//configure trashbin
		self::$rememberRetentionObligation = (string)$config->getSystemValue('trashbin_retention_obligation', Expiration::DEFAULT_RETENTION_OBLIGATION);
		/** @var Expiration $expiration */
		$expiration = Server::get(Expiration::class);
		$expiration->setRetentionObligation('auto, 2');

		// register trashbin hooks
		$trashbinApp = new TrashbinApplication();
		$trashbinApp->boot(new BootContext(\OC::$server, new DIContainer('', [], \OC::$server)));

		// create test user
		self::loginHelper(self::TEST_TRASHBIN_USER2, true);
		self::loginHelper(self::TEST_TRASHBIN_USER1, true);
	}

	public static function tearDownAfterClass(): void {
		// cleanup test user
		$user = Server::get(IUserManager::class)->get(self::TEST_TRASHBIN_USER1);
		if ($user !== null) {
			$user->delete();
		}

		/** @var Expiration $expiration */
		$expiration = Server::get(Expiration::class);
		$expiration->setRetentionObligation(self::$rememberRetentionObligation);

		\OC_Hook::clear();

		Filesystem::getLoader()->removeStorageWrapper(Storage::class);

		if (self::$trashBinStatus) {
			Server::get(IAppManager::class)->enableApp('files_trashbin');
		}

		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		$this->refreshTrashbin();
		$this->rootFolder = Server::get(IRootFolder::class);

		Server::get(IAppManager::class)->enableApp('files_trashbin');
		$config = Server::get(IConfig::class);
		$mockConfig = $this->getMockBuilder(AllConfig::class)
			->onlyMethods(['getSystemValue'])
			->setConstructorArgs([Server::get(SystemConfig::class)])
			->getMock();
		$mockConfig->expects($this->any())
			->method('getSystemValue')
			->willReturnCallback(static function ($key, $default) use ($config) {
				if ($key === 'filesystem_check_changes') {
					return Watcher::CHECK_ONCE;
				} else {
					return $config->getSystemValue($key, $default);
				}
			});
		$this->overwriteService(AllConfig::class, $mockConfig);

		$this->trashRoot1 = '/' . self::TEST_TRASHBIN_USER1 . '/files_trashbin';
		$this->trashRoot2 = '/' . self::TEST_TRASHBIN_USER2 . '/files_trashbin';
		$this->rootView = new View();
		self::loginHelper(self::TEST_TRASHBIN_USER1);
	}

	protected function tearDown(): void {
		$this->restoreService(AllConfig::class);
		// disable trashbin to be able to properly clean up
		Server::get(IAppManager::class)->disableApp('files_trashbin');

		$this->rootView->deleteAll('/' . self::TEST_TRASHBIN_USER1 . '/files');
		$this->rootView->deleteAll('/' . self::TEST_TRASHBIN_USER2 . '/files');
		$this->rootView->deleteAll($this->trashRoot1);
		$this->rootView->deleteAll($this->trashRoot2);

		// clear trash table
		$connection = Server::get(IDBConnection::class);
		$connection->getQueryBuilder()->delete('files_trash')->executeStatement();

		$this->restoreTrashbin();
		parent::tearDown();
	}

	/**
	 * test expiration of files older then the max storage time defined for the trash
	 */
	public function testExpireOldFiles(): void {

		/** @var ITimeFactory $time */
		$time = Server::get(ITimeFactory::class);
		$currentTime = $time->getTime();
		$expireAt = $currentTime - 2 * 24 * 60 * 60;
		$expiredDate = $currentTime - 3 * 24 * 60 * 60;

		// create some files
		Filesystem::file_put_contents('file1.txt', 'file1');
		Filesystem::file_put_contents('file2.txt', 'file2');
		Filesystem::file_put_contents('file3.txt', 'file3');

		// delete them so that they end up in the trash bin
		Filesystem::unlink('file1.txt');
		Filesystem::unlink('file2.txt');
		Filesystem::unlink('file3.txt');

		//make sure that files are in the trash bin
		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertSame(3, count($filesInTrash));

		// every second file will get a date in the past so that it will get expired
		$manipulatedList = $this->manipulateDeleteTime($filesInTrash, $this->trashRoot1, $expiredDate);

		[$sizeOfDeletedFiles, $count] = $this->trashbin->deleteExpiredFiles($manipulatedList, self::TEST_TRASHBIN_USER1);

		$this->assertSame(10, $sizeOfDeletedFiles);
		$this->assertSame(2, $count);

		// only file2.txt should be left
		$remainingFiles = array_slice($manipulatedList, $count);
		$this->assertCount(1, $remainingFiles);
		$remainingFile = reset($remainingFiles);
		// TODO: failing test
		#$this->assertSame('file2.txt', $remainingFile['name']);

		// check that file1.txt and file3.txt was really deleted
		$newTrashContent = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $newTrashContent);
		$element = reset($newTrashContent);
		// TODO: failing test
		#$this->assertSame('file2.txt', $element['name']);
	}

	/**
	 * test expiration of files older then the max storage time defined for the trash
	 * in this test we delete a shared file and check if both trash bins, the one from
	 * the owner of the file and the one from the user who deleted the file get expired
	 * correctly
	 */
	public function testExpireOldFilesShared(): void {
		$currentTime = time();
		$folder = 'trashTest-' . $currentTime . '/';
		$expiredDate = $currentTime - 3 * 24 * 60 * 60;

		// create some files
		Filesystem::mkdir($folder);
		Filesystem::file_put_contents($folder . 'user1-1.txt', 'file1');
		Filesystem::file_put_contents($folder . 'user1-2.txt', 'file2');
		Filesystem::file_put_contents($folder . 'user1-3.txt', 'file3');
		Filesystem::file_put_contents($folder . 'user1-4.txt', 'file4');

		//share user1-4.txt with user2
		$node = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1)->get($folder);
		$share = Server::get(\OCP\Share\IManager::class)->newShare();
		$share->setShareType(IShare::TYPE_USER)
			->setNode($node)
			->setSharedBy(self::TEST_TRASHBIN_USER1)
			->setSharedWith(self::TEST_TRASHBIN_USER2)
			->setPermissions(Constants::PERMISSION_ALL);
		$share = Server::get(\OCP\Share\IManager::class)->createShare($share);
		Server::get(\OCP\Share\IManager::class)->acceptShare($share, self::TEST_TRASHBIN_USER2);

		// delete them so that they end up in the trash bin
		Filesystem::unlink($folder . 'user1-1.txt');
		Filesystem::unlink($folder . 'user1-2.txt');
		Filesystem::unlink($folder . 'user1-3.txt');

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);

		$this->assertSame(3, count($filesInTrash));

		// every second file will get a date in the past so that it will get expired
		$this->manipulateDeleteTime($filesInTrash, $this->trashRoot1, $expiredDate);

		// login as user2
		self::loginHelper(self::TEST_TRASHBIN_USER2);

		$this->assertTrue(Filesystem::file_exists($folder . 'user1-4.txt'));

		// create some files
		Filesystem::file_put_contents('user2-1.txt', 'file1');
		Filesystem::file_put_contents('user2-2.txt', 'file2');

		// delete them so that they end up in the trash bin
		Filesystem::unlink('user2-1.txt');
		Filesystem::unlink('user2-2.txt');

		$filesInTrashUser2 = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER2);
		$this->assertSame(2, count($filesInTrashUser2));

		// every second file will get a date in the past so that it will get expired
		$this->manipulateDeleteTime($filesInTrashUser2, $this->trashRoot2, $expiredDate);

		Filesystem::unlink($folder . 'user1-4.txt');

		$this->runCommands();

		$filesInTrashUser2AfterDelete = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER2);

		// user2-1.txt should have been expired
		$this->verifyArray($filesInTrashUser2AfterDelete, ['user2-2.txt', 'user1-4.txt']);

		self::loginHelper(self::TEST_TRASHBIN_USER1);

		// user1-1.txt and user1-3.txt should have been expired
		$filesInTrashUser1AfterDelete = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);

		$this->verifyArray($filesInTrashUser1AfterDelete, ['user1-2.txt', 'user1-4.txt']);
	}

	private function trashNode(FileInfo $fileInfo): Node {
		return $this->rootFolder->get(dirname($fileInfo->getPath()) . '/' . Trashbin::getTrashFilename($fileInfo->getName(), $fileInfo->getMtime()));
	}

	/**
	 * verify that the array contains the expected results
	 *
	 * @param FileInfo[] $result
	 * @param string[] $expected
	 */
	private function verifyArray(array $result, array $expected): void {
		$this->assertCount(count($expected), $result);
		foreach ($expected as $expectedFile) {
			$found = false;
			foreach ($result as $fileInTrash) {
				if ($expectedFile === $fileInTrash['name']) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				// if we didn't found the expected file, something went wrong
				$this->assertTrue(false, "can't find expected file '" . $expectedFile . "' in trash bin");
			}
		}
	}

	/**
	 * @param FileInfo[] $files
	 */
	private function manipulateDeleteTime(array $files, string $trashRoot, int $expireDate): array {
		// Keep the choice of files to expire independent of listing order.
		usort($files, static fn (FileInfo $a, FileInfo $b): int => strcmp($a->getName(), $b->getName()));
		$counter = 0;
		foreach ($files as &$file) {
			// modify every second file
			$counter = ($counter + 1) % 2;
			if ($counter === 1) {
				$source = $trashRoot . '/files/' . $file['name'] . '.d' . $file['mtime'];
				$target = Filesystem::normalizePath($trashRoot . '/files/' . $file['name'] . '.d' . $expireDate);
				$this->rootView->rename($source, $target);
				$file['mtime'] = $expireDate;
			}
		}
		return $this->trashListing->sortOldestFirst($files);
	}

	/**
	 * test expiration of old files in the trash bin until the max size
	 * of the trash bin is met again
	 */
	public function testDeleteOldestFilesUntilTrashSizeLimitIsMet(): void {

		// create some files
		Filesystem::file_put_contents('file1.txt', 'file1');
		Filesystem::file_put_contents('file2.txt', 'file2');
		Filesystem::file_put_contents('file3.txt', 'file3');

		// delete them so that they end up in the trash bin
		Filesystem::unlink('file3.txt');
		sleep(1); // make sure that every file has a unique mtime
		Filesystem::unlink('file2.txt');
		sleep(1); // make sure that every file has a unique mtime
		Filesystem::unlink('file1.txt');

		//make sure that files are in the trash bin
		$filesInTrash = $this->trashListing->sortOldestFirst(
			$this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1),
		);
		$this->assertSame(3, count($filesInTrash));

		$sizeOfDeletedFiles = self::invokePrivate($this->trashbin, 'deleteFiles', [$filesInTrash, self::TEST_TRASHBIN_USER1, -8]);

		// the two oldest files (file3.txt and file2.txt) should be deleted
		$this->assertSame(10, $sizeOfDeletedFiles);

		$newTrashContent = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertSame(1, count($newTrashContent));
		$element = reset($newTrashContent);
		$this->assertSame('file1.txt', $element['name']);
	}

	public function testExpireSortsTrashBeforeApplyingRetention(): void {
		Filesystem::file_put_contents('a-old.txt', 'old');
		Filesystem::file_put_contents('z-new.txt', 'new');
		Filesystem::unlink('a-old.txt');
		Filesystem::unlink('z-new.txt');

		$files = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(2, $files);

		// The helper sorts by name and ages every other entry.
		$this->manipulateDeleteTime($files, $this->trashRoot1, time() - 3 * 86400);

		$filesByName = [];
		foreach ($this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1) as $file) {
			$filesByName[$file->getName()] = $file;
		}
		$this->assertArrayHasKey('a-old.txt', $filesByName);
		$this->assertArrayHasKey('z-new.txt', $filesByName);
		$this->assertGreaterThan(
			$filesByName['a-old.txt']->getMTime(),
			$filesByName['z-new.txt']->getMTime(),
		);

		$listing = $this->getMockBuilder(TrashListing::class)
			->disableOriginalConstructor()
			->onlyMethods(['getTrashFiles'])
			->getMock();
		$listing->expects($this->once())
			->method('getTrashFiles')
			->with('/', self::TEST_TRASHBIN_USER1)
			->willReturn([$filesByName['z-new.txt'], $filesByName['a-old.txt']]);

		$this->overwriteService(TrashListing::class, $listing);
		try {
			$container = \OC::$server->getAppContainerForService(Trashbin::class);
			$trashbin = $container->resolve(Trashbin::class);
			$user = Server::get(IUserManager::class)->get(self::TEST_TRASHBIN_USER1);
			$trashRoot = $this->rootFolder->get($this->trashRoot1);

			$trashbin->expire($trashRoot, $user);
		} finally {
			$this->restoreService(TrashListing::class);
		}

		$remaining = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $remaining);
		$this->assertSame('z-new.txt', $remaining[0]->getName());
	}

	/**
	 * Test restoring a file
	 */
	public function testRestoreFileInRoot(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$file = $userFolder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('file1.txt'));

		$file->delete();

		$this->assertFalse($userFolder->nodeExists('file1.txt'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFile = $filesInTrash[0];

		$this->assertTrue(
			$this->trashbin->restore(
				$this->trashNode($trashedFile),
				$trashedFile->getMtime(),
			)
		);

		/** @var File $file */
		$file = $userFolder->get('file1.txt');
		$this->assertEquals('foo', $file->getContent());
	}

	/**
	 * Test restoring a file in subfolder
	 */
	public function testRestoreFileInSubfolder(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$folder = $userFolder->newFolder('folder');
		$file = $folder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('folder/file1.txt'));

		$file->delete();

		$this->assertFalse($userFolder->nodeExists('folder/file1.txt'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFile = $filesInTrash[0];

		$this->assertTrue(
			$this->trashbin->restore(
				$this->trashNode($trashedFile),
				$trashedFile->getMtime(),
			)
		);

		/** @var File $file */
		$file = $userFolder->get('folder/file1.txt');
		$this->assertEquals('foo', $file->getContent());
	}

	/**
	 * Test restoring a folder
	 */
	public function testRestoreFolder(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$folder = $userFolder->newFolder('folder');
		$file = $folder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('folder'));

		$folder->delete();

		$this->assertFalse($userFolder->nodeExists('folder'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFolder = $filesInTrash[0];

		$this->assertTrue(
			$this->trashbin->restore(
				$this->trashNode($trashedFolder),
				$trashedFolder->getMtime(),
			)
		);

		/** @var File $file */
		$file = $userFolder->get('folder/file1.txt');
		$this->assertEquals('foo', $file->getContent());
	}

	/**
	 * Test restoring a file from inside a trashed folder
	 */
	public function testRestoreFileFromTrashedSubfolder(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$folder = $userFolder->newFolder('folder');
		$file = $folder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('folder'));

		$folder->delete();

		$this->assertFalse($userFolder->nodeExists('folder'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFile = $filesInTrash[0];

		$this->assertTrue(
			$this->trashbin->restore(
				$this->trashNode($trashedFile)->get('file1.txt'),
				null,
			)
		);

		/** @var File $file */
		$file = $userFolder->get('file1.txt');
		$this->assertEquals('foo', $file->getContent());
	}

	/**
	 * Test restoring a file whenever the source folder was removed.
	 * The file should then land in the root.
	 */
	public function testRestoreFileWithMissingSourceFolder(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$folder = $userFolder->newFolder('folder');
		$file = $folder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('folder/file1.txt'));

		$file->delete();

		$this->assertFalse($userFolder->nodeExists('folder/file1.txt'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFile = $filesInTrash[0];

		// delete source folder
		$folder->delete();

		$this->assertTrue(
			$this->trashbin->restore(
				$this->trashNode($trashedFile),
				$trashedFile->getMtime(),
			)
		);

		/** @var File $file */
		$file = $userFolder->get('file1.txt');
		$this->assertEquals('foo', $file->getContent());
	}

	/**
	 * Test restoring a file in the root folder whenever there is another file
	 * with the same name in the root folder
	 */
	public function testRestoreFileDoesNotOverwriteExistingInRoot(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$file = $userFolder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('file1.txt'));

		$file->delete();

		$this->assertFalse($userFolder->nodeExists('file1.txt'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFile = $filesInTrash[0];

		// create another file
		$file = $userFolder->newFile('file1.txt');
		$file->putContent('bar');

		$this->assertTrue(
			$this->trashbin->restore(
				$this->trashNode($trashedFile),
				$trashedFile->getMtime(),
			)
		);

		/** @var File $anotherFile */
		$anotherFile = $userFolder->get('file1.txt');
		$this->assertEquals('bar', $anotherFile->getContent());

		/** @var File $restoredFile */
		$restoredFile = $userFolder->get('file1 (restored).txt');
		$this->assertEquals('foo', $restoredFile->getContent());
	}

	/**
	 * Test restoring a file whenever there is another file
	 * with the same name in the source folder
	 */
	public function testRestoreFileDoesNotOverwriteExistingInSubfolder(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$folder = $userFolder->newFolder('folder');
		$file = $folder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('folder/file1.txt'));

		$file->delete();

		$this->assertFalse($userFolder->nodeExists('folder/file1.txt'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFile = $filesInTrash[0];

		// create another file
		$file = $folder->newFile('file1.txt');
		$file->putContent('bar');

		$this->assertTrue(
			$this->trashbin->restore(
				$this->trashNode($trashedFile),
				$trashedFile->getMtime(),
			)
		);

		/** @var File $anotherFile */
		$anotherFile = $userFolder->get('folder/file1.txt');
		$this->assertEquals('bar', $anotherFile->getContent());

		/** @var File $restoredFile */
		$restoredFile = $userFolder->get('folder/file1 (restored).txt');
		$this->assertEquals('foo', $restoredFile->getContent());
	}

	public function testRestoreNodeOutsideOfTheTrashbin(): void {
		$file = $this->rootFolder->getUserFolder(self::TEST_TRASHBIN_USER1)->newFile('file1.txt', 'foo');

		$this->expectException(NotPermittedException::class);
		$this->trashbin->restore($file, null);
	}

	public function testRestoreNodeFromAnotherTrashbin(): void {
		self::loginHelper(self::TEST_TRASHBIN_USER2);
		$this->rootFolder->getUserFolder(self::TEST_TRASHBIN_USER2)->newFile('file1.txt', 'foo')->delete();
		[$trashedFile] = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER2);
		self::loginHelper(self::TEST_TRASHBIN_USER1);

		$this->expectException(NotPermittedException::class);
		$this->trashbin->restore($this->trashNode($trashedFile), $trashedFile->getMtime());
	}

	/**
	 * Test restoring a file into a read-only folder, will restore
	 * the file to root instead
	 */
	public function testRestoreFileIntoReadOnlySourceFolder(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$folder = $userFolder->newFolder('folder');
		$file = $folder->newFile('file1.txt');
		$file->putContent('foo');

		$this->assertTrue($userFolder->nodeExists('folder/file1.txt'));

		$file->delete();

		$this->assertFalse($userFolder->nodeExists('folder/file1.txt'));

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(1, $filesInTrash);

		/** @var FileInfo */
		$trashedFile = $filesInTrash[0];

		// delete source folder
		[$storage, $internalPath] = $this->rootView->resolvePath('/' . self::TEST_TRASHBIN_USER1 . '/files/folder');
		if ($storage instanceof Local) {
			$folderAbsPath = $storage->getSourcePath($internalPath);
			// make folder read-only
			chmod($folderAbsPath, 0555);

			$this->assertTrue(
				$this->trashbin->restore(
					$this->trashNode($trashedFile),
					$trashedFile->getMtime(),
				)
			);

			/** @var File $file */
			$file = $userFolder->get('file1.txt');
			$this->assertEquals('foo', $file->getContent());

			chmod($folderAbsPath, 0755);
		}
	}

	public function testTrashSizePropagation(): void {
		$view = new View('/' . self::TEST_TRASHBIN_USER1 . '/files_trashbin/files');

		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$file1 = $userFolder->newFile('foo.txt');
		$file1->putContent('1');

		$this->assertTrue($userFolder->nodeExists('foo.txt'));
		$file1->delete();
		$this->assertFalse($userFolder->nodeExists('foo.txt'));
		$this->assertEquals(1, $view->getFileInfo('')->getSize());

		$folder = $userFolder->newFolder('bar');
		$file2 = $folder->newFile('baz.txt');
		$file2->putContent('22');

		$this->assertTrue($userFolder->nodeExists('bar'));
		$folder->delete();
		$this->assertFalse($userFolder->nodeExists('bar'));
		$this->assertEquals(3, $view->getFileInfo('')->getSize());
	}

	public function testDeleteReturnsSizeOfDeletedNode(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_TRASHBIN_USER1);
		$userFolder->newFile('file.txt', '1');
		$folder = $userFolder->newFolder('folder');
		$folder->newFile('a.txt', '22');
		$folder->newFolder('sub')->newFile('b.txt', '333');

		$userFolder->get('file.txt')->delete();
		$folder->delete();

		$filesInTrash = $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1);
		$this->assertCount(2, $filesInTrash);
		$sizes = [];
		foreach ($filesInTrash as $file) {
			$sizes[$file['name']] = $this->trashbin->delete($this->trashNode($file), self::TEST_TRASHBIN_USER1, $file['mtime']);
		}

		$this->assertEquals(['file.txt' => 1, 'folder' => 5], $sizes);
		$this->assertCount(0, $this->trashListing->getTrashFiles('/', self::TEST_TRASHBIN_USER1));
	}

	/**
	 * @param string $user
	 * @param bool $create
	 */
	public static function loginHelper($user, $create = false) {
		if ($create) {
			try {
				Server::get(IUserManager::class)->createUser($user, $user);
			} catch (\Exception $e) { // catch username is already being used from previous aborted runs
			}
		}

		Server::get(ISetupManager::class)->tearDown();
		\OC_User::setUserId('');
		\OC_User::setUserId($user);
		Server::get(ISetupManager::class)->setupForUser(Server::get(IUserManager::class)->get($user));
		Server::get(IRootFolder::class)->getUserFolder($user);
	}

	public static function trashFilenameProvider(): array {
		return [
			['foo.txt', 'foo.txt.d1234'],
			[
				'a_very_long_filename_with_a_lot_a_characters_such_that_it_reaches_the_file_length_limit_and_would_cause_issues_if_we_just_appended_the_'
				. 'timestamp_because_then_the_combined_length_would_overflow_the_column_limit_of_the_filecache_and_truncate_in_db.txt',
				'a_very_long_filename_with_a_lot_a_characters_such_that_it_reaches_the_file_length_limit_and_would_cause_issues_if_we_just_ded_the_'
				. 'timestamp_because_then_the_combined_length_would_overflow_the_column_limit_of_the_filecache_and_truncate_in_db.txt.d1234'
			],
			[
				'a_very_long_filename_with_a_lot_a_characters_such_that_it_reaches_the_file_length_limit_and_would_cause_issues_if_we_just_äøšá_the_'
				. 'timestamp_because_then_the_combined_length_would_overflow_the_column_limit_of_the_filecache_and_truncate_in_db.txt',
				'a_very_long_filename_with_a_lot_a_characters_such_that_it_reaches_the_file_length_limit_and_would_cause_issues_if_we_ju_á_the_'
				. 'timestamp_because_then_the_combined_length_would_overflow_the_column_limit_of_the_filecache_and_truncate_in_db.txt.d1234'
			],
		];
	}

	#[DataProvider(methodName: 'trashFilenameProvider')]
	public function testGetTrashFilename(string $filename, string $expected): void {
		$result = Trashbin::getTrashFilename($filename, 1234);
		$this->assertTrue(mb_check_encoding($result, 'UTF-8'));
		$this->assertEquals($expected, $result);
		$this->assertTrue(strlen($result) <= 250);
	}
}
