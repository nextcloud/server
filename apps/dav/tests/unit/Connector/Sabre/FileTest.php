<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use Icewind\Streams\CallbackWrapper;
use OC\AppFramework\Http\Request;
use OC\Files\Filesystem;
use OC\Files\Storage\Local;
use OC\Files\Storage\Temporary;
use OC\Files\Storage\Wrapper\Encryption;
use OC\Files\Storage\Wrapper\PermissionsMask;
use OC\Files\Storage\Wrapper\Quota;
use OC\Files\View;
use OCA\DAV\Connector\Sabre\Exception\EntityTooLarge;
use OCA\DAV\Connector\Sabre\Exception\FileLocked;
use OCA\DAV\Connector\Sabre\Exception\Forbidden;
use OCA\DAV\Connector\Sabre\Exception\InvalidPath;
use OCA\DAV\Connector\Sabre\Exception\StorageNotAvailable;
use OCA\DAV\Connector\Sabre\File;
use OCA\DAV\Upload\AssemblyStream;
use OCP\Constants;
use OCP\Encryption\Exceptions\GenericEncryptionException;
use OCP\Files\Cache\IUpdater;
use OCP\Files\EntityTooLargeException;
use OCP\Files\FileInfo;
use OCP\Files\ForbiddenException;
use OCP\Files\GenericFileException;
use OCP\Files\InvalidContentException;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\LockNotAcquiredException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IWriteStreamStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequestId;
use OCP\ITempManager;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Server;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\ServiceUnavailable;
use Test\HookHelper;
use Test\TestCase;
use Test\Traits\MountProviderTrait;
use Test\Traits\UserTrait;

/**
 * Stream wrapper whose streams can be opened but never read.
 */
final class FailingReadStreamWrapper {
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		return true;
	}

	public function stream_read(int $count): string|false {
		return false;
	}

	public function stream_eof(): bool {
		return false;
	}

	public function stream_stat(): array|false {
		return [];
	}
}

/**
 * Internal helper to mock legacy hook receiver.
 */
interface EventHandlerMock {
	public function writeCallback(): void;
	public function postWriteCallback(): void;
}

