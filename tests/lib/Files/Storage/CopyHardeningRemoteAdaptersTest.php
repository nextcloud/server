<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use Icewind\SMB\Exception\NotFoundException;
use Icewind\SMB\IAuth;
use Icewind\SMB\IFileInfo;
use Icewind\SMB\INotifyHandler;
use Icewind\SMB\IOptions;
use Icewind\SMB\IServer;
use Icewind\SMB\IShare;
use Icewind\SMB\ISystem;
use Icewind\SMB\Wrapped\Parser as SMBParser;
use Icewind\Streams\CallbackWrapper;
use Icewind\Streams\CountWrapper;
use Icewind\Streams\Wrapper;
use OC\Files\Storage\CommonTest;
use OC\Files\Storage\Wrapper\Jail as StorageJail;
use OC\Files\Storage\Wrapper\Wrapper as StorageWrapper;
use OCA\Files_External\Lib\Storage\FTP;
use OCA\Files_External\Lib\Storage\FtpConnection;
use OCA\Files_External\Lib\Storage\NativeSmbWriteCallback;
use OCA\Files_External\Lib\Storage\SMB;
use OCP\Files\Storage\IWriteStreamStorage;
use OCP\ITempManager;
use OCP\Server;
use Test\TestCase;

if (!class_exists(CallbackWrapper::class)) {
	// the shipped adapter dependencies, as production loads them from
	// the 3rdparty bundle
	require_once __DIR__ . '/../../../../3rdparty/autoload.php';
}

/**
 * In-memory FTP transport: the real FTP storage methods run against this
 * fake connection, so the network is replaced while every behaviour of
 * the adapter itself stays real.
 */
class FakeFtpConnection extends FtpConnection {
	/** @var array<string, array{content: string, mtime: int}> */
	public array $files = [];

	/** @var array<string, true> */
	private array $dirs = [];

	public ?string $lieSizeOn = null;
	public ?string $failGetOn = null;
	/** uploads to this path fail the next $failPutTimes times */
	public ?string $failPutOn = null;
	public int $failPutTimes = 1;
	/** snapshot uploads fail the next $failSnapshotPutTimes times */
	public bool $failSnapshotPut = false;
	public int $failSnapshotPutTimes = 1;
	/** bytes the server keeps when an upload fails (partial delivery) */
	public int $failKeepBytes = 1;
	/** keep the full length while still reporting the upload as failed */
	public bool $failFullLength = false;
	/** int|float injected into the transport read counter once the upload has consumed the stream */
	public int|float|null $injectReadCount = null;

	public function __construct() {
		// the transport is faked; the parent constructor would dial a server
		$this->dirs['/'] = true;
	}

	#[\Override]
	public function __destruct() {
		// the parent destructor would close a connection never opened
	}

	private function norm(string $path): string {
		$path = rtrim($path, '/');
		while (str_starts_with($path, '//')) {
			$path = substr($path, 1);
		}
		if ($path === '' || $path === '/' || $path === '.' || $path === '/.') {
			return '/';
		}
		if (!str_starts_with($path, '/')) {
			$path = '/' . $path;
		}
		return $path;
	}

	public function seed(string $path, string $content): void {
		$this->files[$this->norm($path)] = ['content' => $content, 'mtime' => 1];
	}

	#[\Override]
	public function setUtf8Mode(): bool {
		return true;
	}

	#[\Override]
	public function fput(string $path, $handle) {
		$data = (string)stream_get_contents($handle);
		if ($this->injectReadCount !== null) {
			$this->injectCountCounter($handle, 'readCount', $this->injectReadCount);
		}
		$norm = $this->norm($path);
		if ($this->takesPutFailure($norm)) {
			$kept = $this->failFullLength ? $data : substr($data, 0, $this->failKeepBytes);
			$this->files[$norm] = ['content' => $kept, 'mtime' => 1];
			return false;
		}
		$this->files[$norm] = ['content' => $data, 'mtime' => 1];
		return true;
	}

	private function takesPutFailure(string $norm): bool {
		if ($this->failPutOn !== null && $norm === $this->norm($this->failPutOn) && $this->failPutTimes > 0) {
			$this->failPutTimes--;
			return true;
		}
		if ($this->failSnapshotPut && str_ends_with($norm, '.snapshot') && $this->failSnapshotPutTimes > 0) {
			$this->failSnapshotPutTimes--;
			return true;
		}
		return false;
	}

	private function injectCountCounter($handle, string $field, int|float $value): void {
		$wrapper = stream_get_meta_data($handle)['wrapper_data'] ?? null;
		if (is_array($wrapper)) {
			$wrapper = $wrapper[0] ?? null;
		}
		if ($wrapper instanceof CountWrapper) {
			(new \ReflectionProperty(CountWrapper::class, $field))->setValue($wrapper, $value);
			return;
		}
		throw new \RuntimeException('no counting wrapper around the transport handle');
	}

