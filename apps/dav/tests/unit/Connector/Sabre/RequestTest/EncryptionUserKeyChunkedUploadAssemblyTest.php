<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre\RequestTest;

use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\View;
use OCA\Encryption\Listeners\UserEventsListener;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\Server;
use OCP\User\Events\UserLoggedInEvent;
use Test\Traits\EncryptionTrait;

/**
 * Runs the chunked upload assembly scenarios on encrypted storage with
 * per-user keys.
 *
 * Note: this class is named so that it sorts after the other encryption
 * request test classes. Master key setup only works for the first master key
 * class in a process, so new encryption classes have to run at the end -
 * per-user-keys tests are not sensitive to their position.
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class EncryptionUserKeyChunkedUploadAssemblyTest extends ChunkedUploadAssemblyTest {
	use EncryptionTrait;

	/** @var callable */
	private $loginListener;

	protected function setUp(): void {
		parent::setUp();

		// Restore the user's keys on DAV login, as the encryption app does in production
		$this->loginListener = [$this->encryptionApp->getContainer()->get(UserEventsListener::class), 'handle'];
		Server::get(IEventDispatcher::class)->addListener(UserLoggedInEvent::class, $this->loginListener);
	}

	protected function tearDown(): void {
		Server::get(IEventDispatcher::class)->removeListener(UserLoggedInEvent::class, $this->loginListener);
		parent::tearDown();
	}

	protected function setupUser($name, $password): View {
		Server::get(IAppConfig::class)->setValueBool('encryption', 'useMasterKey', false);
		return parent::setupUser($name, $password);
	}

	protected function loginUser(string $name, string $password): void {
		$this->loginWithEncryption($name);
		$this->setupForUser($name, $password);
	}

	/**
	 * Also check that the original is stored encrypted, unless its mount does
	 * not encrypt, so that a setup falling back to plaintext fails loudly
	 */
	protected function putOriginal(View $view, string $user, string $target): void {
		parent::putOriginal($view, $user, $target);

		[$storage, $internalPath] = $view->resolvePath($target);
		while ($storage instanceof Wrapper) {
			$storage = $storage->getWrapperStorage();
		}
		$encrypted = ($this->mounts[$user][0]['mountOptions']['encrypt'] ?? true) !== false;
		$this->assertSame($encrypted, $view->getFileInfo($target)->isEncrypted());
		$this->assertSame($encrypted, $storage->file_get_contents($internalPath) !== 'the original content');
	}

	/**
	 * An encrypted target with a hashed part file name is written in place, as a
	 * renamed part file could not reuse its encryption key, so a failed assembly
	 * cannot keep it.
	 */
	public static function keptOnFailureTargetProvider(): array {
		return [
			'short name' => ['target.txt'],
			'long name, mount not encrypted' => [str_repeat('a', 240) . '.txt', ['encrypt' => false]],
			'long name, unencrypted file on a mount encrypting again' => [str_repeat('a', 240) . '.txt', ['encrypt' => false], []],
		];
	}

	/**
	 * A file stored unencrypted before its mount started encrypting can be read
	 * back after being overwritten with a hashed part file name.
	 */
	public function testOverwriteUnencryptedFileOnMountEncryptingAgain(): void {
		$target = str_repeat('a', 240) . '.txt';
		$user = self::getUniqueID();
		$view = $this->setupUser($user, 'pass');
		$this->setMountOptions($user, ['encrypt' => false]);
		$this->putOriginal($view, $user, $target);

		$this->setMountOptions($user, []);
		$this->uploadChunks($view, $user, 'chunking-42');
		$response = $this->moveToDestination($view, $user, 'chunking-42', $target);

		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertEquals($this->expectedContent(), $view->file_get_contents($target));
		$this->assertEmpty($this->listPartFiles($view), 'No stray part files');
	}

	/**
	 * A file encrypted before its mount stopped encrypting keeps its key when
	 * overwritten with a hashed part file name.
	 */
	public function testOverwriteEncryptedFileOnMountNoLongerEncrypted(): void {
		$target = str_repeat('a', 240) . '.txt';
		$user = self::getUniqueID();
		$view = $this->setupUser($user, 'pass');
		$this->putOriginal($view, $user, $target);

		$this->setMountOptions($user, ['encrypt' => false]);
		$this->uploadChunks($view, $user, 'chunking-42');
		$response = $this->moveToDestination($view, $user, 'chunking-42', $target);

		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertEquals($this->expectedContent(), $view->file_get_contents($target));
		$this->assertEmpty($this->listPartFiles($view), 'No stray part files');
	}
}