/**
 * Class File
 *
 *
 * @package OCA\DAV\Tests\unit\Connector\Sabre
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class FileTest extends TestCase {
	use MountProviderTrait;
	use UserTrait;

	private string $user;
	protected IConfig&MockObject $config;
	protected IRequestId&MockObject $requestId;

	protected function setUp(): void {
		parent::setUp();

		\OC_Hook::clear();

		$this->user = 'test_user';
		$this->createUser($this->user, 'pass');

		self::loginAsUser($this->user);

		$this->config = $this->createMock(IConfig::class);
		$this->requestId = $this->createMock(IRequestId::class);
	}

	protected function tearDown(): void {
		$userManager = Server::get(IUserManager::class);
		$userManager->get($this->user)->delete();

		parent::tearDown();
	}

	private function getMockStorage(): MockObject&IStorage {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')
			->willReturn('home::someuser');
		return $storage;
	}

	private function getStream(string $string) {
		$stream = fopen('php://temp', 'r+');
		fwrite($stream, $string);
		fseek($stream, 0);
		return $stream;
	}

	public static function fopenFailuresProvider(): array {
		return [
			[
				// return false
				null,
				'\Sabre\Dav\Exception',
				false
			],
			[
				new NotPermittedException(),
				'Sabre\DAV\Exception\Forbidden'
			],
			[
				new EntityTooLargeException(),
				'OCA\DAV\Connector\Sabre\Exception\EntityTooLarge'
			],
			[
				new InvalidContentException(),
				'OCA\DAV\Connector\Sabre\Exception\UnsupportedMediaType'
			],
			[
				new InvalidPathException(),
				'Sabre\DAV\Exception\Forbidden'
			],
			[
				new ForbiddenException('', true),
				'OCA\DAV\Connector\Sabre\Exception\Forbidden'
			],
			[
				new LockNotAcquiredException('/test.txt', 1),
				'OCA\DAV\Connector\Sabre\Exception\FileLocked'
			],
			[
				new LockedException('/test.txt'),
				'OCA\DAV\Connector\Sabre\Exception\FileLocked'
			],
			[
				new GenericEncryptionException(),
				'Sabre\DAV\Exception\ServiceUnavailable'
			],
			[
				new StorageNotAvailableException(),
				StorageNotAvailable::class
			],
			[
				new \Sabre\DAV\Exception('Generic sabre exception'),
				'Sabre\DAV\Exception',
				false
			],
			[
				new \Exception('Generic exception'),
				'Sabre\DAV\Exception'
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'fopenFailuresProvider')]
	public function testSimplePutFails(?\Throwable $thrownException, string $expectedException, bool $checkPreviousClass = true): void {
		// setup
		$storage = $this->getMockBuilder(Local::class)
			->onlyMethods(['writeStream'])
			->setConstructorArgs([['datadir' => Server::get(ITempManager::class)->getTemporaryFolder()]])
			->getMock();
		Filesystem::mount($storage, [], $this->user . '/');
		/** @var View&MockObject $view */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['getRelativePath', 'resolvePath'])
			->getMock();
		$view->expects($this->atLeastOnce())
			->method('resolvePath')
			->willReturnCallback(
				function ($path) use ($storage) {
					return [$storage, $path];
				}
			);

		if ($thrownException !== null) {
			$storage->expects($this->once())
				->method('writeStream')
				->willThrowException($thrownException);
		} else {
			$storage->expects($this->once())
				->method('writeStream')
				->willReturn(0);
		}

		$view->expects($this->any())
			->method('getRelativePath')
			->willReturnArgument(0);

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info);

		// action
		$caughtException = null;
		try {
			$file->put('test data');
		} catch (\Exception $e) {
			$caughtException = $e;
		}

		$this->assertInstanceOf($expectedException, $caughtException);
		if ($caughtException instanceof StorageNotAvailable) {
			// what desktop clients look for to tell it from maintenance mode
			$this->assertStringStartsWith('Storage is temporarily not available', $caughtException->getMessage());
		}
		if ($checkPreviousClass) {
			$this->assertInstanceOf(get_class($thrownException), $caughtException->getPrevious());
		}

		$this->assertEmpty($this->listPartFiles($view, ''), 'No stray part files');
	}

	public static function expectedSizeProvider(): array {
		return [
			'PUT with a length passes it through' => ['PUT', ['CONTENT_LENGTH' => '9'], 9],
			'PUT of an empty body still expects zero' => ['PUT', ['CONTENT_LENGTH' => '0'], 0],
			'PUT without the header expects nothing' => ['PUT', [], null],
			// The chunked upload assembly reaches put() as a MOVE or COPY, where the
			// Content-Length describes the request rather than the assembled stream.
			'MOVE ignores a zero length' => ['MOVE', ['CONTENT_LENGTH' => '0'], null],
			'MOVE ignores a non-zero length' => ['MOVE', ['CONTENT_LENGTH' => '9'], null],
			'COPY ignores a zero length' => ['COPY', ['CONTENT_LENGTH' => '0'], null],
			'COPY ignores a non-zero length' => ['COPY', ['CONTENT_LENGTH' => '9'], null],
		];
	}

	/**
	 * The expected size handed to IWriteStreamStorage::writeStream() may only come from
	 * the Content-Length of a PUT body. Passing it on for other methods makes storages
	 * that only measure the stream when given no size - ObjectStoreStorage among them -
	 * write a truncated or empty file.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'expectedSizeProvider')]
	public function testPutExpectedSizeOnlyComesFromPutContentLength(string $method, array $server, ?int $expectedSize): void {
		$storage = $this->getMockBuilder(Local::class)
			->onlyMethods(['writeStream'])
			->setConstructorArgs([['datadir' => Server::get(ITempManager::class)->getTemporaryFolder()]])
			->getMock();
		Filesystem::mount($storage, [], $this->user . '/');

		/** @var View&MockObject $view */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['getRelativePath', 'resolvePath'])
			->getMock();
		$view->expects($this->atLeastOnce())
			->method('resolvePath')
			->willReturnCallback(fn ($path) => [$storage, $path]);
		$view->expects($this->any())
			->method('getRelativePath')
			->willReturnArgument(0);

		$receivedSize = false;
		$storage->expects($this->once())
			->method('writeStream')
			->willReturnCallback(function (string $path, $stream, ?int $size = null) use (&$receivedSize): int {
				$receivedSize = $size;
				return (int)stream_copy_to_stream($stream, fopen('php://temp', 'r+'));
			});

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$request = new Request([
			'server' => $server,
			'method' => $method,
		], $this->requestId, $this->config, null);

		$file = new File($view, $info, null, $request);

		try {
			$file->put($this->getStream('test data'));
		} catch (\Exception $e) {
			// Whatever happens after the write - size checks, renaming the part file - is
			// not what this test is about.
		}

		$this->assertSame($expectedSize, $receivedSize);
	}

	/**
	 * Simulate putting a file to the given path.
	 *
	 * @param string $path path to put the file into
	 * @param ?string $viewRoot root to use for the view
	 * @param null|Request $request the HTTP request
	 *
	 * @return null|string of the PUT operation which is usually the etag
	 */
	private function doPut(string $path, ?string $viewRoot = null, ?Request $request = null) {
		$view = Filesystem::getView();
		if (!is_null($viewRoot)) {
			$view = new View($viewRoot);
		} else {
			$viewRoot = '/' . $this->user . '/files';
		}

		$info = new \OC\Files\FileInfo(
			$viewRoot . '/' . ltrim($path, '/'),
			$this->getMockStorage(),
			null,
			[
				'permissions' => Constants::PERMISSION_ALL,
				'type' => FileInfo::TYPE_FILE,
				'checksum' => '',
			],
			null
		);

		/** @var File&MockObject $file */
		$file = $this->getMockBuilder(File::class)
			->setConstructorArgs([$view, $info, null, $request])
			->onlyMethods(['header'])
			->getMock();

		// beforeMethod locks
		$view->lockFile($path, ILockingProvider::LOCK_SHARED);

		$result = $file->put($this->getStream('test data'));

		// afterMethod unlocks
		$view->unlockFile($path, ILockingProvider::LOCK_SHARED);

		return $result;
	}

	/**
	 * Test putting a single file
	 */
	public function testPutSingleFile(): void {
		$this->assertNotEmpty($this->doPut('/foo.txt'));
	}

	public static function legalMtimeProvider(): array {
		return [
			'string' => [
				'requestMtime' => 'string',
				'resultMtime' => null
			],
			'castable string (int)' => [
				'requestMtime' => '987654321',
				'resultMtime' => 987654321
			],
			'castable string (float)' => [
				'requestMtime' => '123456789.56',
				'resultMtime' => 123456789
			],
			'float' => [
				'requestMtime' => 123456789.56,
				'resultMtime' => 123456789
			],
			'zero' => [
				'requestMtime' => 0,
				'resultMtime' => null
			],
			'zero string' => [
				'requestMtime' => '0',
				'resultMtime' => null
			],
			'negative zero string' => [
				'requestMtime' => '-0',
				'resultMtime' => null
			],
			'string starting with number following by char' => [
				'requestMtime' => '2345asdf',
				'resultMtime' => null
			],
			'string castable hex int' => [
				'requestMtime' => '0x45adf',
				'resultMtime' => null
			],
			'string that looks like invalid hex int' => [
				'requestMtime' => '0x123g',
				'resultMtime' => null
			],
			'negative int' => [
				'requestMtime' => -34,
				'resultMtime' => null
			],
			'negative float' => [
				'requestMtime' => -34.43,
				'resultMtime' => null
			],
		];
	}

	/**
	 * Test putting a file with string Mtime
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'legalMtimeProvider')]
	public function testPutSingleFileLegalMtime(mixed $requestMtime, ?int $resultMtime): void {
		$request = new Request([
			'server' => [
				'HTTP_X_OC_MTIME' => (string)$requestMtime,
			]
		], $this->requestId, $this->config, null);
		$file = 'foo.txt';

		if ($resultMtime === null) {
			$this->expectException(\InvalidArgumentException::class);
		}

		$this->doPut($file, null, $request);

		if ($resultMtime !== null) {
			$this->assertEquals($resultMtime, $this->getFileInfos($file)['mtime']);
		}
	}

	/**
	 * Test that putting a file triggers create hooks
	 */
	public function testPutSingleFileTriggersHooks(): void {
		HookHelper::setUpHooks();

		$this->assertNotEmpty($this->doPut('/foo.txt'));

		$this->assertCount(4, HookHelper::$hookCalls);
		$this->assertHookCall(
			HookHelper::$hookCalls[0],
			Filesystem::signal_create,
			'/foo.txt'
		);
		$this->assertHookCall(
			HookHelper::$hookCalls[1],
			Filesystem::signal_write,
			'/foo.txt'
		);
		$this->assertHookCall(
			HookHelper::$hookCalls[2],
			Filesystem::signal_post_create,
			'/foo.txt'
		);
		$this->assertHookCall(
			HookHelper::$hookCalls[3],
			Filesystem::signal_post_write,
			'/foo.txt'
		);
	}

	/**
	 * Test that overwriting a file triggers write hooks only
	 */
	public function testPutOverwriteFileTriggersHooks(): void {
		$view = Filesystem::getView();
		$view->file_put_contents('/foo.txt', 'some content that will be replaced');

		HookHelper::setUpHooks();

		$this->assertNotEmpty($this->doPut('/foo.txt'));

		$this->assertCount(2, HookHelper::$hookCalls);
		$this->assertHookCall(
			HookHelper::$hookCalls[0],
			Filesystem::signal_write,
			'/foo.txt'
		);
		$this->assertHookCall(
			HookHelper::$hookCalls[1],
			Filesystem::signal_post_write,
			'/foo.txt'
		);
	}

	/**
	 * Test that putting a file triggers hooks with the correct path
	 * if the passed view was chrooted (can happen with public webdav
	 * where the root is the share root)
	 */
	public function testPutSingleFileTriggersHooksDifferentRoot(): void {
		$view = Filesystem::getView();
		$view->mkdir('noderoot');

		HookHelper::setUpHooks();

		// happens with public webdav where the view root is the share root
		$this->assertNotEmpty($this->doPut('/foo.txt', '/' . $this->user . '/files/noderoot'));

		$this->assertCount(4, HookHelper::$hookCalls);
		$this->assertHookCall(
			HookHelper::$hookCalls[0],
			Filesystem::signal_create,
			'/noderoot/foo.txt'
		);
		$this->assertHookCall(
			HookHelper::$hookCalls[1],
			Filesystem::signal_write,
			'/noderoot/foo.txt'
		);
		$this->assertHookCall(
			HookHelper::$hookCalls[2],
			Filesystem::signal_post_create,
			'/noderoot/foo.txt'
		);
		$this->assertHookCall(
			HookHelper::$hookCalls[3],
			Filesystem::signal_post_write,
			'/noderoot/foo.txt'
		);
	}

	public static function cancellingHook($params): void {
		self::$hookCalls[] = [
			'signal' => Filesystem::signal_post_create,
			'params' => $params
		];
	}

	/**
	 * Test put file with cancelled hook
	 */
	public function testPutSingleFileCancelPreHook(): void {
		Util::connectHook(
			Filesystem::CLASSNAME,
			Filesystem::signal_create,
			'\Test\HookHelper',
			'cancellingCallback'
		);

		// action
		$thrown = false;
		try {
			$this->doPut('/foo.txt');
		} catch (\Sabre\DAV\Exception $e) {
			$thrown = true;
		}

		$this->assertTrue($thrown);
		$this->assertEmpty($this->listPartFiles(), 'No stray part files');
	}

	/**
	 * Test exception when the uploaded size did not match
	 */
	public function testSimplePutFailsSizeCheck(): void {
		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['rename', 'getRelativePath', 'filesize'])
			->getMock();
		$view->expects($this->any())
			->method('rename')
			->withAnyParameters()
			->willReturn(false);
		$view->expects($this->any())
			->method('getRelativePath')
			->willReturnArgument(0);

		$view->expects($this->any())
			->method('filesize')
			->willReturn(123456);

		$request = new Request([
			'server' => [
				'CONTENT_LENGTH' => '123456',
			],
			'method' => 'PUT',
		], $this->requestId, $this->config, null);

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info, null, $request);

		// action
		$thrown = false;
		try {
			// beforeMethod locks
			$file->acquireLock(ILockingProvider::LOCK_SHARED);

			$file->put($this->getStream('test data'));

			// afterMethod unlocks
			$file->releaseLock(ILockingProvider::LOCK_SHARED);
		} catch (\Sabre\DAV\Exception\BadRequest $e) {
			$thrown = true;
		}

		$this->assertTrue($thrown);
		$this->assertEmpty($this->listPartFiles($view, ''), 'No stray part files');
	}

	/**
	 * A storage write that fails must not be reported as success just because the
	 * request carried no content-length to check against - the MOVE that assembles
	 * a chunked upload never does, so this used to answer 204 while the storage
	 * still held the previous content.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'storageWritesProvider')]
	public function testPutChecksStorageWriteWithoutContentLength(string $content, \Closure $writeStream, bool $fails, bool $assembly = true): void {
		$storage = $this->createMock(IWriteStreamStorage::class);
		$storage->method('getId')->willReturn('object::user:' . $this->user);
		// object stores write straight to the final path
		$storage->method('needsPartFile')->willReturn(false);
		$storage->method('instanceOfStorage')
			->willReturnCallback(fn (string $class): bool => $class === IWriteStreamStorage::class);
		$storage->method('writeStream')->willReturnCallback($writeStream);
		// let the bookkeeping that follows a successful write run, so that a
		// swallowed failure shows up as "no exception" rather than as a side effect
		$storage->method('getUpdater')->willReturn($this->createMock(IUpdater::class));

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FILE,
			'etag' => 'etag',
		], null);

		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['resolvePath', 'getRelativePath', 'file_exists', 'putFileInfo', 'getFileInfo'])
			->getMock();
		$view->expects($this->any())
			->method('resolvePath')
			->willReturn([$storage, 'files/test.txt']);
		$view->expects($this->any())
			->method('getRelativePath')
			->willReturnArgument(0);
		$view->expects($this->any())
			->method('file_exists')
			->willReturn(true);
		$view->expects($this->any())
			->method('putFileInfo')
			->willReturn(true);
		$view->expects($this->any())
			->method('getFileInfo')
			->willReturn($info);

		// the assembly MOVE of a chunked upload sends no content-length
		$request = new Request([
			'method' => 'MOVE',
		], $this->requestId, $this->config, null);

		$file = new File($view, $info, null, $request);

		if ($assembly) {
			$chunk = $this->createMock(\Sabre\DAV\IFile::class);
			$chunk->method('getName')->willReturn('00001');
			$chunk->method('get')->willReturn($content);
			$chunk->method('getSize')->willReturn(strlen($content));
			$source = AssemblyStream::wrap([$chunk]);
		} else {
			$source = $this->getStream($content);
		}

		if ($fails) {
			$this->expectException(\Sabre\DAV\Exception::class);
		}
		$file->put($source);
		$this->addToAssertionCount(1);
	}

	public static function storageWritesProvider(): array {
		return [
			'throws before reading' => ['irrelevant', static function (): int {
				throw new GenericFileException('Error while writing stream to object store');
			}, true],
			'throws after reading everything' => ['irrelevant', static function (string $path, $stream): int {
				stream_get_contents($stream);
				throw new GenericFileException('Error while writing stream to object store');
			}, true],
			'returns a short count' => ['irrelevant', static function (string $path, $stream): int {
				return strlen(stream_get_contents($stream)) - 1;
			}, true],
			// what the encryption wrapper does when copying into its target fails
			'returns zero' => ['irrelevant', static function (string $path, $stream): int {
				stream_get_contents($stream);
				return 0;
			}, true],
			// object stores hash the body before sending it, then rewind and send it
			'reads twice and returns the size' => ['irrelevant', static function (string $path, $stream): int {
				stream_get_contents($stream);
				rewind($stream);
				return strlen(stream_get_contents($stream));
			}, false],
			'writes an empty file' => ['', static function (string $path, $stream): int {
				return strlen(stream_get_contents($stream));
			}, false],
			// a MOVE of a file that is not a chunk assembly: an encrypted source
			// reports its encrypted size, so its size says nothing about the write
			'not an assembly' => ['irrelevant', static function (string $path, $stream): int {
				return strlen(stream_get_contents($stream)) - 1;
			}, false, false],
		];
	}

	/**
	 * A chunk holding more bytes than its cached size must fail the assembly while
	 * the storage is still reading it: a storage that writes straight to the final
	 * path publishes whatever complete stream it gets.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'writeStreamStorageProvider')]
	public function testPutRejectsOversizedAssembly(bool $writeStreamStorage): void {
		$completeWrite = null;
		$target = fopen('php://temp', 'w+');
		$storage = $this->createMock($writeStreamStorage ? IWriteStreamStorage::class : IStorage::class);
		$storage->method('getId')->willReturn('object::user:' . $this->user);
		$storage->method('needsPartFile')->willReturn(false);
		$storage->method('instanceOfStorage')
			->willReturnCallback(fn (string $class): bool => $writeStreamStorage && $class === IWriteStreamStorage::class);
		if ($writeStreamStorage) {
			$storage->method('writeStream')->willReturnCallback(function (string $path, $stream) use (&$completeWrite): int {
				$completeWrite = stream_get_contents($stream);
				return strlen($completeWrite);
			});
		} else {
			$storage->method('fopen')->willReturn($target);
		}
		$storage->method('getUpdater')->willReturn($this->createMock(IUpdater::class));

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FILE,
			'etag' => 'etag',
		], null);

		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['resolvePath', 'getRelativePath', 'file_exists', 'putFileInfo', 'getFileInfo'])
			->getMock();
		$view->method('resolvePath')->willReturn([$storage, 'files/test.txt']);
		$view->method('getRelativePath')->willReturnArgument(0);
		$view->method('file_exists')->willReturn(true);
		$view->method('putFileInfo')->willReturn(true);
		$view->method('getFileInfo')->willReturn($info);

		$request = new Request([
			'method' => 'MOVE',
		], $this->requestId, $this->config, null);

		$file = new File($view, $info, null, $request);

		// two chunks of 5 bytes in the filecache, the first holding 10 on storage
		$source = AssemblyStream::wrap([
			$this->buildChunk('00001', '1234567890', 5),
			$this->buildChunk('00002', 'abcde', 5),
		]);

		try {
			$file->put($source);
			$this->fail('Expected the oversized assembly to be rejected');
		} catch (\Sabre\DAV\Exception $e) {
			// expected
		}

		$this->assertNull($completeWrite, 'The storage must not get a complete stream');
		rewind($target);
		$this->assertLessThanOrEqual(10, strlen(stream_get_contents($target)), 'No byte beyond the cached chunk sizes is written');
	}

	public static function writeStreamStorageProvider(): array {
		return [
			'write stream storage' => [true],
			'storage without write stream' => [false],
		];
	}

	/**
	 * A chunk that does not hold its cached size must leave the existing file
	 * alone, also on storages that write straight to the final path, like
	 * object stores.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'misSizedChunkProvider')]
	public function testPutMisSizedAssemblyKeepsOriginal(string $firstChunk): void {
		// an object store primary storage only takes files once the home folder is set up
		Server::get(IRootFolder::class)->getUserFolder($this->user);
		$view = new View('/' . $this->user . '/files');
		$this->assertEquals(strlen('original content'), $view->file_put_contents('oversized.txt', 'original content'));
		$storedHash = $this->getStoredHash($view, 'oversized.txt');

		$request = new Request([
			'method' => 'MOVE',
		], $this->requestId, $this->config, null);
		$file = new File($view, $view->getFileInfo('oversized.txt'), null, $request);

		$source = AssemblyStream::wrap([
			$this->buildChunk('00001', $firstChunk, 5),
			$this->buildChunk('00002', 'abcde', 5),
		]);

		// beforeMethod locks
		$view->lockFile('oversized.txt', ILockingProvider::LOCK_SHARED);
		try {
			$file->put($source);
			$this->fail('Expected the oversized assembly to be rejected');
		} catch (\Sabre\DAV\Exception $e) {
			// expected
		} finally {
			// afterMethod unlocks
			$view->unlockFile('oversized.txt', ILockingProvider::LOCK_SHARED);
		}

		[$storage, $internalPath] = $view->resolvePath('oversized.txt');
		$this->assertEquals('original content', $storage->file_get_contents($internalPath));
		$this->assertEquals($storedHash, $this->getStoredHash($view, 'oversized.txt'), 'The stored bytes are unchanged');
	}

	public function testPutAssemblyOverwritesOriginal(): void {
		Server::get(IRootFolder::class)->getUserFolder($this->user);
		$view = new View('/' . $this->user . '/files');
		$view->file_put_contents('assembled.txt', 'original content');

		$request = new Request([
			'method' => 'MOVE',
		], $this->requestId, $this->config, null);
		$file = new File($view, $view->getFileInfo('assembled.txt'), null, $request);

		$source = AssemblyStream::wrap([
			$this->buildChunk('00001', '12345', 5),
			$this->buildChunk('00002', 'abcde', 5),
		]);

		// beforeMethod locks
		$view->lockFile('assembled.txt', ILockingProvider::LOCK_SHARED);
		$etag = $file->put($source);
		// afterMethod unlocks
		$view->unlockFile('assembled.txt', ILockingProvider::LOCK_SHARED);

		$this->assertEquals('12345abcde', $view->file_get_contents('assembled.txt'));
		$this->assertEquals(10, $view->getFileInfo('assembled.txt')->getSize());
		$this->assertEquals('"' . $view->getFileInfo('assembled.txt')->getEtag() . '"', $etag);
	}

	/**
	 * Hash of the bytes the innermost storage holds, below any encryption
	 */
	private function getStoredHash(View $view, string $path): string {
		[$storage, $internalPath] = $view->resolvePath($path);
		while ($storage instanceof \OC\Files\Storage\Wrapper\Wrapper) {
			$storage = $storage->getWrapperStorage();
		}
		return hash('sha256', $storage->file_get_contents($internalPath));
	}

	public static function misSizedChunkProvider(): array {
		return [
			'oversized chunk' => ['1234567890'],
			'short chunk' => ['123'],
		];
	}

	private function buildChunk(string $name, string $content, int $size): \Sabre\DAV\IFile&MockObject {
		$chunk = $this->createMock(\Sabre\DAV\IFile::class);
		$chunk->method('getName')->willReturn($name);
		$chunk->method('get')->willReturn($content);
		$chunk->method('getSize')->willReturn($size);
		return $chunk;
	}

	/**
	 * Test exception during final rename in simple upload mode
	 */
	public function testSimplePutFailsMoveFromStorage(): void {
		$view = new View('/' . $this->user . '/files');

		// simulate situation where the target file is locked
		$view->lockFile('/test.txt', ILockingProvider::LOCK_EXCLUSIVE);

		$info = new \OC\Files\FileInfo('/' . $this->user . '/files/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info);

		// action
		$thrown = false;
		try {
			// beforeMethod locks
			$view->lockFile($info->getPath(), ILockingProvider::LOCK_SHARED);

			$file->put($this->getStream('test data'));

			// afterMethod unlocks
			$view->unlockFile($info->getPath(), ILockingProvider::LOCK_SHARED);
		} catch (FileLocked $e) {
			$thrown = true;
		}

		$this->assertTrue($thrown);
		$this->assertEmpty($this->listPartFiles($view, ''), 'No stray part files');
	}

	/**
	 * Test put file with invalid chars
	 */
	public function testSimplePutInvalidChars(): void {
		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['getRelativePath'])
			->getMock();
		$view->expects($this->any())
			->method('getRelativePath')
			->willReturnArgument(0);

		$info = new \OC\Files\FileInfo("/i\nvalid", $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);
		$file = new File($view, $info);

		// action
		$thrown = false;
		try {
			// beforeMethod locks
			$view->lockFile($info->getPath(), ILockingProvider::LOCK_SHARED);

			$file->put($this->getStream('test data'));

			// afterMethod unlocks
			$view->unlockFile($info->getPath(), ILockingProvider::LOCK_SHARED);
		} catch (InvalidPath $e) {
			$thrown = true;
		}

		$this->assertTrue($thrown);
		$this->assertEmpty($this->listPartFiles($view, ''), 'No stray part files');
	}

	/**
	 * Test setting name with setName() with invalid chars
	 *
	 */
	public function testSetNameInvalidChars(): void {
		$this->expectException(InvalidPath::class);

		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['getRelativePath'])
			->getMock();

		$view->expects($this->any())
			->method('getRelativePath')
			->willReturnArgument(0);

		$info = new \OC\Files\FileInfo('/valid', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);
		$file = new File($view, $info);

		$file->setName("/i\nvalid");
	}

	public static function setNameExceptionProvider(): array {
		return [
			[new LockedException('/valid'), FileLocked::class, 423],
			[new ForbiddenException('', false), Forbidden::class, 403],
			[new StorageNotAvailableException(), ServiceUnavailable::class, 503],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'setNameExceptionProvider')]
	public function testSetNameConvertsException(\Exception $thrown, string $expectedClass, int $expectedStatus): void {
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['rename', 'getRelativePath', 'verifyPath'])
			->getMock();
		$view->method('getRelativePath')
			->willReturnArgument(0);
		$view->expects($this->once())
			->method('rename')
			->with('/valid', '/renamed')
			->willThrowException($thrown);

		$info = new \OC\Files\FileInfo('/valid', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FILE,
		], null);
		$file = new File($view, $info);

		try {
			$file->setName('renamed');
			$this->fail('Expected ' . $expectedClass);
		} catch (\Sabre\DAV\Exception $e) {
			$this->assertInstanceOf($expectedClass, $e);
			$this->assertSame($expectedStatus, $e->getHTTPCode());
			$this->assertSame($thrown, $e->getPrevious());
		}
	}

	public function testUploadAbort(): void {
		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['rename', 'getRelativePath', 'filesize'])
			->getMock();
		$view->expects($this->any())
			->method('rename')
			->withAnyParameters()
			->willReturn(false);
		$view->expects($this->any())
			->method('getRelativePath')
			->willReturnArgument(0);
		$view->expects($this->any())
			->method('filesize')
			->willReturn(123456);

		$request = new Request([
			'server' => [
				'CONTENT_LENGTH' => '123456',
			],
			'method' => 'PUT',
		], $this->requestId, $this->config, null);

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info, null, $request);

		// action
		$thrown = false;
		try {
			// beforeMethod locks
			$view->lockFile($info->getPath(), ILockingProvider::LOCK_SHARED);

			$file->put($this->getStream('test data'));

			// afterMethod unlocks
			$view->unlockFile($info->getPath(), ILockingProvider::LOCK_SHARED);
		} catch (\Sabre\DAV\Exception\BadRequest $e) {
			$thrown = true;
		}

		$this->assertTrue($thrown);
		$this->assertEmpty($this->listPartFiles($view, ''), 'No stray part files');
	}

	public function testDeleteWhenAllowed(): void {
		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->getMock();
		$view
			->method('getRelativePath')
			->with('/test.txt')
			->willReturn('');

		$view->expects($this->once())
			->method('unlink')
			->willReturn(true);

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info);

		// action
		$file->delete();
	}

	public function testDeleteThrowsWhenDeletionNotAllowed(): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);

		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->getMock();
		$view
			->method('getRelativePath')
			->with('/test.txt')
			->willReturn('');

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => 0,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info);

		// action
		$file->delete();
	}

	public function testDeleteThrowsWhenDeletionFailed(): void {
		$this->expectException(\Sabre\DAV\Exception\Forbidden::class);

		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->getMock();
		$view
			->method('getRelativePath')
			->with('/test.txt')
			->willReturn('');

		// but fails
		$view->expects($this->once())
			->method('unlink')
			->willReturn(false);

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info);

		// action
		$file->delete();
	}

	public function testDeleteThrowsWhenStorageNotAvailable(): void {
		$view = $this->createMock(View::class);
		$view->method('getRelativePath')
			->with('/test.txt')
			->willReturn('');
		$view->expects($this->once())
			->method('unlink')
			->willThrowException(new StorageNotAvailableException());

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FILE,
		], null);

		$this->expectException(StorageNotAvailable::class);
		$this->expectExceptionMessage('Storage is temporarily not available: Failed to unlink: ');
		(new File($view, $info))->delete();
	}

	public function testDeleteThrowsWhenDeletionThrows(): void {
		$this->expectException(Forbidden::class);

		// setup
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->getMock();
		$view
			->method('getRelativePath')
			->with('/test.txt')
			->willReturn('');

		// but fails
		$view->expects($this->once())
			->method('unlink')
			->willThrowException(new ForbiddenException('', true));

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new File($view, $info);

		// action
		$file->delete();
	}

	/**
	 * Asserts hook call
	 *
	 * @param array $callData hook call data to check
	 * @param string $signal signal name
	 * @param string $hookPath hook path
	 */
	protected function assertHookCall($callData, $signal, $hookPath) {
		$this->assertEquals($signal, $callData['signal']);
		$params = $callData['params'];
		$this->assertEquals(
			$hookPath,
			$params[Filesystem::signal_param_path]
		);
	}

	/**
	 * Test that PUT keeps hook-time lock semantics compatible:
	 * - pre-write hooks run while the file is shared-locked
	 * - post-write hooks also run while the file is shared-locked
	 *
	 * Post-write hooks are expected to observe a fully finalized file state,
	 * but should still be able to access the file without exclusive-lock
	 * contention.
	 */
	public function testPutLocking(): void {
		$view = new View('/' . $this->user . '/files/');

		$path = 'test-locking.txt';
		$info = new \OC\Files\FileInfo(
			'/' . $this->user . '/files/' . $path,
			$this->getMockStorage(),
			null,
			[
				'permissions' => Constants::PERMISSION_ALL,
				'type' => FileInfo::TYPE_FILE,
				'checksum' => '',
			],
			null
		);

		$file = new File($view, $info);

		$this->assertFalse(
			$this->isFileLocked($view, $path, ILockingProvider::LOCK_SHARED),
			'File unlocked before put'
		);
		$this->assertFalse(
			$this->isFileLocked($view, $path, ILockingProvider::LOCK_EXCLUSIVE),
			'File unlocked before put'
		);

		$wasLockedPre = false;
		$wasLockedPost = false;
		$eventHandler = $this->createMock(EventHandlerMock::class);

		// Pre-write hooks should run under a shared lock so observers can safely
		// inspect the target while the write is in progress.
		$eventHandler->expects($this->once())
			->method('writeCallback')
			->willReturnCallback(
				function () use ($view, $path, &$wasLockedPre): void {
					$wasLockedPre = $this->isFileLocked($view, $path, ILockingProvider::LOCK_SHARED);
					$wasLockedPre = $wasLockedPre && !$this->isFileLocked($view, $path, ILockingProvider::LOCK_EXCLUSIVE);
				}
			);

		// Post-write hooks should also run under a shared lock. They are expected to
		// see fully finalized metadata/state, but still be able to access the file
		// during the callback.
		$eventHandler->expects($this->once())
			->method('postWriteCallback')
			->willReturnCallback(
				function () use ($view, $path, &$wasLockedPost): void {
					$wasLockedPost = $this->isFileLocked($view, $path, ILockingProvider::LOCK_SHARED);
					$wasLockedPost = $wasLockedPost && !$this->isFileLocked($view, $path, ILockingProvider::LOCK_EXCLUSIVE);
				}
			);

		Util::connectHook(
			Filesystem::CLASSNAME,
			Filesystem::signal_write,
			$eventHandler,
			'writeCallback'
		);
		Util::connectHook(
			Filesystem::CLASSNAME,
			Filesystem::signal_post_write,
			$eventHandler,
			'postWriteCallback'
		);

		// beforeMethod locks
		$view->lockFile($path, ILockingProvider::LOCK_SHARED);

		$this->assertNotEmpty($file->put($this->getStream('test data')));

		// afterMethod unlocks
		$view->unlockFile($path, ILockingProvider::LOCK_SHARED);

		$this->assertTrue($wasLockedPre, 'File was shared-locked during pre-hooks');
		$this->assertTrue($wasLockedPost, 'File was shared-locked during post-hooks');

		$this->assertFalse(
			$this->isFileLocked($view, $path, ILockingProvider::LOCK_SHARED),
			'File unlocked after put'
		);
		$this->assertFalse(
			$this->isFileLocked($view, $path, ILockingProvider::LOCK_EXCLUSIVE),
			'File unlocked after put'
		);
	}

	/**
	 * Returns part files in the given path
	 *
	 * @param \OC\Files\View view which root is the current user's "files" folder
	 * @param string $path path for which to list part files
	 *
	 * @return array list of part files
	 */
	private function listPartFiles(?View $userView = null, $path = '') {
		if ($userView === null) {
			$userView = Filesystem::getView();
		}
		$files = [];
		[$storage, $internalPath] = $userView->resolvePath($path);
		if ($storage instanceof Local) {
			$realPath = $storage->getSourcePath($internalPath);
			$dh = opendir($realPath);
			while (($file = readdir($dh)) !== false) {
				if (str_ends_with($file, '.part')) {
					$files[] = $file;
				}
			}
			closedir($dh);
		}
		return $files;
	}

	/**
	 * returns an array of file information filesize, mtime, filetype,  mimetype
	 *
	 * @param string $path
	 * @param View $userView
	 * @return array
	 */
	private function getFileInfos($path = '', ?View $userView = null) {
		if ($userView === null) {
			$userView = Filesystem::getView();
		}
		return [
			'filesize' => $userView->filesize($path),
			'mtime' => $userView->filemtime($path),
			'filetype' => $userView->filetype($path),
			'mimetype' => $userView->getMimeType($path)
		];
	}

	public static function languageProvider(): array {
		return [
			'English' => [null],
			'French' => ['Impossible d\'ouvrir le fichier'],
		];
	}

	/**
	 * Desktop clients take any other 503 for maintenance mode and abort their sync run
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'languageProvider')]
	public function testGetFopenFailsOnExistingFile(?string $translation): void {
		$file = $this->getFileOpeningAs(false, true, $translation);

		$this->expectException(StorageNotAvailable::class);
		$this->expectExceptionMessageMatches('/^Storage is temporarily not available: /');
		$file->get();
	}

	public function testGetFopenFailsOnMissingFile(): void {
		$file = $this->getFileOpeningAs(false, false);

		$this->expectException(\Sabre\DAV\Exception\NotFound::class);
		$file->get();
	}

	public function testGetFilesizeFailsAfterOpening(): void {
		$file = $this->getFileOpeningAs(fopen('php://memory', 'r'), true);

		$this->expectException(StorageNotAvailable::class);
		$this->expectExceptionMessageMatches('/^Storage is temporarily not available: /');
		$file->get();
	}

	/**
	 * @param resource|false $stream what fopen() answers, filesize() answers false
	 * @param ?string $translation what every translated message reads, null for English
	 */
	private function getFileOpeningAs($stream, bool $exists, ?string $translation = null): File {
		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['fopen', 'file_exists', 'filesize'])
			->getMock();
		$view->method('fopen')->willReturn($stream);
		$view->method('file_exists')->willReturn($exists);
		$view->method('filesize')->willReturn(false);

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FILE,
		], null);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			fn (string $text, array $parameters = []): string => $translation ?? vsprintf(str_replace(['%1$s', '%2$d'], ['%s', '%d'], $text), $parameters),
		);

		return new File($view, $info, null, null, $l10n);
	}

	public function testGetFopenThrows(): void {
		$this->expectException(Forbidden::class);

		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['fopen'])
			->getMock();
		$view->expects($this->atLeastOnce())
			->method('fopen')
			->willThrowException(new ForbiddenException('', true));

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_ALL,
			'type' => FileInfo::TYPE_FILE,
		], null);

		$file = new File($view, $info);

		$file->get();
	}

	public function testGetThrowsIfNoPermission(): void {
		$this->expectException(\Sabre\DAV\Exception\NotFound::class);

		/** @var View&MockObject */
		$view = $this->getMockBuilder(View::class)
			->onlyMethods(['fopen'])
			->getMock();
		$view->expects($this->never())
			->method('fopen');

		$info = new \OC\Files\FileInfo('/test.txt', $this->getMockStorage(), null, [
			'permissions' => Constants::PERMISSION_CREATE, // no read perm
			'type' => FileInfo::TYPE_FOLDER,
		], null);

		$file = new  File($view, $info);

		$file->get();
	}

	public function testSimplePutNoCreatePermissions(): void {
		$this->logout();

		$storage = new Temporary([]);
		$storage->file_put_contents('file.txt', 'old content');
		$noCreateStorage = new PermissionsMask([
			'storage' => $storage,
			'mask' => Constants::PERMISSION_ALL - Constants::PERMISSION_CREATE
		]);

		$this->registerMount($this->user, $noCreateStorage, '/' . $this->user . '/files/root');

		$this->loginAsUser($this->user);

		$view = new View('/' . $this->user . '/files');

		$info = $view->getFileInfo('root/file.txt');

		$file = new File($view, $info);

		// beforeMethod locks
		$view->lockFile('root/file.txt', ILockingProvider::LOCK_SHARED);

		$file->put($this->getStream('new content'));

		// afterMethod unlocks
		$view->unlockFile('root/file.txt', ILockingProvider::LOCK_SHARED);

		$this->assertEquals('new content', $view->file_get_contents('root/file.txt'));
	}

	/**
	 * An upload that is interrupted while overwriting an existing file must not
	 * destroy what is already there: the data goes into a part file first and is
	 * only renamed over the target once it is complete.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'overwriteNameProvider')]
	public function testPutOverwriteInterruptedKeepsOriginal(string $name): void {
		$view = new View('/' . $this->user . '/files');
		$view->file_put_contents($name, 'original content');

		[$targetStorage] = $view->resolvePath($name);
		if (!$targetStorage->needsPartFile()) {
			// object stores write straight to the final path, so there is no part
			// file to protect the previous content - nothing to assert here
			$this->markTestSkipped('Storage does not use part files');
		}

		$file = new File($view, $view->getFileInfo($name));

		$read = 0;
		$data = CallbackWrapper::wrap($this->getStream('new content'), function ($count) use (&$read): void {
			$read += $count;
			if ($read > 3) {
				throw new \RuntimeException('connection lost mid upload');
			}
		});

		// beforeMethod locks
		$view->lockFile($name, ILockingProvider::LOCK_SHARED);
		try {
			$file->put($data);
			$this->fail('Expected the interrupted upload to fail');
		} catch (\Sabre\DAV\Exception $e) {
			// expected
		} finally {
			// afterMethod unlocks
			$view->unlockFile($name, ILockingProvider::LOCK_SHARED);
		}

		// read straight from the storage: a failed write must not have touched it,
		// whatever the view still holds a lock on
		[$storage, $internalPath] = $view->resolvePath($name);
		$this->assertEquals('original content', $storage->file_get_contents($internalPath));
		$this->assertEmpty($this->listPartFiles($view, ''), 'No stray part files');
	}

	public static function overwriteNameProvider(): array {
		return [
			'short name' => ['interrupted.txt'],
			// too long to keep in the part file name, so the part file is hashed
			'long name' => [str_repeat('a', 240) . '.txt'],
		];
	}

	public function testPutLockExpired(): void {
		$view = new View('/' . $this->user . '/files/');

		$path = 'test-locking.txt';
		$info = new \OC\Files\FileInfo(
			'/' . $this->user . '/files/' . $path,
			$this->getMockStorage(),
			null,
			[
				'permissions' => Constants::PERMISSION_ALL,
				'type' => FileInfo::TYPE_FILE,
				'checksum' => '',
			],
			null
		);

		$file = new File($view, $info);

		// don't lock before the PUT to simulate an expired shared lock
		$this->assertNotEmpty($file->put($this->getStream('test data')));

		// afterMethod unlocks
		$view->unlockFile($path, ILockingProvider::LOCK_SHARED);
	}

	/**
	 * @param array<string, string> $chunks chunk name => content
	 * @param bool $repairSizeOnRead whether getSize() drops $extraSize once the chunk was read, as File::get() does
	 * @return list<File&MockObject>
	 */
	private function createChunkNodes(View $view, array $chunks, InvocationOrder $getCalls, int $extraSize = 0, bool $repairSizeOnRead = false): array {
		$nodes = [];
		foreach ($chunks as $name => $content) {
			$path = 'chunks/' . $name;
			$view->file_put_contents($path, $content);
			$node = $this->getMockBuilder(File::class)
				->setConstructorArgs([$view, $view->getFileInfo($path)])
				->onlyMethods(['get', 'getSize'])
				->getMock();
			$state = new \stdClass();
			$state->read = false;
			$node->expects($getCalls)->method('get')->willReturnCallback(function () use ($view, $path, $state) {
				$state->read = true;
				return $view->fopen($path, 'rb');
			});
			$node->method('getSize')->willReturnCallback(fn () => strlen($content) + ($repairSizeOnRead && $state->read ? 0 : $extraSize));
			$nodes[] = $node;
		}
		return $nodes;
	}

	/**
	 * @param array<string, string> $server request server variables, e.g. HTTP_X_HASH
	 * @param string|null $expectedHeader response header the put must send
	 */
	private function putAssembly(View $view, array $nodes, array $server = [], ?string $expectedHeader = null): void {
		$info = new \OC\Files\FileInfo(
			'/' . $this->user . '/files/target/file.txt',
			$this->getMockStorage(),
			null,
			['permissions' => Constants::PERMISSION_ALL, 'type' => FileInfo::TYPE_FILE, 'checksum' => ''],
			null
		);
		$request = $server === [] ? null : new Request(['server' => $server], $this->requestId, $this->config, null);
		$file = $this->getMockBuilder(File::class)
			->setConstructorArgs([$view, $info, null, $request])
			->onlyMethods(['header'])
			->getMock();
		if ($expectedHeader !== null) {
			$file->expects($this->once())->method('header')->with($expectedHeader);
		}

		$view->lockFile('target/file.txt', ILockingProvider::LOCK_SHARED);
		try {
			$file->put(AssemblyStream::wrap($nodes));
		} finally {
			$view->unlockFile('target/file.txt', ILockingProvider::LOCK_SHARED);
		}
	}

	/**
	 * @return array<string, string> twelve chunks, so that natural and lexical order differ
	 */
	private function getChunks(): array {
		$chunks = [];
		foreach ([11, 2, 0, 10, 1, 9, 3, 8, 4, 7, 5, 6] as $i) {
			$chunks[(string)$i] = str_repeat(chr(ord('a') + $i), 100 + $i);
		}
		return $chunks;
	}

	private function getExpectedAssembly(array $chunks): string {
		ksort($chunks, SORT_NATURAL);
		return implode('', $chunks);
	}

	private function mountAssemblyStorages(IStorage $targetStorage, ?IStorage $chunkStorage = null): View {
		$this->registerMount($this->user, $chunkStorage ?? new Temporary([]), '/' . $this->user . '/files/chunks');
		$this->registerMount($this->user, $targetStorage, '/' . $this->user . '/files/target');
		$this->loginAsUser($this->user);
		return Filesystem::getView();
	}

	/**
	 * A temporary storage that reports itself as wrapped by $wrappedBy and whose fopen returns
	 * plain file streams ('plain'), userspace streams ('userspace') or false ('fail')
	 */
	private function createAssemblyStorage(?string $wrappedBy, string $streams): Temporary {
		$storage = $this->getMockBuilder(Temporary::class)
			->setConstructorArgs([[]])
			->onlyMethods(['instanceOfStorage', 'fopen'])
			->getMock();
		$storage->method('instanceOfStorage')
			->willReturnCallback(fn (string $class) => $class === $wrappedBy || is_a(Temporary::class, $class, true));
		$storage->method('fopen')
			->willReturnCallback(function (string $path, string $mode) use ($storage, $streams) {
				if ($streams === 'fail') {
					return false;
				}
				$stream = fopen($storage->getSourcePath($path), $mode);
				return $streams === 'userspace' ? CallbackWrapper::wrap($stream) : $stream;
			});
		return $storage;
	}

	public function testPutAssemblyUsesNativeStreams(): void {
		$view = $this->mountAssemblyStorages(new Temporary([]));
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->never());

		$this->putAssembly($view, $nodes);

		$this->assertSame($this->getExpectedAssembly($chunks), $view->file_get_contents('target/file.txt'));
		$this->assertEmpty($this->listPartFiles($view, 'target'));
		foreach (array_keys($chunks) as $name) {
			// throws if the shared lock taken while copying the chunk was not released
			$view->lockFile('chunks/' . $name, ILockingProvider::LOCK_EXCLUSIVE);
			$view->unlockFile('chunks/' . $name, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	public static function fallbackStorageProvider(): array {
		return [
			'encrypted target' => [Encryption::class, 'plain', null, false],
			'target that cannot be opened' => [null, 'fail', null, false],
			'existing target that cannot be opened' => [null, 'fail', null, true],
			'encrypted chunks' => [null, 'plain', Encryption::class, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'fallbackStorageProvider')]
	public function testPutAssemblyFallsBackToAssemblyStream(?string $targetWrappedBy, string $targetStreams, ?string $chunksWrappedBy, bool $targetExists): void {
		$targetStorage = $this->createAssemblyStorage($targetWrappedBy, $targetStreams);
		if ($targetExists) {
			$targetStorage->file_put_contents('file.txt', 'original');
		}
		$view = $this->mountAssemblyStorages($targetStorage, $this->createAssemblyStorage($chunksWrappedBy, 'plain'));
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->atLeastOnce());

		$this->putAssembly($view, $nodes);

		$this->assertSame($this->getExpectedAssembly($chunks), $view->file_get_contents('target/file.txt'));
	}

	public function testPutAssemblyNewTargetWithoutNativeHandleCopiesChunks(): void {
		// a new target has nothing to keep intact, so the chunks are copied through its wrapper
		$view = $this->mountAssemblyStorages($this->createAssemblyStorage(null, 'userspace'));
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->never());

		$this->putAssembly($view, $nodes);

		$this->assertSame($this->getExpectedAssembly($chunks), $view->file_get_contents('target/file.txt'));
	}

	public function testPutAssemblyMissingChunkPublishesNothing(): void {
		$view = $this->mountAssemblyStorages(new Temporary([]));
		$nodes = $this->createChunkNodes($view, $this->getChunks(), $this->never());
		$view->unlink('chunks/9');

		try {
			$this->putAssembly($view, $nodes);
			$this->fail('Expected ServiceUnavailable');
		} catch (ServiceUnavailable) {
		}

		$this->assertFalse($view->file_exists('target/file.txt'));
		$this->assertEmpty($this->listPartFiles($view, 'target'));
	}

	public function testPutAssemblyWithHashFallsBackToAssemblyStream(): void {
		$view = $this->mountAssemblyStorages(new Temporary([]));
		$chunks = $this->getChunks();
		$expected = $this->getExpectedAssembly($chunks);
		$nodes = $this->createChunkNodes($view, $chunks, $this->atLeastOnce());

		$this->putAssembly($view, $nodes, ['HTTP_X_HASH' => 'sha256'], 'X-Hash-SHA256: ' . hash('sha256', $expected));

		$this->assertSame($expected, $view->file_get_contents('target/file.txt'));
	}

	public function testPutAssemblyLockedChunkPublishesNothing(): void {
		$view = $this->mountAssemblyStorages(new Temporary([]));
		$nodes = $this->createChunkNodes($view, $this->getChunks(), $this->never());
		$view->lockFile('chunks/9', ILockingProvider::LOCK_EXCLUSIVE);

		try {
			$this->putAssembly($view, $nodes);
			$this->fail('Expected FileLocked');
		} catch (FileLocked) {
		} finally {
			$view->unlockFile('chunks/9', ILockingProvider::LOCK_EXCLUSIVE);
		}

		$this->assertFalse($view->file_exists('target/file.txt'));
		$this->assertEmpty($this->listPartFiles($view, 'target'));
	}

	public function testPutAssemblyFallsBackWhenNativeCopyFailsAfterPartialOutput(): void {
		$failAt = 0;
		$reads = 0;
		$chunkStorage = $this->getMockBuilder(Temporary::class)
			->setConstructorArgs([[]])
			->onlyMethods(['fopen'])
			->getMock();
		$chunkStorage->method('fopen')
			->willReturnCallback(function (string $path, string $mode) use ($chunkStorage, &$failAt, &$reads) {
				// View strips the 'b' flag, so the native copy and the assembly stream both open chunks with 'r'
				if ($failAt > 0 && $mode === 'r' && ++$reads === $failAt) {
					return fopen('failingread://chunk', 'r');
				}
				return fopen($chunkStorage->getSourcePath($path), $mode);
			});
		$view = $this->mountAssemblyStorages(new Temporary([]), $chunkStorage);
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->atLeastOnce());
		$failAt = 3;

		stream_wrapper_register('failingread', FailingReadStreamWrapper::class);
		try {
			$this->putAssembly($view, $nodes);
		} finally {
			stream_wrapper_unregister('failingread');
		}

		$this->assertGreaterThan(3, $reads, 'the assembly must be redone through the assembly stream after the failed native copy');
		$this->assertSame($this->getExpectedAssembly($chunks), $view->file_get_contents('target/file.txt'));
		$this->assertEmpty($this->listPartFiles($view, 'target'));
	}

	public function testPutAssemblyShortChunkPublishesNothing(): void {
		$view = $this->mountAssemblyStorages(new Temporary([]));
		// the cached size claims one byte more than the chunk holds on storage
		$nodes = $this->createChunkNodes($view, $this->getChunks(), $this->atLeastOnce(), 1);

		try {
			$this->putAssembly($view, $nodes);
			$this->fail('Expected a DAV exception');
		} catch (\Sabre\DAV\Exception $e) {
			$this->assertStringContainsString('shorter than expected', $e->getMessage());
		}

		$this->assertFalse($view->file_exists('target/file.txt'));
		$this->assertEmpty($this->listPartFiles($view, 'target'));
	}

	public function testPutAssemblyOverwriteUsesNativeStreams(): void {
		$view = $this->mountAssemblyStorages(new Temporary([]));
		// the overwrite is assembled in a part file that then replaces the target
		$chunks = $this->getChunks();
		$expected = $this->getExpectedAssembly($chunks);
		// longer than the new content, so a missing truncation leaves a tail
		$view->file_put_contents('target/file.txt', str_repeat('x', strlen($expected) * 2));
		$nodes = $this->createChunkNodes($view, $chunks, $this->never());

		$this->putAssembly($view, $nodes);

		$this->assertSame($expected, $view->file_get_contents('target/file.txt'));
	}

	public function testPutAssemblyInPlaceTargetUsesAssemblyStream(): void {
		// without create permission an existing target is written in place, which only the assembly stream does
		$storage = new Temporary([]);
		$storage->file_put_contents('file.txt', 'original');
		$view = $this->mountAssemblyStorages(new PermissionsMask(['storage' => $storage, 'mask' => Constants::PERMISSION_ALL & ~Constants::PERMISSION_CREATE]));
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->atLeastOnce());

		$this->putAssembly($view, $nodes);

		$this->assertSame($this->getExpectedAssembly($chunks), $storage->file_get_contents('file.txt'));
	}

	public function testPutAssemblyOverwriteRefusedByQuotaKeepsTarget(): void {
		$quota = new class(['storage' => new Temporary([]), 'quota' => 1_000_000]) extends Quota {
			public int $freeSpace = 1_000_000;

			public function free_space(string $path): int {
				return $this->freeSpace;
			}

			protected function shouldApplyQuota(string $path): bool {
				return true;
			}
		};
		$view = $this->mountAssemblyStorages($quota);
		$view->file_put_contents('target/file.txt', 'original');
		$nodes = $this->createChunkNodes($view, $this->getChunks(), $this->any());
		$quota->freeSpace = 0;

		try {
			$this->putAssembly($view, $nodes);
			$this->fail('Expected the quota to refuse the write');
		} catch (EntityTooLarge) {
		}

		// read through the storage: the failed put keeps its exclusive lock until the request ends
		$this->assertSame('original', $quota->file_get_contents('file.txt'));
	}

	public function testPutAssemblyIntoCreateOnlyShareUsesNativeStreams(): void {
		// a file drop share only grants creating files
		$storage = new Temporary([]);
		$view = $this->mountAssemblyStorages(new PermissionsMask(['storage' => $storage, 'mask' => Constants::PERMISSION_CREATE]));
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->never());

		$this->putAssembly($view, $nodes);

		$this->assertSame($this->getExpectedAssembly($chunks), $storage->file_get_contents('file.txt'));
	}

	public function testPutAssemblyUnreadableChunkPublishesNothing(): void {
		$view = $this->mountAssemblyStorages(
			new Temporary([]),
			new PermissionsMask(['storage' => new Temporary([]), 'mask' => Constants::PERMISSION_ALL & ~Constants::PERMISSION_READ]),
		);
		$nodes = $this->createChunkNodes($view, $this->getChunks(), $this->never());

		try {
			$this->putAssembly($view, $nodes);
			$this->fail('Expected NotFound');
		} catch (NotFound) {
		}

		$this->assertFalse($view->file_exists('target/file.txt'));
		$this->assertEmpty($this->listPartFiles($view, 'target'));
	}

	public static function oversizedChunkProvider(): array {
		return [
			'a middle chunk' => ['9'],
			'the last chunk' => ['11'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'oversizedChunkProvider')]
	public function testPutAssemblyChunkLongerThanItsSizePublishesNothing(string $name): void {
		$view = $this->mountAssemblyStorages(new Temporary([]));
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->any());
		// one byte more on storage than the size the assembly was started with
		$view->file_put_contents('chunks/' . $name, $chunks[$name] . 'X');

		try {
			$this->putAssembly($view, $nodes);
			$this->fail('Expected a DAV exception');
		} catch (\Sabre\DAV\Exception $e) {
			$this->assertStringContainsString('longer than expected', $e->getMessage());
		}

		$this->assertFalse($view->file_exists('target/file.txt'));
		$this->assertEmpty($this->listPartFiles($view, 'target'));
	}

	public static function failedOverwriteProvider(): array {
		return [
			'missing chunk' => ['missing'],
			'locked chunk' => ['locked'],
			'unreadable chunk' => ['unreadable'],
			'chunk shorter than its size' => ['short'],
			'chunk longer than its size' => ['long'],
			'chunk size repaired when it is read' => ['repaired'],
			'native copy failing, then the assembly stream' => ['fallback'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'failedOverwriteProvider')]
	public function testPutAssemblyFailureKeepsExistingTarget(string $failure): void {
		$failReads = false;
		$reads = 0;
		$chunkStorage = new Temporary([]);
		if ($failure === 'unreadable') {
			$chunkStorage = new PermissionsMask(['storage' => $chunkStorage, 'mask' => Constants::PERMISSION_ALL & ~Constants::PERMISSION_READ]);
		} elseif ($failure === 'fallback') {
			$chunkStorage = $this->getMockBuilder(Temporary::class)
				->setConstructorArgs([[]])
				->onlyMethods(['fopen'])
				->getMock();
			$chunkStorage->method('fopen')
				->willReturnCallback(function (string $path, string $mode) use ($chunkStorage, &$failReads, &$reads) {
					// the third chunk fails the native copy, after which no chunk opens for the assembly stream
					if ($failReads && $mode === 'r' && ++$reads >= 3) {
						return $reads === 3 ? fopen('failingread://chunk', 'r') : false;
					}
					return fopen($chunkStorage->getSourcePath($path), $mode);
				});
		}
		$view = $this->mountAssemblyStorages(new Temporary([]), $chunkStorage);
		$view->file_put_contents('target/file.txt', 'original');
		$etag = $view->getFileInfo('target/file.txt')->getEtag();
		$chunks = $this->getChunks();
		$nodes = $this->createChunkNodes($view, $chunks, $this->any(), in_array($failure, ['short', 'repaired'], true) ? 1 : 0, $failure === 'repaired');
		match ($failure) {
			'missing' => $view->unlink('chunks/9'),
			'locked' => $view->lockFile('chunks/9', ILockingProvider::LOCK_EXCLUSIVE),
			'long' => $view->file_put_contents('chunks/9', $chunks['9'] . 'X'),
			default => null,
		};
		$failReads = true;

		stream_wrapper_register('failingread', FailingReadStreamWrapper::class);
		try {
			$this->putAssembly($view, $nodes);
			$this->fail('Expected the assembly to fail');
		} catch (\Sabre\DAV\Exception) {
		} finally {
			stream_wrapper_unregister('failingread');
			if ($failure === 'locked') {
				$view->unlockFile('chunks/9', ILockingProvider::LOCK_EXCLUSIVE);
			}
		}

		// read through the storage: the failed put keeps its exclusive lock until the request ends
		[$targetStorage, $internalPath] = $view->resolvePath('target/file.txt');
		$this->assertSame('original', $targetStorage->file_get_contents($internalPath));
		$this->assertSame(strlen('original'), $view->getFileInfo('target/file.txt')->getSize());
		$this->assertSame($etag, $view->getFileInfo('target/file.txt')->getEtag());
		$this->assertEmpty($this->listPartFiles($view, 'target'));
	}
}
