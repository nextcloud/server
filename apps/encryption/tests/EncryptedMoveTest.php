<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\encryption\tests;

use OC\Files\ObjectStore\ObjectStoreStorage;
use OC\Files\ObjectStore\StorageObjectStore;
use OC\Files\Storage\Common;
use OC\Files\Storage\Temporary;
use OC\Files\View;
use OCA\Encryption\KeyManager;
use OCP\Encryption\Exceptions\GenericEncryptionException;
use OCP\Server;
use Test\TestCase;
use Test\Traits\EncryptionTrait;
use Test\Traits\MountProviderTrait;
use Test\Traits\UserTrait;

/**
 * A file moved to another storage keeps its file key, and the signature of its
 * blocks is keyed on the file key, the version and the block position. The
 * version therefore continues across the move, otherwise blocks of an earlier
 * write would be accepted in place of the moved file.
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class EncryptedMoveTest extends TestCase {
	use MountProviderTrait;
	use EncryptionTrait;
	use UserTrait;

	private function setUpView(?Common $second = null): View {
		Server::get(KeyManager::class)->validateMasterKey();
		Server::get(KeyManager::class)->validateShareKey();
		$this->createUser('test1', 'test2');
		$this->setupForUser('test1', 'test2');
		$mounts = [
			'/test1/files/first/' => new Temporary(),
			'/test1/files/second/' => $second ?? new Temporary(),
		];
		foreach ($mounts as $mountPoint => $storage) {
			// the keys of a moved file are only kept if the mount point of its source is known
			$storage->setMountOptions(['mount_point' => $mountPoint]);
			$this->registerMount('test1', $storage, $mountPoint);
		}
		$this->loginWithEncryption('test1');

		return new View('/test1/files');
	}

	public function testMoveContinuesVersion(): void {
		$view = $this->setUpView();
		$content = str_repeat('c', 20000);

		$view->file_put_contents('first/file.bin', str_repeat('a', 20000));
		$view->file_put_contents('first/file.bin', str_repeat('b', 20000));
		$view->file_put_contents('first/file.bin', $content);
		$this->assertEquals(3, $view->getFileInfo('first/file.bin')->getEncryptedVersion());

		$this->assertTrue($view->rename('first/file.bin', 'second/file.bin'));
		$this->assertEquals($content, $view->file_get_contents('second/file.bin'));
		$this->assertEquals(4, $view->getFileInfo('second/file.bin')->getEncryptedVersion());

		$this->assertTrue($view->rename('second/file.bin', 'first/file.bin'));
		$this->assertEquals($content, $view->file_get_contents('first/file.bin'));
		$this->assertEquals(5, $view->getFileInfo('first/file.bin')->getEncryptedVersion());
	}

	public function testMoveFolderContinuesVersion(): void {
		$view = $this->setUpView();
		$content = str_repeat('b', 20000);

		$view->mkdir('first/folder');
		$view->file_put_contents('first/folder/file.bin', str_repeat('a', 20000));
		$view->file_put_contents('first/folder/file.bin', $content);

		$this->assertTrue($view->rename('first/folder', 'second/folder'));
		$this->assertEquals($content, $view->file_get_contents('second/folder/file.bin'));
		$this->assertEquals(3, $view->getFileInfo('second/folder/file.bin')->getEncryptedVersion());
	}

	/**
	 * The moved file ends up above the version of the file it replaces as well.
	 */
	public function testMoveOverExistingFileContinuesVersion(): void {
		$view = $this->setUpView();
		$content = str_repeat('c', 20000);

		$view->file_put_contents('first/source.bin', str_repeat('a', 20000));
		$view->file_put_contents('first/source.bin', str_repeat('b', 20000));
		$view->file_put_contents('first/source.bin', $content);
		$view->file_put_contents('second/target.bin', str_repeat('d', 20000));

		$this->assertTrue($view->rename('first/source.bin', 'second/target.bin'));
		$this->assertEquals($content, $view->file_get_contents('second/target.bin'));
		$this->assertEquals(4, $view->getFileInfo('second/target.bin')->getEncryptedVersion());
	}

	/**
	 * An object store keeps the cache entry that was created while the target was
	 * written, instead of taking over the one of the source.
	 */
	public function testMoveToObjectStoreContinuesVersion(): void {
		$view = $this->setUpView(new ObjectStoreStorage([
			'objectstore' => new StorageObjectStore(new Temporary()),
			'storageid' => 'test-move',
		]));
		$content = str_repeat('b', 20000);

		$view->file_put_contents('first/file.bin', str_repeat('a', 20000));
		$view->file_put_contents('first/file.bin', $content);

		$this->assertTrue($view->rename('first/file.bin', 'second/file.bin'));
		$this->assertEquals($content, $view->file_get_contents('second/file.bin'));
		$this->assertEquals(3, $view->getFileInfo('second/file.bin')->getEncryptedVersion());
	}

	public function testEarlierWriteIsRefusedAfterMove(): void {
		$second = new Temporary();
		$view = $this->setUpView($second);
		$content = str_repeat('b', 20000);

		$view->file_put_contents('second/file.bin', str_repeat('a', 20000));
		$firstWrite = $second->file_get_contents('file.bin');
		$view->file_put_contents('second/file.bin', $content);

		$this->assertTrue($view->rename('second/file.bin', 'first/file.bin'));
		$this->assertTrue($view->rename('first/file.bin', 'second/file.bin'));
		$this->assertEquals($content, $view->file_get_contents('second/file.bin'));

		// the storage puts back what it stored for the first write
		$second->file_put_contents('file.bin', $firstWrite);

		$this->expectException(GenericEncryptionException::class);
		$this->expectExceptionMessage('Bad Signature');
		$view->file_get_contents('second/file.bin');
	}
}