	#[\Override]
	public function fget($handle, string $path) {
		$file = $this->files[$this->norm($path)] ?? null;
		if ($file === null || ($this->failGetOn !== null && $this->norm($path) === $this->norm($this->failGetOn))) {
			return false;
		}
		return fwrite($handle, $file['content']) !== false;
	}

	#[\Override]
	public function mkdir(string $path) {
		$this->dirs[$this->norm($path)] = true;
		return true;
	}

	#[\Override]
	public function chdir(string $path) {
		return isset($this->dirs[$this->norm($path)]);
	}

	#[\Override]
	public function delete(string $path) {
		unset($this->files[$this->norm($path)]);
		return true;
	}

	#[\Override]
	public function rmdir(string $path) {
		unset($this->dirs[$this->norm($path)]);
		return true;
	}

	#[\Override]
	public function rename(string $source, string $target) {
		$source = $this->norm($source);
		$target = $this->norm($target);
		if (!isset($this->files[$source])) {
			return false;
		}
		$this->files[$target] = $this->files[$source];
		unset($this->files[$source]);
		return true;
	}

	#[\Override]
	public function mdtm(string $path): int {
		return isset($this->files[$this->norm($path)]) ? 1 : -1;
	}

	#[\Override]
	public function size(string $path) {
		$path = $this->norm($path);
		if (!isset($this->files[$path])) {
			return -1;
		}
		$size = strlen($this->files[$path]['content']);
		if ($this->lieSizeOn !== null && $this->norm($this->lieSizeOn) === $path) {
			$size++;
		}
		return $size;
	}

	#[\Override]
	public function systype() {
		return 'UNIX';
	}

	#[\Override]
	public function nlist(string $path) {
		$dir = $this->norm($path);
		$out = [];
		foreach (array_keys($this->files) as $file) {
			if (dirname($file) === $dir || ($dir === '/' && !str_contains(substr($file, 1), '/'))) {
				$out[] = basename($file);
			}
		}
		return $out;
	}

	#[\Override]
	public function mlsd(string $path) {
		$dir = $this->norm($path);
		if (!isset($this->dirs[$dir])) {
			return false;
		}
		$out = [['name' => $dir, 'type' => 'cdir', 'modify' => date('YmdHis', 1)]];
		foreach ($this->files as $file => $data) {
			if (dirname($file) === $dir || ($dir === '/' && !str_contains(substr($file, 1), '/'))) {
				$out[] = ['name' => basename($file), 'type' => 'file', 'modify' => date('YmdHis', $data['mtime'])];
			}
		}
		return $out;
	}
}

/**
 * Real FTP storage against the fake transport, with an optional one-shot
 * lie of file_exists for the exists-check race of the copy.
 */
class HardeningFtpStorage extends FTP {
	public FakeFtpConnection $connection;
	public ?string $racePath = null;
	private int $raceCalls = 0;

	public function __construct(array $parameters) {
		parent::__construct($parameters);
	}

	public function setConnection(FakeFtpConnection $connection): void {
		$this->connection = $connection;
	}

	protected function getConnection(): FtpConnection {
		return $this->connection;
	}

	#[\Override]
	public function file_exists(string $path): bool {
		if ($path === $this->racePath) {
			$this->raceCalls++;
			if ($this->raceCalls === 1) {
				// the state between the exists check of the copy and the
				// write open: the file is really there, the check just
				// cannot see it yet
				return false;
			}
		}
		return parent::file_exists($path);
	}
}

class FakeSmbFileInfo implements IFileInfo {
	public function __construct(
		private string $path,
		private int $size,
		private int $mtime,
		private bool $directory = false,
	) {
	}

	public function getPath(): string {
		return $this->path;
	}

	public function getName(): string {
		return basename(rtrim($this->path, '/'));
	}

	public function getSize(): int {
		return $this->size;
	}

	public function getMTime(): int {
		return $this->mtime;
	}

	public function isDirectory(): bool {
		return $this->directory;
	}

	public function isReadOnly(): bool {
		return false;
	}

	public function isHidden(): bool {
		return false;
	}

	public function isSystem(): bool {
		return false;
	}

	public function isArchived(): bool {
		return false;
	}

	public function getAcls(): array {
		return [];
	}
}

class FakeSmbShare implements IShare {
	/** @var array<string, array{content: string, mtime: int}> */
	public array $files = [];

	/** @var array<string, true> */
	private array $dirs = [];

