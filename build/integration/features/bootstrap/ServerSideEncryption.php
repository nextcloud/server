<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use PHPUnit\Framework\Assert;

require __DIR__ . '/autoload.php';

/**
 * Steps that act directly on the files a storage holds, the way the operator of
 * that storage could, and on the key storage of server-side encryption.
 */
trait ServerSideEncryption {
	/** @var array<string, string> stored file contents by name */
	private array $savedStoredFiles = [];
	private ?int $unencryptedLocalStorage = null;

	#[Given('the local storage is not encrypted')]
	public function localStorageIsNotEncrypted(): void {
		Assert::assertSame(0, $this->runOcc(['files_external:list', '--output=json']));
		foreach (json_decode($this->lastStdOut, true, flags: JSON_THROW_ON_ERROR) as $mount) {
			if ($mount['mount_point'] === '/local_storage') {
				$this->unencryptedLocalStorage = (int)$mount['mount_id'];
			}
		}
		Assert::assertNotNull($this->unencryptedLocalStorage);
		Assert::assertSame(0, $this->runOcc(['files_external:option', (string)$this->unencryptedLocalStorage, 'encrypt', 'false']));
	}

	#[AfterScenario]
	public function encryptLocalStorageAgain(): void {
		if ($this->unencryptedLocalStorage !== null) {
			$this->runOcc(['files_external:option', (string)$this->unencryptedLocalStorage, 'encrypt', 'true']);
			$this->unencryptedLocalStorage = null;
		}
	}

	#[Given('the stored file :filename in local storage is saved as :name')]
	public function storedFileInLocalStorageIsSavedAs(string $filename, string $name): void {
		$content = file_get_contents('work/local_storage/' . $filename);
		Assert::assertNotFalse($content);
		$this->savedStoredFiles[$name] = $content;
	}

	#[When('the stored file :filename in local storage is overwritten with the saved :name')]
	public function storedFileInLocalStorageIsOverwrittenWithSaved(string $filename, string $name): void {
		Assert::assertArrayHasKey($name, $this->savedStoredFiles);
		$this->overwriteStoredFile('work/local_storage/' . $filename, $this->savedStoredFiles[$name]);
	}

	#[When('the stored file :target in local storage is overwritten with the stored file :source')]
	public function storedFileInLocalStorageIsOverwrittenWithStoredFile(string $target, string $source): void {
		$content = file_get_contents('work/local_storage/' . $source);
		Assert::assertNotFalse($content);
		$this->overwriteStoredFile('work/local_storage/' . $target, $content);
	}

	/**
	 * Replaces the stored bytes and keeps the modification time, so that the
	 * change is not noticed by the change detection of the storage.
	 */
	private function overwriteStoredFile(string $path, string $content): void {
		$mtime = filemtime($path);
		Assert::assertNotFalse($mtime);
		Assert::assertNotFalse(file_put_contents($path, $content));
		touch($path, $mtime);
		clearstatcache();
	}

	#[Then('the encryption keys of file :path of user :owner should not be in the key storage of user :user')]
	public function encryptionKeysShouldNotBeInKeyStorageOf(string $path, string $owner, string $user): void {
		Assert::assertSame(0, $this->runOcc(['config:system:get', 'datadirectory']));
		$dataDirectory = trim($this->lastStdOut);
		$keysOfOwner = '/files_encryption/keys/files/' . trim($path, '/');
		Assert::assertDirectoryExists($dataDirectory . '/' . $owner . $keysOfOwner);

		$keyStorage = $dataDirectory . '/' . $user . '/files_encryption/keys';
		if (!is_dir($keyStorage)) {
			return;
		}
		$keyFolders = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($keyStorage, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::SELF_FIRST,
		);
		$suffix = '/files/' . trim($path, '/');
		foreach ($keyFolders as $keyFolder) {
			if ($keyFolder->isDir()) {
				Assert::assertStringEndsNotWith($suffix, $keyFolder->getPathname(), 'Found keys of a file of ' . $owner);
			}
		}
	}
}
