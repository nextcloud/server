<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests;

use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\View;
use OCA\Encryption\KeyManager;
use OCA\Files_Versions\Storage;
use OCP\Files\ISetupManager;
use OCP\IConfig;
use OCP\IUser;
use OCP\Server;
use Test\TestCase;
use Test\Traits\EncryptionTrait;
use Test\Traits\MountProviderTrait;
use Test\Traits\UserTrait;

/**
 * A file and its versions share one file key, and the blocks of each of them are
 * signed with the encrypted version they were written with. Restoring a version
 * must not take the encrypted version of the file back.
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class EncryptedRestoreTest extends TestCase {
	use MountProviderTrait;
	use EncryptionTrait;
	use UserTrait;

	private IUser $user;
	private View $view;

	protected function setUp(): void {
		parent::setUp();

		Server::get(KeyManager::class)->validateMasterKey();
		Server::get(KeyManager::class)->validateShareKey();
		$this->user = $this->createUser('test1', 'test2');
		$this->setupForUser('test1', 'test2');
		$this->loginWithEncryption('test1');

		$this->view = new View('/test1');
		$this->view->mkdir('files_versions');
	}

	public function testRestoreDoesNotDecreaseEncryptedVersion(): void {
		$path = 'file.bin';
		$revision = time() - 60;
		$version1 = str_repeat('1', 20000);
		$this->view->file_put_contents('files/' . $path, $version1);
		$this->assertTrue($this->view->copy('files/' . $path, 'files_versions/' . $path . '.v' . $revision));
		$this->view->file_put_contents('files/' . $path, str_repeat('2', 20000));
		$this->view->file_put_contents('files/' . $path, str_repeat('3', 20000));

		$fileInfo = $this->view->getFileInfo('files/' . $path);
		$this->assertTrue($fileInfo->isEncrypted());
		$encryptedVersion = $fileInfo->getEncryptedVersion();

		$this->assertTrue(Storage::rollback($path, $revision, $this->user));

		$this->assertEquals($version1, $this->view->file_get_contents('files/' . $path));
		$restoredInfo = $this->view->getFileInfo('files/' . $path);
		$this->assertEquals($fileInfo->getId(), $restoredInfo->getId());
		$this->assertEquals(20000, $restoredInfo->getSize());
		$this->assertGreaterThan($encryptedVersion, $restoredInfo->getEncryptedVersion());
		$this->assertFalse($this->view->file_exists('files_versions/' . $path . '.v' . $revision));
	}

	/**
	 * A version written before encryption was enabled is not encrypted, so its
	 * cached sizes do not describe the content once it was encrypted again. The
	 * account is full afterwards, so no scan after the restore corrects them.
	 */
	public function testRestoreUnencryptedVersionIntoFullAccount(): void {
		Server::get(IConfig::class)->setUserValue('test1', 'files', 'quota', '20000 B');
		Server::get(ISetupManager::class)->tearDown();
		$this->setupForUser('test1', 'test2');

		$revision = time() - 60;
		$version = str_repeat('1', 20000);
		$storage = $this->view->getFileInfo('files_versions')->getStorage();
		$localStorage = $storage;
		while ($localStorage instanceof Wrapper) {
			$localStorage = $localStorage->getWrapperStorage();
		}
		$localStorage->file_put_contents('files_versions/file.bin.v' . $revision, $version);
		$storage->getScanner()->scan('files_versions');
		$storage->getCache()->put('files_versions/file.bin.v' . $revision, ['encrypted' => false, 'unencrypted_size' => 0]);
		$this->view->file_put_contents('files/file.bin', str_repeat('2', 20000));
		$this->assertEquals(0, $this->view->free_space('files/file.bin'));

		$this->assertTrue(Storage::rollback('file.bin', $revision, $this->user));

		$cacheEntry = $storage->getCache()->get('files/file.bin');
		$this->assertTrue($cacheEntry->isEncrypted());
		$this->assertEquals(20000, $cacheEntry->getUnencryptedSize());
		$this->assertEquals($version, $this->view->file_get_contents('files/file.bin'));
	}
}