	public ?string $lieSizeOn = null;
	/** uploads to this path fail the next $failPutTimes times */
	public ?string $failPutOn = null;
	public int $failPutTimes = 1;
	/** bytes the server keeps when an upload fails (partial delivery) */
	public int $failKeepBytes = 1;
	/** stat size every file reports while set: an int outside the int range mimics the 32-bit wrap */
	public ?int $lieStatSize = null;
	/** write-stream uploads to this path underdeliver the next $failWriteTimes times */
	public ?string $failWriteOn = null;
	public int $failWriteTimes = 1;
	/** snapshot write-stream uploads underdeliver the next $failSnapshotWriteTimes times */
	public bool $failSnapshotWrite = false;
	public int $failSnapshotWriteTimes = 1;
	/** bytes the server keeps when a write-stream upload underdelivers */
	public int $failWriteKeepBytes = 1;
	/** keep the full length while the stream still loses the delivery signal */
	public bool $failWriteFullLength = false;

	public function __construct() {
		$this->dirs['/'] = true;
	}

	private function norm(string $path): string {
		$path = rtrim($path, '/');
		if ($path === '' || $path === '/' || $path === '.') {
			return '/';
		}
		if (!str_starts_with($path, '/')) {
			$path = '/' . $path;
		}
		return $path;
	}

	public function seed(string $path, string $content): void {
		$this->files[$this->norm($path)] = ['content' => $content, 'mtime' => 1];
	}

	private function info(string $path): FakeSmbFileInfo {
		$path = $this->norm($path);
		if (isset($this->files[$path])) {
			$size = $this->lieStatSize ?? strlen($this->files[$path]['content']);
			if ($this->lieSizeOn !== null && $this->norm($this->lieSizeOn) === $path) {
				$size++;
			}
			return new FakeSmbFileInfo($path, $size, $this->files[$path]['mtime']);
		}
		if (isset($this->dirs[$path])) {
			return new FakeSmbFileInfo($path, 0, 1, true);
		}
		throw new NotFoundException($path . ' not found');
	}

	public function getName(): string {
		return 'fake';
	}

	public function get(string $source, string $target): bool {
		$file = $this->files[$this->norm($source)] ?? null;
		if ($file === null) {
			return false;
		}
		return file_put_contents($target, $file['content']) !== false;
	}

	public function put(string $source, string $target): bool {
		$data = (string)file_get_contents($source);
		$norm = $this->norm($target);
		if ($this->failPutOn !== null && $norm === $this->norm($this->failPutOn) && $this->failPutTimes > 0) {
			$this->failPutTimes--;
			$kept = substr($data, 0, $this->failKeepBytes);
			$this->files[$norm] = ['content' => $kept, 'mtime' => 1];
			return false;
		}
		$this->files[$norm] = ['content' => $data, 'mtime' => 1];
		return true;
	}

	public function read(string $source) {
		$file = $this->files[$this->norm($source)] ?? null;
		if ($file === null) {
			throw new NotFoundException($source . ' not found');
		}
		return fopen('data://text/plain,' . rawurlencode($file['content']), 'rb');
	}

	public function write(string $target) {
		$tmpFile = Server::get(ITempManager::class)->getTemporaryFile();
		if ($tmpFile === false) {
			throw new \RuntimeException('no temporary file available');
		}
		$inner = fopen($tmpFile, 'wb');
		if ($inner === false) {
			throw new \RuntimeException('no temporary stream available');
		}
		$path = $this->norm($target);
		// like the real share streams, the upload happens on close and its
		// failure surfaces only as a short file on the server: the close
		// result carrying the failure is swallowed by the stream layer
		return CallbackWrapper::wrap($inner, null, null, function () use ($tmpFile, $path): void {
			$data = (string)file_get_contents($tmpFile);
			if ($this->takesWriteFailure($path)) {
				$data = $this->failWriteFullLength ? $data : substr($data, 0, $this->failWriteKeepBytes);
			}
			$this->files[$path] = ['content' => $data, 'mtime' => 1];
			@unlink($tmpFile);
		});
	}

	private function takesWriteFailure(string $norm): bool {
		if ($this->failWriteOn !== null && $norm === $this->norm($this->failWriteOn) && $this->failWriteTimes > 0) {
			$this->failWriteTimes--;
			return true;
		}
		if ($this->failSnapshotWrite && str_ends_with($norm, '.snapshot') && $this->failSnapshotWriteTimes > 0) {
			$this->failSnapshotWriteTimes--;
			return true;
		}
		return false;
	}

	public function append(string $target) {
		throw new \Exception('not supported by the fake');
	}

	public function rename(string $from, string $to): bool {
		$from = $this->norm($from);
		$to = $this->norm($to);
		if (!isset($this->files[$from])) {
			return false;
		}
		$this->files[$to] = $this->files[$from];
		unset($this->files[$from]);
		return true;
	}

	public function del(string $path): bool {
		unset($this->files[$this->norm($path)]);
		return true;
	}

	public function dir(string $path): array {
		$dir = $this->norm($path);
		$out = [];
		foreach ($this->files as $file => $data) {
			if (dirname($file) === $dir) {
				$out[] = new FakeSmbFileInfo($file, strlen($data['content']), $data['mtime']);
			}
		}
		return $out;
	}

