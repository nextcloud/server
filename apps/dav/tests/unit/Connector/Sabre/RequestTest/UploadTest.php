<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre\RequestTest;

use Icewind\Streams\CallbackWrapper;
use OC\Files\View;
use OCP\AppFramework\Http;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Server;

/**
 * Class UploadTest
 *
 *
 * @package OCA\DAV\Tests\unit\Connector\Sabre\RequestTest
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class UploadTest extends RequestTestCase {
	public function testBasicUpload(): void {
		$user = self::getUniqueID();
		$view = $this->setupUser($user, 'pass');

		$this->assertFalse($view->file_exists('foo.txt'));
		$response = $this->request($view, $user, 'pass', 'PUT', '/foo.txt', 'asd');

		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$this->assertTrue($view->file_exists('foo.txt'));
		$this->assertEquals('asd', $view->file_get_contents('foo.txt'));

		$info = $view->getFileInfo('foo.txt');
		$this->assertInstanceOf('\OC\Files\FileInfo', $info);
		$this->assertEquals(3, $info->getSize());
	}

	public function testUploadOverWrite(): void {
		$user = self::getUniqueID();
		$view = $this->setupUser($user, 'pass');

		$view->file_put_contents('foo.txt', 'foobar');

		$response = $this->request($view, $user, 'pass', 'PUT', '/foo.txt', 'asd');

		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertEquals('asd', $view->file_get_contents('foo.txt'));

		$info = $view->getFileInfo('foo.txt');
		$this->assertInstanceOf('\OC\Files\FileInfo', $info);
		$this->assertEquals(3, $info->getSize());
	}

	/**
	 * A plain PUT that breaks off mid-body must leave the file it overwrites as
	 * it was: same bytes, same size, same etag, and no part file left behind.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'storageProvider')]
	public function testInterruptedUploadOverWriteKeepsOriginal(bool $primaryStorage): void {
		$user = self::getUniqueID();
		if ($primaryStorage) {
			$this->createUser($user, 'pass');
			$this->loginUser($user, 'pass');
			Server::get(IRootFolder::class)->getUserFolder($user);
			$view = new View('/' . $user . '/files');
		} else {
			$view = $this->setupUser($user, 'pass');
		}

		$this->request($view, $user, 'pass', 'PUT', '/foo.txt', 'the original content');
		$original = $view->getFileInfo('foo.txt');

		// the body is longer than one read, so the connection drops before its end
		$newContent = str_repeat('new content ', 10000);
		$body = CallbackWrapper::wrap($this->getStream($newContent), function (): void {
			throw new \RuntimeException('connection lost mid upload');
		});
		try {
			$status = $this->request($view, $user, 'pass', 'PUT', '/foo.txt', $body, ['Content-Length' => (string)strlen($newContent)])->getStatus();
		} catch (\Sabre\DAV\Exception $e) {
			$status = $e->getHTTPCode();
		}
		$this->assertGreaterThanOrEqual(400, $status, 'An interrupted upload must not report success');

		[$storage, $internalPath] = $view->resolvePath('foo.txt');
		$this->assertEquals('the original content', $storage->file_get_contents($internalPath));
		$info = $view->getFileInfo('foo.txt');
		$this->assertEquals($original->getSize(), $info->getSize());
		$this->assertEquals($original->getEtag(), $info->getEtag());

		$entries = [];
		$dir = $storage->opendir(dirname($internalPath));
		while (($entry = readdir($dir)) !== false) {
			$entries[] = $entry;
		}
		$this->assertEmpty(array_filter($entries, fn (string $entry): bool => str_ends_with($entry, '.part')), 'No stray part files');
	}

	public static function storageProvider(): array {
		return [
			'local storage' => [false],
			'primary storage' => [true],
		];
	}

	public function testUploadOverWriteReadLocked(): void {
		$user = self::getUniqueID();
		$view = $this->setupUser($user, 'pass');

		$view->file_put_contents('foo.txt', 'bar');

		$view->lockFile('/foo.txt', ILockingProvider::LOCK_SHARED);

		$result = $this->request($view, $user, 'pass', 'PUT', '/foo.txt', 'asd');
		$this->assertEquals(Http::STATUS_LOCKED, $result->getStatus());
	}

	public function testUploadOverWriteWriteLocked(): void {
		$user = self::getUniqueID();
		$view = $this->setupUser($user, 'pass');
		// Avoid first login event later
		$userObject = Server::get(IUserManager::class)->get($user);
		$userObject->updateLastLoginTimestamp();

		$view->file_put_contents('foo.txt', 'bar');

		$view->lockFile('/foo.txt', ILockingProvider::LOCK_EXCLUSIVE);

		$result = $this->request($view, $user, 'pass', 'PUT', '/foo.txt', 'asd');
		$this->assertEquals(Http::STATUS_LOCKED, $result->getStatus());
	}
}