	public function stat(string $path): IFileInfo {
		return $this->info($path);
	}

	public function mkdir(string $path): bool {
		$this->dirs[$this->norm($path)] = true;
		return true;
	}

	public function rmdir(string $path): bool {
		unset($this->dirs[$this->norm($path)]);
		return true;
	}

	public function setMode(string $path, int $mode) {
		return null;
	}

	public function notify(string $path) {
		throw new \Exception('not supported by the fake');
	}

	public function getServer(): IServer {
		throw new \Exception('not supported by the fake');
	}
}

class SmbStreamWithoutFlush extends CallbackWrapper {
	#[\Override]
	public function stream_flush(): bool {
		return false;
	}
}

class FakeSmbAuth implements IAuth {
	public function getUsername(): ?string {
		return 'fake';
	}

	public function getWorkgroup(): ?string {
		return null;
	}

	public function getPassword(): ?string {
		return null;
	}

	public function getExtraCommandLineArguments(): string {
		return '';
	}

	public function setExtraSmbClientOptions($smbClientState): void {
	}
}

class FakeSmbSystem implements ISystem {
	public function getFD(int $num): string {
		return '';
	}

	public function getSmbclientPath(): ?string {
		return null;
	}

	public function getNetPath(): ?string {
		return null;
	}

	public function getSmbcAclsPath(): ?string {
		return null;
	}

	public function getStdBufPath(): ?string {
		return null;
	}

	public function getDatePath(): ?string {
		return null;
	}

	public function libSmbclientAvailable(): bool {
		return false;
	}
}

class FakeSmbOptions implements IOptions {
	public function __construct(
		private int $timeout = 20,
		private ?string $minProtocol = null,
		private ?string $maxProtocol = null,
	) {
	}

	public function getTimeout(): int {
		return $this->timeout;
	}

	public function getMinProtocol(): ?string {
		return $this->minProtocol;
	}

	public function getMaxProtocol(): ?string {
		return $this->maxProtocol;
	}
}

class FakeSmbServer implements IServer {
	public function getAuth(): IAuth {
		return new FakeSmbAuth();
	}

	public function getHost(): string {
		return 'fake';
	}

	public function listShares(): array {
		return [];
	}

	public function getShare(string $name): IShare {
		throw new \Exception('not supported by the fake');
	}

	public function getTimeZone(): string {
		return 'UTC';
	}

	public function getSystem(): ISystem {
		return new FakeSmbSystem();
	}

	public function getOptions(): IOptions {
		return new FakeSmbOptions();
	}

	public static function available(ISystem $system): bool {
		return true;
	}
}

class FakeSmbNotifyHandler implements INotifyHandler {
	public function getChanges(): array {
		return [];
	}

	public function listen(callable $callback): void {
	}

	public function stop(): void {
	}
}

/**
 * Real SMB storage against the fake share, with an optional one-shot lie
 * of file_exists for the exists-check race of the copy.
 */
class HardeningSmbStorage extends SMB {
	public ?string $racePath = null;
	private int $raceCalls = 0;

	public function setFakes(IShare $share, IServer $server): void {
		$class = new \ReflectionClass(SMB::class);
		foreach ([
			'share' => $share,
			'server' => $server,
			'root' => '/',
			'statCache' => new \OCP\Cache\CappedMemoryCache(),
			'logger' => new \Psr\Log\NullLogger(),
			'showHidden' => false,
			'caseSensitive' => true,
			'checkAcl' => false,
		] as $name => $value) {
			$prop = $class->getProperty($name);
			$prop->setValue($this, $value);
		}
	}

	#[\Override]
	public function file_exists(string $path): bool {
		if ($path === $this->racePath) {
			$this->raceCalls++;
			if ($this->raceCalls === 1) {
				return false;
			}
		}
		return parent::file_exists($path);
	}
}

#[\PHPUnit\Framework\Attributes\Group('DB')]
class CopyHardeningRemoteAdaptersTest extends TestCase {
	/**
	 * Runs the copy action and returns its RuntimeException, or null when
	 * it completed without one: a try that fails on success cannot use
	 * $this->fail() under a RuntimeException catch, because PHPUnit's
	 * AssertionFailedError is itself a RuntimeException subclass and the
	 * failure would be swallowed.
	 */
	private function caughtCopyFailure(callable $action): ?\RuntimeException {
		try {
			$action();
		} catch (\RuntimeException $e) {
			return $e;
		}
		return null;
	}

	private function buildFtp(): HardeningFtpStorage {
		$storage = new HardeningFtpStorage(['host' => 'fake', 'user' => 'fake', 'password' => 'fake']);
		$storage->setConnection(new FakeFtpConnection());
		return $storage;
	}

	private function buildSmb(FakeSmbShare $share): SMB {
		/** @var HardeningSmbStorage $storage */
		$storage = (new \ReflectionClass(HardeningSmbStorage::class))->newInstanceWithoutConstructor();
		$storage->setFakes($share, new FakeSmbServer());
		return $storage;
	}

	/**
	 * The SMB write path wraps the share stream in a counting wrapper and
	 * the counter in a callback wrapper: the counter instance is reached
	 * through the wrapped source stream.
	 */
	private function injectWrittenCounter($stream, int|float $value): void {
		$wrapper = stream_get_meta_data($stream)['wrapper_data'] ?? null;
		if (is_array($wrapper)) {
			$wrapper = $wrapper[0] ?? null;
		}
		if ($wrapper instanceof Wrapper && !($wrapper instanceof CountWrapper)) {
			$source = (new \ReflectionProperty(Wrapper::class, 'source'))->getValue($wrapper);
			$inner = stream_get_meta_data($source)['wrapper_data'] ?? null;
			if (is_array($inner)) {
				$inner = $inner[0] ?? null;
			}
			$wrapper = $inner;
		}
		if ($wrapper instanceof CountWrapper) {
			(new \ReflectionProperty(CountWrapper::class, 'writeCount'))->setValue($wrapper, $value);
			return;
		}
		throw new \RuntimeException('no counting wrapper around the write stream');
	}

	// ---------- FTP ----------

	public function testFtpCopyFreshTargetSucceedsWithExactBytes(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');

		// the adapter cannot create exclusively (its 'x' emulation fails
		// with an error), so the copy must fall back to the plain open
		// and succeed like it always did
		$this->assertTrue($storage->copy('src.bin', 'fresh.bin'));
		$this->assertSame('NEW', $storage->connection->files['/fresh.bin']['content']);
		$this->assertSame(['/src.bin', '/fresh.bin'], array_keys($storage->connection->files));
	}

	public function testFtpCopyReplaceExistingTargetSucceeds(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->seed('dst.bin', 'OLD');

		$this->assertTrue($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('NEW', $storage->connection->files['/dst.bin']['content']);
		// the snapshot sibling is cleaned up after the successful replace
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($storage->connection->files));
	}

	public function testFtpCopyReplaceRestoresOldBytesWhenSizeLies(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->seed('dst.bin', 'OLD');
		$storage->connection->lieSizeOn = 'src.bin';

		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->connection->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($storage->connection->files));
	}

	public function testFtpCopyRacingForeignTargetStaysIntact(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->seed('dst.bin', 'FOREIGN');
		$storage->racePath = 'dst.bin';

		// the file raced into the name between the exists check and the
		// write open: the failed exclusive create sees it through the
		// honest re-stat, so the copy refuses instead of truncating it
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('FOREIGN', $storage->connection->files['/dst.bin']['content']);
	}

	public function testFtpCopyUnreadableSourceKeepsTarget(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->seed('dst.bin', 'OLD');
		$storage->connection->failGetOn = 'src.bin';

		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->connection->files['/dst.bin']['content']);
	}

	public function testFtpCopyFreshTargetFailsWhenTransportReportsFalse(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->failPutOn = 'fresh.bin';

		// the transport consumed the whole source, delivered only a prefix
		// and reported the upload as failed: a false success here is the
		// silent truncation the copy hardening exists to prevent
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'fresh.bin'));
		$this->assertNotNull($thrown, 'copy succeeded on a transport that reported failure');
		$this->assertSame('N', $storage->connection->files['/fresh.bin']['content']);
		$this->assertSame('NEW', $storage->connection->files['/src.bin']['content']);
	}

	public function testFtpCopyReplaceFailsWhenTransportReportsFalse(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->seed('dst.bin', 'OLD');
		$storage->connection->failPutOn = 'dst.bin';

		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'copy succeeded on a transport that reported failure');
		// the snapshot write succeeded and the upload failure happened
		// once: the rollback puts the exact old bytes back before the
		// failure travels on
		$this->assertSame('OLD', $storage->connection->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($storage->connection->files));
	}

	public function testFtpCopyReplaceWithFullLengthTransportFalseIsNotASuccess(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->seed('dst.bin', 'OLD');
		$storage->connection->failPutOn = 'dst.bin';
		$storage->connection->failFullLength = true;

		// the server holds every byte and the transport still reports
		// failure: the local byte count cannot see the delivery, the
		// transport result is the only truth
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'copy succeeded on a transport that reported failure');
		$this->assertSame('OLD', $storage->connection->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($storage->connection->files));
	}

	public function testFtpCopyReplaceKeepsTargetWhenSnapshotTransportFails(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->seed('dst.bin', 'OLD');
		$storage->connection->failSnapshotPut = true;
		$storage->connection->lieSizeOn = 'src.bin';

		// a snapshot the transport did not fully deliver can never back a
		// replacement that truncates the target: the copy refuses with the
		// target untouched and no journal entry may promise the old bytes
		// are preserved in a snapshot that never held them
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'copy succeeded with a failed snapshot upload');
		$this->assertSame('OLD', $storage->connection->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($storage->connection->files));
	}

	// ---------- SMB ----------

	public function testSmbCopyFreshTargetSucceedsWithExactBytes(): void {
		$share = new FakeSmbShare();
		$share->seed('src.bin', 'NEW');
		$storage = $this->buildSmb($share);

		$this->assertTrue($storage->copy('src.bin', 'fresh.bin'));
		$this->assertSame('NEW', $share->files['/fresh.bin']['content']);
		$this->assertSame(['/src.bin', '/fresh.bin'], array_keys($share->files));
	}

	public function testSmbCopyReplaceExistingTargetSucceeds(): void {
		$share = new FakeSmbShare();
		$share->seed('src.bin', 'NEW');
		$share->seed('dst.bin', 'OLD');
		$storage = $this->buildSmb($share);

		$this->assertTrue($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('NEW', $share->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($share->files));
	}

	public function testNativeSmbWriteChecksDeliveryOnClose(): void {
		$source = fopen('php://temp', 'w+b');
		$this->assertIsResource($source);
		$delivered = '';
		$native = SmbStreamWithoutFlush::wrap($source, preClose: static function ($stream) use (&$delivered): void {
			rewind($stream);
			$delivered = stream_get_contents($stream);
		});
		$this->assertIsResource($native);
		$this->assertFalse(fflush($native));

		$checked = false;
		$stream = NativeSmbWriteCallback::wrap($native, close: function () use (&$checked, &$delivered): void {
			$this->assertSame('new content', $delivered);
			$checked = true;
		});
		$this->assertIsResource($stream);
		$this->assertSame(11, fwrite($stream, 'new content'));
		$this->assertTrue(fflush($stream));
		$this->assertFalse($checked);
		$this->assertTrue(fclose($stream));
		$this->assertTrue($checked);
	}

	public function testSmbCopyReplaceRestoresOldBytesWhenSizeLies(): void {
		$share = new FakeSmbShare();
		$share->seed('src.bin', 'NEW');
		$share->seed('dst.bin', 'OLD');
		$share->lieSizeOn = 'src.bin';
		$storage = $this->buildSmb($share);

		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $share->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($share->files));
	}

	public function testSmbCopyRacingForeignTargetStaysIntact(): void {
		$share = new FakeSmbShare();
		$share->seed('src.bin', 'NEW');
		$share->seed('dst.bin', 'FOREIGN');
		$storage = $this->buildSmb($share);
		$storage->racePath = 'dst.bin';

		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('FOREIGN', $share->files['/dst.bin']['content']);
	}

	public function testSmbCopyUnreadableSourceKeepsTarget(): void {
		$share = new FakeSmbShare();
		$share->seed('dst.bin', 'OLD');
		$storage = $this->buildSmb($share);

		// the source does not exist at all: the read open fails before
		// the target is touched
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $share->files['/dst.bin']['content']);
	}

	public function testSmbAppendUploadReportsTransportFailure(): void {
		$share = new FakeSmbShare();
		$share->seed('dst.bin', 'OLD');
		$storage = $this->buildSmb($share);
		$share->failPutOn = 'dst.bin';

		// the emulated modes upload through put(): a transport that consumed
		// the whole local stream and still reported failure must not pass
		// for a write that merely buffered its bytes
		$stream = $storage->fopen('dst.bin', 'a');
		$this->assertNotFalse($stream);
		fwrite($stream, 'NEW');
		$thrown = $this->caughtCopyFailure(fn () => fclose($stream));
		$this->assertNotNull($thrown, 'the failed upload must not pass for a success');
		$this->assertSame('O', $share->files['/dst.bin']['content']);
	}

	public function testSmbCopyFreshTargetFailsWhenWriteUnderdelivers(): void {
		$share = new FakeSmbShare();
		$share->seed('src.bin', 'NEW');
		$storage = $this->buildSmb($share);
		$share->failWriteOn = 'fresh.bin';

		// the write stream of the share loses its delivery failure in the
		// close result the stream layer ignores: only the file size on the
		// server can prove how many bytes really arrived
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'fresh.bin'));
		$this->assertNotNull($thrown, 'copy succeeded on an underdelivering write stream');
		$this->assertSame('N', $share->files['/fresh.bin']['content']);
		$this->assertSame('NEW', $share->files['/src.bin']['content']);
	}

	public function testSmbCopyReplaceFailsWhenWriteUnderdelivers(): void {
		$share = new FakeSmbShare();
		$share->seed('src.bin', 'NEW');
		$share->seed('dst.bin', 'OLD');
		$storage = $this->buildSmb($share);
		$share->failWriteOn = 'dst.bin';

		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'copy succeeded on an underdelivering write stream');
		// the snapshot write delivered in full and the restore write is the
		// next open of the target, so the exact old bytes go back
		$this->assertSame('OLD', $share->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($share->files));
	}

	public function testSmbCopyReplaceKeepsTargetWhenSnapshotWriteUnderdelivers(): void {
		$share = new FakeSmbShare();
		$share->seed('src.bin', 'NEW');
		$share->seed('dst.bin', 'OLD');
		$storage = $this->buildSmb($share);
		$share->failSnapshotWrite = true;
		// the first snapshot-path write is the zero-byte claim create, its
		// underdelivery is invisible at zero bytes; the meaningful upload
		// of the snapshot content is the second one
		$share->failSnapshotWriteTimes = 2;
		$share->lieSizeOn = 'src.bin';

		// a snapshot the server only partially holds can never back a
		// replacement that truncates the target: the copy refuses with the
		// target untouched, and no report may promise the old bytes are
		// preserved in a snapshot that never held them
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'copy succeeded with an underdelivering snapshot write');
		$this->assertSame('OLD', $share->files['/dst.bin']['content']);
		$this->assertSame(['/src.bin', '/dst.bin'], array_keys($share->files));
	}

	// ---------- 2 GiB counter boundaries ----------

	public function testFtpWriteStreamReturnsTheFloatCounterBeyondTheIntRange(): void {
		$storage = $this->buildFtp();
		$storage->connection->injectReadCount = 2147483648.0;
		$source = fopen('php://memory', 'wb+');
		fwrite($source, 'A');
		rewind($source);

		// on 32-bit PHP a byte counter past the int range becomes a float:
		// the transport consumed the whole stream and delivered every byte,
		// so the byte count comes back as the float it factually is
		$written = $storage->writeStream('fresh.bin', $source);
		$this->assertSame(2147483648.0, $written);
		$this->assertSame('A', $storage->connection->files['/fresh.bin']['content']);
	}

	public function testFtpWriteStreamReturnsTheIntCounterAtTheIntBoundary(): void {
		$storage = $this->buildFtp();
		$storage->connection->injectReadCount = 2147483647;
		$source = fopen('php://memory', 'wb+');
		fwrite($source, 'A');
		rewind($source);

		// the boundary inside the int range stays an int
		$written = $storage->writeStream('fresh.bin', $source);
		$this->assertSame(2147483647, $written);
		$this->assertSame('A', $storage->connection->files['/fresh.bin']['content']);
	}

	public function testFtpWriteStreamUnderdeliveryFailsWithAFloatCounter(): void {
		$storage = $this->buildFtp();
		$storage->connection->failPutOn = 'fresh.bin';
		$storage->connection->injectReadCount = 2147483649.0;
		$source = fopen('php://memory', 'wb+');
		fwrite($source, 'A');
		rewind($source);

		$thrown = $this->caughtCopyFailure(fn () => $storage->writeStream('fresh.bin', $source));
		$this->assertNotNull($thrown, 'the failed upload must not pass for a success');
		$this->assertNotInstanceOf(\TypeError::class, $thrown);
		$this->assertStringContainsString('Failed to write stream to fresh.bin', $thrown->getMessage());
		$this->assertSame('A', $storage->connection->files['/fresh.bin']['content']);
	}

	public function testFtpCopySurvivesAFloatTransportCounter(): void {
		$storage = $this->buildFtp();
		$storage->connection->seed('src.bin', 'NEW');
		$storage->connection->injectReadCount = 2147483648.0;

		// the plain-open fresh copy uploads through writeStream: a float
		// counter must end the upload, not kill it with a type error
		$this->assertTrue($storage->copy('src.bin', 'fresh.bin'));
		$this->assertSame('NEW', $storage->connection->files['/fresh.bin']['content']);
	}

	public function testSmbWriteStreamFloatCounterUnderdeliveryIsNotATypeError(): void {
		$share = new FakeSmbShare();
		$storage = $this->buildSmb($share);
		$stream = $storage->fopen('dst.bin', 'w');
		$this->assertNotFalse($stream);
		fwrite($stream, 'XY');
		$this->injectWrittenCounter($stream, 2147483648.0);
		$share->lieStatSize = 2147483647;

		// on 64-bit PHP an int-max server size is exact, so a server size
		// below the accepted count stays a real failure instead of a type
		// error raised before the check even runs; the 32-bit saturation of
		// the same reading is proven by the i386 harness
		$thrown = $this->caughtCopyFailure(fn () => fclose($stream));
		$this->assertNotNull($thrown, 'the short delivery must not pass for a success');
		$this->assertNotInstanceOf(\TypeError::class, $thrown);
		$this->assertStringContainsString('server holds 2147483647', $thrown->getMessage());
		$this->assertSame('XY', $share->files['/dst.bin']['content']);
	}

	public function testSmbWriteStreamFloatCounterWithWrappedServerSizeStaysSilent(): void {
		$share = new FakeSmbShare();
		$storage = $this->buildSmb($share);
		$stream = $storage->fopen('dst.bin', 'w');
		$this->assertNotFalse($stream);
		fwrite($stream, 'XY');
		$this->injectWrittenCounter($stream, 2147483648.0);
		$share->lieStatSize = -2147483648;

		// a server size beyond the int range reports itself as a negative
		// int on 32-bit PHP: the check cannot compare it and stays silent
		// instead of failing the honest upload
		fclose($stream);
		$this->assertSame('XY', $share->files['/dst.bin']['content']);
	}

	public function testSmbWriteStreamIntCounterAtTheBoundaryStillMatches(): void {
		$share = new FakeSmbShare();
		$storage = $this->buildSmb($share);
		$stream = $storage->fopen('dst.bin', 'w');
		$this->assertNotFalse($stream);
		fwrite($stream, 'XY');
		$this->injectWrittenCounter($stream, 2147483647);
		$share->lieStatSize = 2147483647;

		// the boundary inside the int range keeps the exact comparison
		fclose($stream);
		$this->assertSame('XY', $share->files['/dst.bin']['content']);
	}

	public function testSmbWriteStreamFloatCounterWithAnExactSmallServerSizeStillFails(): void {
		$share = new FakeSmbShare();
		$storage = $this->buildSmb($share);
		$stream = $storage->fopen('dst.bin', 'w');
		$this->assertNotFalse($stream);
		fwrite($stream, 'XY');
		$this->injectWrittenCounter($stream, 2147483648.0);
		$share->lieStatSize = 5;

		// a float accepted count against a provable small server size: the
		// numeric comparison stays a real failure (this count is inside
		// the int range on 64-bit PHP; on 32-bit the same pair stays
		// silent, because every in-range reading may be a wrap artifact
		// of the delivered size — proven by the i386 harness)
		$thrown = $this->caughtCopyFailure(fn () => fclose($stream));
		$this->assertNotNull($thrown, 'the short delivery must not pass for a success');
		$this->assertNotInstanceOf(\TypeError::class, $thrown);
		$this->assertStringContainsString('server holds 5 of 2147483648', $thrown->getMessage());
	}

	// ---------- smbclient size parsing ----------

	public function testSmbParseStatKeepsTheExactSizeWithinTheIntRange(): void {
		$parser = new SMBParser('UTC');
		$stat = $parser->parseStat([
			'attributes: A (20)',
			'write_time: now',
			'stream: [::$DATA] 2684354560 bytes',
		]);

		// the decimal size text comes through exact wherever int holds it;
		// on 32-bit PHP the (int) cast saturates sizes beyond the int range
		// to PHP_INT_MAX, which the 32-bit harness proves against this very
		// parser — the delivery check treats such a value as unprovable
		$this->assertSame(2684354560, $stat['size']);
	}

	// ---------- wrapper transit of the extended return type ----------

	public function testFtpWriteStreamFloatTransitThroughAStorageWrapper(): void {
		$inner = new FloatWriteStreamStorage();
		$wrapped = new StorageWrapper(['storage' => $inner]);
		$source = fopen('php://memory', 'wb+');
		fwrite($source, 'A');
		rewind($source);

		// a wrapper sitting between the copy and a write-stream adapter
		// passes the byte count through: past the int range the count is
		// a float and must reach the caller as it factually is
		$written = $wrapped->writeStream('fresh.bin', $source);
		$this->assertSame(2147483648.0, $written);
		$this->assertSame('A', $inner->file_get_contents('fresh.bin'));
	}

	public function testFtpWriteStreamFloatTransitThroughAJail(): void {
		$inner = new FloatWriteStreamStorage();
		$inner->mkdir('jail');
		$jailed = new StorageJail(['storage' => $inner, 'root' => 'jail']);
		$source = fopen('php://memory', 'wb+');
		fwrite($source, 'A');
		rewind($source);

		$written = $jailed->writeStream('fresh.bin', $source);
		$this->assertSame(2147483648.0, $written);
		$this->assertSame('A', $inner->file_get_contents('jail/fresh.bin'));
	}
}

/**
 * A write-stream storage that reports its accepted count as a float: the
 * return type a real 32-bit adapter produces for uploads past the int
 * range, so wrapper transit tests do not need the network adapters.
 */
class FloatWriteStreamStorage extends CommonTest implements IWriteStreamStorage {
	public int|float $returnCount = 2147483648.0;

	public function __construct(array $parameters = []) {
		parent::__construct(['datadir' => Server::get(ITempManager::class)->getTemporaryFolder()]);
	}

	public function writeStream(string $path, $stream, ?int $size = null): int|float {
		parent::writeStream($path, $stream, $size);
		return $this->returnCount;
	}
}
