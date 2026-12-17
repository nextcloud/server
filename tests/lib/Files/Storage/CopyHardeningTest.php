<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\CommonTest;
use OC\Files\Storage\Temporary;
use OCP\ITempManager;
use OCP\Server;
use Test\TestCase;

/**
 * Stream wrapper used by CopyHardeningTest to inject open, read and write
 * failures: nctest://denyopen/... fails the open, nctest://false/... fails
 * reads, nctest://throw/... throws and nctest://short/... writes short.
 */
class HardeningTestStreamWrapper {
	public $context;
	private string $mode = 'false';
	private int $readPosition = 0;
	private int $readCount = 0;
	private int $writeCount = 0;
	private ?string $realPath = null;
	private string $buffer = '';

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		$this->mode = parse_url($path, PHP_URL_HOST) ?? 'false';
		if ($this->mode === 'denyopen') {
			return false;
		}
		if ($this->mode === 'opentruncfail' || $this->mode === 'opentruncthrow') {
			// the refusal happens after the real truncation, so the
			// caller cannot tell from false whether the target was
			// emptied inside the open
			$this->realPath = parse_url($path, PHP_URL_PATH);
			if (@file_put_contents($this->realPath, '') === false) {
				return false;
			}
			if ($this->mode === 'opentruncthrow') {
				throw new \RuntimeException('test open failure after truncation');
			}
			return false;
		}
		if (in_array($this->mode, ['flushfail', 'flushthrow', 'write0close', 'closethrow'], true)) {
			// the write open itself is the truncation of the real target,
			// which is the damage a failed replace cannot undo; the bytes
			// a write accepts stay buffered until the flush decides
			$this->realPath = parse_url($path, PHP_URL_PATH);
			$this->buffer = '';
			if (@file_put_contents($this->realPath, '') === false) {
				return false;
			}
			$this->readPosition = 0;
			return true;
		}
		$this->readPosition = 0;
		return true;
	}

	public function stream_read(int $count): string|false {
		if ($this->mode === 'throw') {
			throw new \RuntimeException('test read failure');
		}
		if ($this->mode === 'throwlate') {
			$this->readCount++;
			if ($this->readCount > 3) {
				// the first reads feed the probe and the start of the bulk
				// transfer, so the throw lands in the middle of it
				throw new \RuntimeException('test late read failure');
			}
		}
		if ($this->mode === 'false') {
			// a failing read: neither data nor EOF
			return false;
		}
		return str_repeat('B', $count);
	}

	public function stream_write(string $data): int {
		if ($this->mode === 'write0close') {
			// a backend that accepts nothing and reports its refusal
			// only at close time
			return 0;
		}
		if ($this->mode === 'flushfail' || $this->mode === 'flushthrow') {
			// a buffered backend reports the accepted length before any
			// flush decides whether the bytes reach the storage
			$this->buffer .= $data;
			return strlen($data);
		}
		if ($this->mode === 'short') {
			// write only half of what is asked for; the last byte is never
			// written, so the write stays short on every retry
			return intdiv(strlen($data), 2);
		}
		if ($this->mode === 'shortlate') {
			$this->writeCount++;
			if ($this->writeCount > 2) {
				return intdiv(strlen($data), 2);
			}
		}
		return strlen($data);
	}

	public function stream_eof(): bool {
		return false;
	}

	public function stream_seek(int $offset, int $whence): bool {
		return false;
	}

	public function stream_tell(): int {
		return $this->readPosition;
	}

	public function stream_stat(): array|false {
		return [];
	}

	public function stream_flush(): bool {
		if ($this->mode === 'flushfail') {
			// a failed flush loses the buffered bytes for good, no close
			// can recover them
			return false;
		}
		if ($this->mode === 'flushthrow') {
			throw new \RuntimeException('test flush failure');
		}
		return true;
	}

	public function stream_close(): bool {
		if ($this->mode === 'write0close' || $this->mode === 'closethrow') {
			throw new \RuntimeException('test close failure');
		}
		return true;
	}
}

/**
 * Common-based storage whose fopen() can divert individual paths to the
 * failure stream wrapper.
 */
class HardeningCopyStorage extends CommonTest {
	public ?string $falseReadPath = null;
	public ?string $throwReadPath = null;
	public ?string $lateThrowReadPath = null;
	public ?string $falseWritePath = null;
	public ?string $shortWritePath = null;
	public ?string $firstOpenShortPath = null;
	public ?string $denySecondWriteOpenPath = null;
	public ?string $throwSnapshotReadSuffix = null;
	public ?string $falseSnapshotReadSuffix = null;
	public bool $denySnapshotOpens = false;
	public ?string $flushFailPath = null;
	public int $flushFailOpenNumber = 1;
	public bool $flushFailThrows = false;
	public ?string $flushFailSnapshotSuffix = null;
	public bool $flushFailSnapshotThrows = false;
	public ?string $openTruncateFailPath = null;
	public int $openTruncateFailOpenNumber = 1;
	public bool $openTruncateFailThrows = false;
	public ?string $writeZeroCloseThrowPath = null;
	public ?string $closeThrowPath = null;
	public ?string $hiddenPath = null;
	public ?string $throwSizePath = null;

	/** @var array<string, int> */
	private array $writeOpenCounts = [];

	/** the real data dir, for wrapper URLs that touch real files */
	private string $dataDir;

	public function __construct(array $parameters) {
		parent::__construct($parameters);
		$this->dataDir = rtrim($parameters['datadir'] ?? '', '/');
	}

	#[\Override]
	public function file_exists(string $path): bool {
		if ($path === $this->hiddenPath) {
			// the file is really there while the copy sees a fresh name:
			// the state of a target that raced in between the exists check
			// and the write open
			return false;
		}
		return parent::file_exists($path);
	}

	#[\Override]
	public function filesize(string $path): int|float|false {
		if ($path === $this->throwSizePath) {
			throw new \RuntimeException('test size probe failure');
		}
		return parent::filesize($path);
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		if ($this->denySnapshotOpens && str_ends_with($path, '.snapshot')) {
			return false;
		}
		if ($this->flushFailSnapshotSuffix !== null
			&& in_array($mode, ['w', 'wb'], true)
			&& str_ends_with($path, $this->flushFailSnapshotSuffix)) {
			return $this->flushFailureStream($path, $this->flushFailSnapshotThrows);
		}
		if ($this->flushFailPath !== null
			&& in_array($mode, ['w', 'wb', 'x'], true)
			&& $path === $this->flushFailPath) {
			// the first write open of the target is the transfer - 'w' for
			// an existing target, 'x' for a fresh one -, a later one is the
			// snapshot restore, so the flush failure can hit exactly one of
			// the two
			$open = ($this->writeOpenCounts[$path] ?? 0) + 1;
			$this->writeOpenCounts[$path] = $open;
			if ($open === $this->flushFailOpenNumber) {
				return $this->flushFailureStream($path, $this->flushFailThrows);
			}
		}
		if ($this->openTruncateFailPath !== null
			&& in_array($mode, ['w', 'wb'], true)
			&& $path === $this->openTruncateFailPath) {
			$open = ($this->writeOpenCounts[$path] ?? 0) + 1;
			$this->writeOpenCounts[$path] = $open;
			if ($open === $this->openTruncateFailOpenNumber) {
				return $this->openTruncatingStream($path, $this->openTruncateFailThrows);
			}
		}
		if ($this->writeZeroCloseThrowPath !== null
			&& in_array($mode, ['w', 'wb'], true)
			&& $path === $this->writeZeroCloseThrowPath) {
			$open = ($this->writeOpenCounts[$path] ?? 0) + 1;
			$this->writeOpenCounts[$path] = $open;
			if ($open === 1) {
				return @fopen('nctest://write0close/' . $this->dataDir . '/' . $path, 'w');
			}
		}
		if ($this->closeThrowPath !== null
			&& in_array($mode, ['w', 'wb'], true)
			&& $path === $this->closeThrowPath) {
			$open = ($this->writeOpenCounts[$path] ?? 0) + 1;
			$this->writeOpenCounts[$path] = $open;
			if ($open === 1) {
				return @fopen('nctest://closethrow/' . $this->dataDir . '/' . $path, 'w');
			}
		}
		if ($this->throwSnapshotReadSuffix !== null
			&& str_ends_with($path, $this->throwSnapshotReadSuffix)
			&& in_array($mode, ['r', 'rb'], true)) {
			// the restore is the only reader of a snapshot file
			return fopen('nctest://throw/0', $mode);
		}
		if ($this->falseSnapshotReadSuffix !== null
			&& str_ends_with($path, $this->falseSnapshotReadSuffix)
			&& in_array($mode, ['r', 'rb'], true)) {
			return fopen('nctest://false/0', $mode);
		}
		if ($path === $this->falseReadPath && in_array($mode, ['r', 'rb'], true)) {
			return fopen('nctest://false/0', $mode);
		}
		if ($path === $this->lateThrowReadPath && in_array($mode, ['r', 'rb'], true)) {
			return fopen('nctest://throwlate/0', $mode);
		}
		if ($path === $this->throwReadPath && in_array($mode, ['r', 'rb'], true)) {
			return fopen('nctest://throw/0', $mode);
		}
		if ($path === $this->falseWritePath && in_array($mode, ['w', 'wb'], true)) {
			// the failed open itself is the injected failure, the warning
			// it raises is not part of the observation
			return @fopen('nctest://denyopen/0', $mode);
		}
		if ($this->shortWritePath !== null
			&& (($mode === 'w' && str_starts_with($path, $this->shortWritePath))
				|| ($mode === 'x' && $path === $this->shortWritePath))) {
			// the prefix 'w' match diverts the snapshot write too; the
			// exclusive 'x' open matches the exact name only, so a fresh
			// target transfer is diverted without touching a sibling
			return fopen('nctest://short/0', $mode);
		}
		$trackedWriteOpen = in_array($mode, ['w', 'wb'], true)
			&& ($path === $this->firstOpenShortPath
				|| $path === $this->denySecondWriteOpenPath);
		if ($trackedWriteOpen) {
			// the first open is the in-place transfer, a later open of the
			// same path is the snapshot restore, so the injections can
			// fail exactly one of the two
			$open = ($this->writeOpenCounts[$path] ?? 0) + 1;
			$this->writeOpenCounts[$path] = $open;
			if ($open === 1 && $path === $this->firstOpenShortPath) {
				return fopen('nctest://shortlate/0', $mode);
			}
			if ($open >= 2 && $path === $this->denySecondWriteOpenPath) {
				// the restore never gets a handle for the target
				return @fopen('nctest://denyopen/0', $mode);
			}
		}
		return parent::fopen($path, $mode);
	}

	/**
	 * Builds a stream whose flush fails; the wrapper gets the real path,
	 * because its write open is the real truncation a failed replace
	 * cannot undo.
	 *
	 * @return resource|false
	 */
	private function flushFailureStream(string $path, bool $throws) {
		$mode = $throws ? 'flushthrow' : 'flushfail';
		return @fopen('nctest://' . $mode . '/' . $this->dataDir . '/' . $path, 'w');
	}

	/**
	 * Builds an open that truncates the real target first and refuses
	 * afterwards - with false or an exception -, so the caller cannot tell
	 * from the refusal whether the old bytes are already gone.
	 *
	 * @return resource|false
	 */
	private function openTruncatingStream(string $path, bool $throws) {
		$mode = $throws ? 'opentruncthrow' : 'opentruncfail';
		return @fopen('nctest://' . $mode . '/' . $this->dataDir . '/' . $path, 'w');
	}
}

/**
 * A Common-based storage whose filesize() lies about one path: the
 * transfer completes cleanly, so only the exact byte-count comparison can
 * fail the copy and restore the previous target bytes.
 */
class LyingSizeStorage extends HardeningCopyStorage {
	public ?string $lyingPath = null;
	public ?string $falseSizePath = null;

	#[\Override]
	public function filesize(string $path): int|float|false {
		if ($path === $this->falseSizePath) {
			// a backend that cannot size the file at all
			return false;
		}
		$size = parent::filesize($path);
		if ($path === $this->lyingPath && $size !== false) {
			return (int)$size + 1;
		}
		return $size;
	}
}

/**
 * Counts nested copy() calls and can make unlink() pretend success for a
 * path whose file is still physically present - the state a stale stat
 * cache produces on wrapper filesystems after remove().
 */
class RecursionCountingStorage extends HardeningCopyStorage {
	public int $copyDepth = 0;
	public int $maxCopyDepth = 0;
	public ?string $stickyTarget = null;
	public ?string $stickyRmdir = null;

	#[\Override]
	public function copy(string $source, string $target): bool {
		$this->copyDepth++;
		$this->maxCopyDepth = max($this->maxCopyDepth, $this->copyDepth);
		try {
			return parent::copy($source, $target);
		} finally {
			$this->copyDepth--;
		}
	}

	#[\Override]
	public function unlink(string $path): bool {
		if ($path === $this->stickyTarget) {
			return true;
		}
		return parent::unlink($path);
	}

	#[\Override]
	public function rmdir(string $path): bool {
		if ($path === $this->stickyRmdir) {
			return false;
		}
		return parent::rmdir($path);
	}
}

/**
 * Local-based storage that can pretend a file does not exist while it is
 * really there: the state a stat cache race produces between the exists
 * check of a copy and the write into the target name.
 */
class ForeignTargetStorage extends Temporary {
	public ?string $hiddenPath = null;

	#[\Override]
	public function file_exists(string $path): bool {
		if ($path === $this->hiddenPath) {
			return false;
		}
		return parent::file_exists($path);
	}
}

/**
 * A Common-based storage whose exclusive-create emulation cannot produce
 * a stream at all: its fopen('x') fails with an error instead of refusing
 * a taken name, which is what adapters do that build their 'x' mode on an
 * already existing temporary file (FTP, SMB, Swift, the DAV storage, the
 * object store storages).
 */
class ThrowingXStorage extends HardeningCopyStorage {
	#[\Override]
	public function fopen(string $path, string $mode) {
		if ($mode === 'x' || $mode === 'x+') {
			throw new \BadMethodCallException('Invalid stream source');
		}
		return parent::fopen($path, $mode);
	}
}

/**
 * A Common-based storage that refuses the exclusive create without an
 * error, like a backend whose 'x' runs into a hard permission refusal:
 * a refused create means the name is not provably free.
 */
class RefusingXStorage extends HardeningCopyStorage {
	#[\Override]
	public function fopen(string $path, string $mode) {
		if ($mode === 'x' || $mode === 'x+') {
			return false;
		}
		return parent::fopen($path, $mode);
	}
}

/**
 * A Common-based storage whose exclusive-create probe fails with a real
 * error: an access or I/O failure is not the adapter's known broken
 * emulation of the mode, so it must not unlock the plain-create fallback.
 */
class FailingXStorage extends HardeningCopyStorage {
	#[\Override]
	public function fopen(string $path, string $mode) {
		if ($mode === 'x' || $mode === 'x+') {
			throw new \RuntimeException('test exclusive create failure');
		}
		return parent::fopen($path, $mode);
	}
}

#[\PHPUnit\Framework\Attributes\Group('DB')]
class CopyHardeningTest extends TestCase {
	private const float LARGE_SIZE = 2684354560.0; // 2.5 GiB, past the corruption threshold
	private const int MID_OFFSET = 1610612736; // 1.5 GiB, int-safe on 32-bit PHP

	private string $tmpDir;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->tmpDir = Server::get(ITempManager::class)->getTemporaryFolder();
		if (!self::$wrapperRegistered) {
			stream_wrapper_register('nctest', HardeningTestStreamWrapper::class);
			self::$wrapperRegistered = true;
		}
	}

	#[\Override]
	protected function tearDown(): void {
		\OCP\Files::rmdirr($this->tmpDir);
		parent::tearDown();
	}

	private static bool $wrapperRegistered = false;

	// ---------- Local storage ----------

	public function testLocalCopyOntoItselfIsNoOp(): void {
		$storage = $this->buildLocal();
		$storage->file_put_contents('a.txt', 'keep');

		$this->assertTrue($storage->copy('a.txt', 'a.txt'));
		$this->assertSame('keep', $storage->file_get_contents('a.txt'));
	}

	public function testLocalCopyOntoItselfMissingFails(): void {
		$storage = $this->buildLocal();

		$this->assertFalse($storage->copy('missing.bin', 'missing.bin'));
	}

	public function testLocalRenameOntoItselfKeepsFile(): void {
		$storage = $this->buildLocal();
		$storage->file_put_contents('a.txt', 'keep');

		$this->assertTrue($storage->rename('a.txt', 'a.txt'));
		$this->assertTrue($storage->file_exists('a.txt'));
		$this->assertSame('keep', $storage->file_get_contents('a.txt'));
	}

	public function testLocalRenameDirectoryOntoItselfKeepsTree(): void {
		$storage = $this->buildLocal();
		$storage->mkdir('heldir');
		$storage->file_put_contents('heldir/child.txt', 'child');

		$this->assertTrue($storage->rename('heldir', 'heldir'));
		$this->assertTrue($storage->is_dir('heldir'));
		$this->assertSame('child', $storage->file_get_contents('heldir/child.txt'));
	}

	public function testLocalCopyFromMissingSourceKeepsTarget(): void {
		$storage = $this->buildLocal();
		$storage->file_put_contents('dst.txt', 'OLD');

		$this->assertFalse($storage->copy('missing.bin', 'dst.txt'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.txt'));
	}

	public function testLocalCopyReplacesExistingTargetExactly(): void {
		$storage = $this->buildLocal();
		$content = $this->pattern(1024 * 1024);
		$storage->file_put_contents('src.bin', $content);
		$storage->file_put_contents('dst.bin', 'OLD');

		$this->assertTrue($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame($content, $storage->file_get_contents('dst.bin'));
		$this->assertSame($content, $storage->file_get_contents('src.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testLocalCopyOntoDirectoryFailsCleanly(): void {
		$storage = $this->buildLocal();
		$storage->file_put_contents('src.bin', 'data');
		$storage->mkdir('heldir');
		$storage->file_put_contents('heldir/child.txt', 'child');

		$this->assertFalse($storage->copy('src.bin', 'heldir'));
		$this->assertTrue($storage->is_dir('heldir'));
		$this->assertSame('child', $storage->file_get_contents('heldir/child.txt'));
		$this->assertSame('data', $storage->file_get_contents('src.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testLocalCopyToReadOnlyDirectoryKeepsTarget(): void {
		$storage = $this->buildLocal();
		$storage->file_put_contents('src.bin', 'data');
		$storage->file_put_contents('dst.bin', 'OLD');
		$dir = (string)$storage->getDataDir();
		$this->assertTrue(chmod($dir, 0555));
		try {
			// staging a temp file must fail without touching the target
			$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
			$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		} finally {
			chmod($dir, 0755);
		}
		$this->assertSame([], $this->partFiles());
	}

	public function testLocalCopyRacingForeignTargetStaysIntact(): void {
		$storage = new ForeignTargetStorage();
		$storage->file_put_contents('src.bin', 'data');
		$storage->file_put_contents('dst.bin', 'FOREIGN');
		$storage->hiddenPath = 'dst.bin';

		// the fresh target name is claimed exclusively, so a file that is
		// really there must survive the failed copy untouched
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('FOREIGN', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testLocalCopyLeavesUmaskUntouched(): void {
		$storage = $this->buildLocal();
		$storage->file_put_contents('src.bin', 'data');
		$before = umask();

		$this->assertTrue($storage->copy('src.bin', 'ok.bin'));
		$this->assertFalse($storage->copy('missing.bin', 'failed.bin'));
		$this->assertSame($before, umask());
	}

	public function testLocalCopyLargeSparseFile(): void {
		$storage = $this->buildLocal();
		$this->assertLargeCopyVerified($storage, (string)$storage->getDataDir());
	}

	// ---------- generic Common storage ----------

	public function testCommonCopyOntoItselfIsNoOp(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('a.txt', 'keep');

		$this->assertTrue($storage->copy('a.txt', 'a.txt'));
		$this->assertSame('keep', $storage->file_get_contents('a.txt'));
	}

	public function testCommonCopyOntoItselfMissingFails(): void {
		$storage = $this->buildCommon();

		$this->assertFalse($storage->copy('missing.bin', 'missing.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyDirectoryOntoItselfIsNoOp(): void {
		$storage = $this->buildCommon();
		$storage->mkdir('heldir');
		$storage->file_put_contents('heldir/child.txt', 'child');

		// the directory branch removes the target first, so a same-path
		// directory copy must never reach it
		$this->assertTrue($storage->copy('heldir', 'heldir'));
		$this->assertTrue($storage->is_dir('heldir'));
		$this->assertSame('child', $storage->file_get_contents('heldir/child.txt'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonRenameOntoItselfIsNoOp(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('a.txt', 'keep');

		// the rename must not copy-onto-itself and then remove the source
		$this->assertTrue($storage->rename('a.txt', 'a.txt'));
		$this->assertTrue($storage->file_exists('a.txt'));
		$this->assertSame('keep', $storage->file_get_contents('a.txt'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonRenameOntoItselfMissingFails(): void {
		$storage = $this->buildCommon();

		$this->assertFalse($storage->rename('missing.bin', 'missing.bin'));
	}

	public function testCommonRenameDirectoryOntoItselfIsNoOp(): void {
		$storage = $this->buildCommon();
		$storage->mkdir('heldir');
		$storage->file_put_contents('heldir/child.txt', 'child');

		$this->assertTrue($storage->rename('heldir', 'heldir'));
		$this->assertTrue($storage->is_dir('heldir'));
		$this->assertSame('child', $storage->file_get_contents('heldir/child.txt'));
	}

	public function testCommonCopyFromMissingSourceKeepsTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('dst.txt', 'OLD');

		$this->assertFalse($storage->copy('missing.bin', 'dst.txt'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.txt'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyWithFailingReadKeepsTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->falseReadPath = 'src.bin';

		// the first chunk is read before the target is opened, so a broken
		// source must not even truncate the old target
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyWithFailingReadLeavesNoTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->falseReadPath = 'src.bin';

		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertFalse($storage->file_exists('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyWithThrowingReadKeepsTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->throwReadPath = 'src.bin';

		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the stream exception to propagate');
		// the exception happens while the first chunk is read, before the
		// target is opened for writing
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyFinalOpenFailureKeepsTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->falseWritePath = 'dst.bin';

		// replacing an existing target whose final open fails must keep the
		// old target bytes: the target was never truncated
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyWithShortWriteKeepsTargetClean(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024 * 1024));
		$storage->shortWritePath = 'dst.bin';

		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertFalse($storage->file_exists('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyDeniedSnapshotKeepsTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->denySnapshotOpens = true;

		// a backend that cannot stage the snapshot must not start writing
		// over the existing target at all
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyDeniedExclusiveClaimNeverFallsBack(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->denySnapshotOpens = true;

		// a backend that refuses exclusive creation must fail the replace
		// before anything is truncated: no non-exclusive fallback open may
		// create a sibling file behind the test's back
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame(['.', '..', 'dst.bin', 'src.bin'], scandir($this->tmpDir));
	}

	public function testCommonCopyRacingForeignTargetStaysIntact(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'FOREIGN');
		$storage->hiddenPath = 'dst.bin';

		// a fresh target name is claimed exclusively, so a file that raced
		// into the name between the exists check and the write open must
		// survive the failed copy untouched, with its exact bytes
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('NEW', $storage->file_get_contents('src.bin'));
		$this->assertSame('FOREIGN', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyRaceWithLyingSizeKeepsForeignTarget(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'FOREIGN');
		$storage->hiddenPath = 'dst.bin';
		$storage->lyingPath = 'src.bin';

		// even when the byte count would fail the copy after the foreign
		// target was truncated, the removal must only ever hit a file this
		// call exclusively created, never the raced-in foreign file
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('FOREIGN', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyWithoutExclusiveCreateCopiesFreshTarget(): void {
		$storage = new ThrowingXStorage(['datadir' => $this->tmpDir]);
		$content = $this->pattern(1024 * 1024);
		$storage->file_put_contents('src.bin', $content);

		// a backend whose 'x' emulation cannot produce a stream has no
		// exclusive creation: the copy must fall back to the plain open
		// and succeed like it always did, with the exact bytes
		$this->assertTrue($storage->copy('src.bin', 'fresh.bin'));
		$this->assertSame($content, $storage->file_get_contents('fresh.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyWithoutExclusiveCreateReplacesExistingTarget(): void {
		$storage = new ThrowingXStorage(['datadir' => $this->tmpDir]);
		$content = $this->pattern(1024 * 1024);
		$storage->file_put_contents('src.bin', $content);
		$storage->file_put_contents('dst.bin', 'OLD');

		// the snapshot claim must reserve its name through the plain open
		// too, so the replace still works on such a backend
		$this->assertTrue($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame($content, $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyWithoutExclusiveCreateRestoresOldBytesOnFailure(): void {
		$storage = new ThrowingXStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', $this->pattern(1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		// the first write open of the target is the transfer
		$storage->flushFailPath = 'dst.bin';
		$storage->flushFailOpenNumber = 1;

		// on a backend without exclusive creation the snapshot still backs
		// the replace: a failed transfer must put the exact old bytes back
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyExclusiveCreateIoErrorFailsWithoutPlainOpen(): void {
		$storage = new FailingXStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', 'NEW');

		// a real access or I/O failure of the exclusive create is not a
		// proof that the mode is unsupported: the copy must fail loudly
		// instead of falling back to the plain open that would mask it
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'fresh.bin'));
		$this->assertNotNull($thrown, 'copy succeeded past an exclusive-create failure');
		$this->assertFalse($storage->file_exists('fresh.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopySnapshotClaimIoErrorKeepsTargetBytes(): void {
		$storage = new FailingXStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');

		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'copy succeeded past a snapshot claim failure');
		// the claim failed before any name was touched: the target keeps
		// its exact bytes and no snapshot exists that would promise them
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyRefusedCreateLeavesFreshNameUntouched(): void {
		$storage = new RefusingXStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', 'NEW');

		// a refused create is not a free name: the copy fails without
		// creating the target and without partial leftovers
		$this->assertFalse($storage->copy('src.bin', 'fresh.bin'));
		$this->assertFalse($storage->file_exists('fresh.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyRefusedCreateKeepsForeignTargetIntact(): void {
		$storage = new RefusingXStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'FOREIGN');
		$storage->hiddenPath = 'dst.bin';

		// the refusal must not fall back to 'w': the raced-in foreign
		// file keeps its exact bytes
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('FOREIGN', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyShortSnapshotKeepsTargetBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->shortWritePath = 'dst.bin';

		// the prefix match diverts the snapshot write too: the replace
		// refuses before the target is ever truncated
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyLateWriteFailureRestoresOldBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', $this->pattern(1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->firstOpenShortPath = 'dst.bin';

		// the transfer fails in the middle of the bulk write, after the
		// target was already truncated: the snapshot must put the exact
		// old bytes back
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopySizeMismatchRestoresOldBytes(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', str_repeat('A', 4096));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lyingPath = 'src.bin';

		// the transfer itself completes cleanly, the byte count does not:
		// the copy fails and the snapshot puts the exact old bytes back
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame(str_repeat('A', 4096), $storage->file_get_contents('src.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyThrowingTransferRestoresOldBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lateThrowReadPath = 'src.bin';

		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the stream exception to propagate');
		// the snapshot restores the exact old bytes before the exception
		// travels on
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopySizeProbeThrowRestoresOldBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->throwSizePath = 'src.bin';

		// the size probe fails only after the transfer already wrote its
		// bytes into the truncated target: the copy is a failure like any
		// other, the snapshot puts the old bytes back before the exception
		// travels on
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the size probe exception to propagate');
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopySizeProbeThrowDoubleFailureKeepsSnapshot(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->throwSizePath = 'src.bin';
		$storage->denySecondWriteOpenPath = 'dst.bin';

		// the probe throws after the transfer and the restore open is
		// refused: the double failure must be reported explicitly, naming
		// the snapshot that keeps the old bytes, and chain the probe failure
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the double failure to be reported');
		$this->assertStringContainsString('Failed to restore', $thrown->getMessage());
		$this->assertStringContainsString('dst.bin', $thrown->getMessage());
		$this->assertStringContainsString('.snapshot', $thrown->getMessage());
		$this->assertInstanceOf(\RuntimeException::class, $thrown->getPrevious());
		$this->assertSame('test size probe failure', $thrown->getPrevious()?->getMessage());
		$snapshots = $this->snapshotFiles();
		$this->assertCount(1, $snapshots);
		$this->assertSame('OLD', file_get_contents($this->tmpDir . '/' . $snapshots[0]));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopySizeProbeThrowOnFreshTargetCleansUp(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->throwSizePath = 'src.bin';

		// the probe throws after the bytes went into the fresh target: the
		// partial file this call exclusively created is cleaned up, the
		// failure travels on
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the size probe exception to propagate');
		$this->assertFalse($storage->file_exists('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyTargetSizeProbeThrowKeepsTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->throwSizePath = 'dst.bin';

		// the target size probe fails before anything is truncated: the
		// copy refuses with the target still holding its exact old bytes
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the size probe exception to propagate');
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyDoubleFailureKeepsSnapshotWithOldBytes(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', str_repeat('A', 4096));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lyingPath = 'src.bin';
		$storage->denySecondWriteOpenPath = 'dst.bin';

		// the transfer completes but the byte count lies, and the backend
		// refuses to give the restore a second handle for the target: the
		// snapshot is then the only surviving copy of the old bytes, it
		// must stay in place instead of being swept as a temporary part
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame(str_repeat('A', 4096), $storage->file_get_contents('dst.bin'));
		$snapshots = $this->snapshotFiles();
		$this->assertCount(1, $snapshots);
		$this->assertSame('OLD', file_get_contents($this->tmpDir . '/' . $snapshots[0]));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyDoubleFailureThrowsWithSnapshotPath(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lateThrowReadPath = 'src.bin';
		$storage->denySecondWriteOpenPath = 'dst.bin';

		// transfer throws mid-bulk, the restore open is refused: the
		// double failure must be reported explicitly, naming the snapshot
		// that keeps the old bytes, and chain the original failure
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the double failure to be reported');
		$this->assertStringContainsString('Failed to restore', $thrown->getMessage());
		$this->assertStringContainsString('dst.bin', $thrown->getMessage());
		$this->assertStringContainsString('.snapshot', $thrown->getMessage());
		$this->assertInstanceOf(\RuntimeException::class, $thrown->getPrevious());
		$this->assertSame('test late read failure', $thrown->getPrevious()?->getMessage());
		$snapshots = $this->snapshotFiles();
		$this->assertCount(1, $snapshots);
		$this->assertSame('OLD', file_get_contents($this->tmpDir . '/' . $snapshots[0]));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyRestoreFalseReadKeepsSnapshot(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', str_repeat('A', 4096));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lyingPath = 'src.bin';
		$storage->falseSnapshotReadSuffix = '.snapshot';

		// the restore gets a real handle for the target but the snapshot
		// read fails: the restore reports false without an exception, the
		// snapshot stays, it is the only intact copy of the old bytes
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('', $storage->file_get_contents('dst.bin'));
		$snapshots = $this->snapshotFiles();
		$this->assertCount(1, $snapshots);
		$this->assertSame('OLD', file_get_contents($this->tmpDir . '/' . $snapshots[0]));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyRestoreThrowKeepsSnapshot(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', str_repeat('A', 4096));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lyingPath = 'src.bin';
		$storage->throwSnapshotReadSuffix = '.snapshot';

		// the restore itself throws while reading the snapshot back: the
		// thrown report must name the snapshot and chain the restore error
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the restore failure to be reported');
		$this->assertStringContainsString('.snapshot', $thrown->getMessage());
		$this->assertSame('test read failure', $thrown->getPrevious()?->getMessage());
		// the refused restore truncates the target before the read throws;
		// nothing partial is presented as restored, the snapshot keeps the
		// exact old bytes
		$this->assertSame('', $storage->file_get_contents('dst.bin'));
		$snapshots = $this->snapshotFiles();
		$this->assertCount(1, $snapshots);
		$this->assertSame('OLD', file_get_contents($this->tmpDir . '/' . $snapshots[0]));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyOpenRefusalAfterTruncationRestoresOldBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->openTruncateFailPath = 'dst.bin';
		$storage->openTruncateFailOpenNumber = 1;

		// the write open truncates the real target first and refuses with
		// false afterwards: the refusal does not prove the target
		// untouched, so the snapshot must put the exact old bytes back
		// instead of being swept as an unused leftover
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyOpenThrowAfterTruncationRestoresOldBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->openTruncateFailPath = 'dst.bin';
		$storage->openTruncateFailOpenNumber = 1;
		$storage->openTruncateFailThrows = true;

		// the write open truncates the target and throws: the exception
		// is a failure after the snapshot, the old bytes go back before
		// it travels on
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the open failure to propagate');
		$this->assertSame('test open failure after truncation', $thrown->getMessage());
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyOpenRefusalDoubleFailureKeepsSnapshot(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->openTruncateFailPath = 'dst.bin';
		$storage->openTruncateFailOpenNumber = 1;
		$storage->denySecondWriteOpenPath = 'dst.bin';

		// the open refusal already emptied the target and the restore is
		// refused a second handle: the snapshot is the only surviving
		// copy of the old bytes and must stay with them intact
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('', $storage->file_get_contents('dst.bin'));
		$snapshots = $this->snapshotFiles();
		$this->assertCount(1, $snapshots);
		$this->assertSame('OLD', file_get_contents($this->tmpDir . '/' . $snapshots[0]));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyRejectedWriteAndFailingCloseRestoresOldBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->writeZeroCloseThrowPath = 'dst.bin';

		// the backend accepts nothing at write time and reports its
		// refusal only when the stream closes: the close exception is a
		// failed copy, the snapshot must restore the old bytes before it
		// travels on
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the close failure to be reported');
		$this->assertSame('test close failure', $thrown->getMessage());
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyCloseThrowAfterFullTransferRestoresOldBytes(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->closeThrowPath = 'dst.bin';

		// the transfer accepts every byte and the flush succeeds, but the
		// close fails: the copy is a failure like any other and the old
		// bytes go back
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the close failure to be reported');
		$this->assertSame('test close failure', $thrown->getMessage());
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyCloseThrowKeepsOriginalTransferCause(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lateThrowReadPath = 'src.bin';
		$storage->closeThrowPath = 'dst.bin';

		// both the transfer and the close fail: the close must not
		// replace the original failure, it stays the reported cause, and
		// the rollback still restores the old bytes
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the transfer exception to propagate');
		$this->assertSame('test late read failure', $thrown->getMessage());
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyFlushFailureOnTransferRestoresOldTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->flushFailPath = 'dst.bin';
		$storage->flushFailOpenNumber = 1;

		// a buffered backend reports the accepted bytes at fwrite and loses
		// them at flush time: the transfer must not be claimed as a success
		// and the restore must put the old bytes back
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', (string)file_get_contents($this->tmpDir . '/dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyFlushFailureOnRestorePreservesSnapshot(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lyingPath = 'src.bin';
		$storage->flushFailPath = 'dst.bin';
		$storage->flushFailOpenNumber = 2;

		// the transfer write reaches the storage but the source stat
		// contradicts the copied count, so the restore runs; the restore
		// write loses its bytes at flush time and the refusal must keep
		// the snapshot, the only surviving copy of the old bytes
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('', (string)file_get_contents($this->tmpDir . '/dst.bin'));
		$snapshots = $this->snapshotFiles();
		$this->assertCount(1, $snapshots);
		$this->assertSame('OLD', (string)file_get_contents($this->tmpDir . '/' . $snapshots[0]));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopySnapshotFlushFailureRefusesReplace(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->flushFailSnapshotSuffix = '.snapshot';

		// a snapshot that loses its bytes at flush time cannot back a
		// replacement that truncates the target: the copy refuses before
		// any truncation and cleans the partial snapshot up
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', (string)file_get_contents($this->tmpDir . '/dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopySnapshotFlushThrowRefusesReplace(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->flushFailSnapshotSuffix = '.snapshot';
		$storage->flushFailSnapshotThrows = true;

		// an exception at snapshot flush time is the same refusal: nothing
		// is truncated and the partial snapshot is not left behind
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the snapshot flush failure to be reported');
		$this->assertSame('test flush failure', $thrown->getMessage());
		$this->assertSame('OLD', (string)file_get_contents($this->tmpDir . '/dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyFlushFailureOnFreshTargetIsNoSuccess(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->flushFailPath = 'dst.bin';
		$storage->flushFailOpenNumber = 1;

		// a fresh target write that loses its bytes at flush time must not
		// be claimed as a success; the partial file this call created is
		// dropped
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertFalse($storage->file_exists('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyFlushThrowOnFreshTargetIsNoSuccess(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'NEW');
		$storage->flushFailPath = 'dst.bin';
		$storage->flushFailOpenNumber = 1;
		$storage->flushFailThrows = true;

		// an exception at flush time on a fresh target fails the copy and
		// drops the partial file as well
		$thrown = $this->caughtCopyFailure(fn () => $storage->copy('src.bin', 'dst.bin'));
		$this->assertNotNull($thrown, 'expected the flush failure to be reported');
		$this->assertSame('test flush failure', $thrown->getMessage());
		$this->assertFalse($storage->file_exists('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyIncompleteSnapshotRefusesBeforeTruncation(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$storage->file_put_contents('src.bin', str_repeat('A', 4096));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->lyingPath = 'dst.bin';

		// the target size is known but contradicts the snapshot byte
		// count: an incomplete snapshot never backs a replacement that
		// truncates the target, the untouched target keeps the old bytes
		$this->assertFalse($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyUnknownTargetSizeStillReplaces(): void {
		$storage = new LyingSizeStorage(['datadir' => $this->tmpDir]);
		$content = str_repeat('A', 4096);
		$storage->file_put_contents('src.bin', $content);
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->falseSizePath = 'dst.bin';

		// a backend that cannot size the target at all must not refuse a
		// legitimate replace: the snapshot round trip stays the guard
		$this->assertTrue($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame($content, $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->snapshotFiles());
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonCopyReplacesExistingTargetExactly(): void {
		$storage = $this->buildCommon();
		$content = $this->pattern(1024 * 1024);
		$storage->file_put_contents('src.bin', $content);
		$storage->file_put_contents('dst.bin', 'OLD');

		$this->assertTrue($storage->copy('src.bin', 'dst.bin'));
		$this->assertSame($content, $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
		$this->assertSame([], $this->snapshotFiles());
	}

	public function testCommonCopyOverStaleTargetStaysBounded(): void {
		$storage = $this->buildRecursionCounting();
		$content = $this->pattern(256 * 1024);
		$storage->file_put_contents('src.bin', $content);
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->stickyTarget = 'dst.bin';

		$this->assertTrue($storage->copy('src.bin', 'dst.bin'));
		$this->assertLessThanOrEqual(2, $storage->maxCopyDepth, 'copy() must not recurse through rename()');
		$this->assertSame($content, $storage->file_get_contents('dst.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonRenameReplacesExistingTargetExactly(): void {
		$storage = $this->buildRecursionCounting();
		$content = $this->pattern(256 * 1024);
		$storage->file_put_contents('src.bin', $content);
		$storage->file_put_contents('dst.bin', 'OLD');

		$this->assertTrue($storage->rename('src.bin', 'dst.bin'));
		$this->assertSame($content, $storage->file_get_contents('dst.bin'));
		$this->assertFalse($storage->file_exists('src.bin'));
		$this->assertLessThanOrEqual(2, $storage->maxCopyDepth, 'rename() must not recurse into copy()');
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonRenameFailureKeepsSourceAndTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', str_repeat('A', 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->falseReadPath = 'src.bin';

		// the old target is no longer removed before the copy: a failed
		// rename leaves the source and the previous target intact; the
		// source bytes are read straight from disk because the readback
		// through the storage would hit the same diverted stream
		$this->assertFalse($storage->rename('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame(str_repeat('A', 1024), (string)file_get_contents($this->tmpDir . '/src.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonRenameLateFailureKeepsSourceAndTarget(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', $this->pattern(1024 * 1024));
		$storage->file_put_contents('dst.bin', 'OLD');
		$storage->firstOpenShortPath = 'dst.bin';

		// a late transfer failure must restore the old target bytes and
		// keep the source for the caller as well
		$this->assertFalse($storage->rename('src.bin', 'dst.bin'));
		$this->assertSame('OLD', $storage->file_get_contents('dst.bin'));
		$this->assertSame($this->pattern(1024 * 1024), (string)file_get_contents($this->tmpDir . '/src.bin'));
		$this->assertSame([], $this->partFiles());
	}

	public function testCommonRenameOntoDirectoryReplacesIt(): void {
		$storage = $this->buildCommon();
		$storage->file_put_contents('src.bin', 'data');
		$storage->mkdir('heldir');
		$storage->file_put_contents('heldir/child.txt', 'child');

		// upstream semantics: rmdir() clears a directory target recursively,
		// the rename puts the file in its place; this test pins that parity
		$this->assertTrue($storage->rename('src.bin', 'heldir'));
		$this->assertSame('data', $storage->file_get_contents('heldir'));
		$this->assertFalse($storage->is_dir('heldir'));
	}

	public function testCommonRenameOntoUndeletableDirectoryFails(): void {
		$storage = $this->buildRecursionCounting();
		$storage->file_put_contents('src.bin', 'data');
		$storage->mkdir('heldir');
		$storage->file_put_contents('heldir/child.txt', 'child');
		$storage->stickyRmdir = 'heldir';

		// an undeletable directory target must fail the rename without
		// touching the directory, its child or the source
		$this->assertFalse($storage->rename('src.bin', 'heldir'));
		$this->assertTrue($storage->is_dir('heldir'));
		$this->assertSame('child', $storage->file_get_contents('heldir/child.txt'));
		$this->assertSame('data', $storage->file_get_contents('src.bin'));
	}

	public function testCommonCopyLargeSparseFile(): void {
		$storage = $this->buildCommon();
		$this->assertLargeCopyVerified($storage, $this->tmpDir);
	}

	// ---------- helpers ----------

	private function buildLocal(): Temporary {
		return new Temporary();
	}

	private function buildCommon(): HardeningCopyStorage {
		return new HardeningCopyStorage(['datadir' => $this->tmpDir]);
	}

	private function buildRecursionCounting(): RecursionCountingStorage {
		return new RecursionCountingStorage(['datadir' => $this->tmpDir]);
	}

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

	private function pattern(int $length): string {
		$out = '';
		$chunk = '0123456789abcdef';
		while (strlen($out) < $length) {
			$out .= $chunk;
		}
		return substr($out, 0, $length);
	}

	/**
	 * @return string[]
	 */
	private function partFiles(): array {
		return array_values(array_filter(
			scandir($this->tmpDir) ?: [],
			static fn (string $name): bool => str_ends_with($name, '.part'),
		));
	}

	/**
	 * @return string[]
	 */
	private function snapshotFiles(): array {
		return array_values(array_filter(
			scandir($this->tmpDir) ?: [],
			static fn (string $name): bool => str_ends_with($name, '.snapshot'),
		));
	}

	/**
	 * Builds a sparse source with distinguishable markers. 32-bit PHP
	 * cannot seek or truncate past 2^31, so there the bytes are appended
	 * sequentially with a float position counter; 64-bit PHP keeps the
	 * sparse seeks inside the int range. The fixture is verified before it
	 * is copied.
	 */
	private function createLargeFixture(string $path): void {
		$head = str_repeat('A', 4 * 1024 * 1024);
		$mid = str_repeat('M', 1024 * 1024);
		$tail = str_repeat('Z', 4 * 1024 * 1024);
		$fh = fopen($path, 'wb');
		$this->assertNotFalse($fh);
		fwrite($fh, $head);
		if (PHP_INT_SIZE === 8) {
			fseek($fh, self::MID_OFFSET);
			fwrite($fh, $mid);
			fseek($fh, (int)(self::LARGE_SIZE - strlen($tail)));
			fwrite($fh, $tail);
		} else {
			// every write stays inside the 32-bit string and int range
			$pad = str_repeat("\0", 4 * 1024 * 1024);
			$pos = (float)strlen($head);
			while ($pos + strlen($pad) <= (float)self::MID_OFFSET) {
				fwrite($fh, $pad);
				$pos += strlen($pad);
			}
			fwrite($fh, str_pad('', (int)((float)self::MID_OFFSET - $pos), "\0"));
			fwrite($fh, $mid);
			$pos = (float)self::MID_OFFSET + strlen($mid);
			$tailStart = self::LARGE_SIZE - strlen($tail);
			while ($pos + strlen($pad) <= $tailStart) {
				fwrite($fh, $pad);
				$pos += strlen($pad);
			}
			fwrite($fh, str_pad('', (int)($tailStart - $pos), "\0"));
			fwrite($fh, $tail);
		}
		fclose($fh);
	}

	/**
	 * Positions the stream at the tail marker, which sits past 2^31: a
	 * plain seek there is only possible on 64-bit PHP.
	 *
	 * @param resource $fh
	 */
	private function seekToTail($fh): void {
		if (PHP_INT_SIZE === 8) {
			fseek($fh, (int)(self::LARGE_SIZE - 4 * 1024 * 1024));
			return;
		}
		rewind($fh);
		$target = self::LARGE_SIZE - 4 * 1024 * 1024;
		$pos = 0.0;
		while ($pos < $target) {
			$step = (int)min(4 * 1024 * 1024, $target - $pos);
			$read = fread($fh, $step);
			if ($read === false || $read === '') {
				$this->fail('fixture ends before the tail marker offset');
			}
			$pos += strlen($read);
		}
	}

	/**
	 * Verifies fixture creation and the marker layout through the storage
	 * API: sizes beyond 2^31 are only exact through the storage stat on
	 * 32-bit PHP, a raw filesize() wraps there.
	 */
	private function assertLargeContent(Temporary|HardeningCopyStorage $storage, string $dataDir, string $path): void {
		$size = $storage->filesize($path);
		$this->assertNotFalse($size);
		$this->assertSame(self::LARGE_SIZE, (float)$size, "exact size of $path");

		$head = str_repeat('A', 4 * 1024 * 1024);
		$mid = str_repeat('M', 1024 * 1024);
		$tail = str_repeat('Z', 4 * 1024 * 1024);
		$fh = fopen($dataDir . '/' . $path, 'rb');
		$this->assertNotFalse($fh);
		$this->assertSame($head, fread($fh, strlen($head)));
		$this->assertSame(0, fseek($fh, self::MID_OFFSET));
		$this->assertSame($mid, fread($fh, strlen($mid)));
		$this->seekToTail($fh);
		$this->assertSame($tail, fread($fh, strlen($tail)));
		fclose($fh);
	}

	private function assertLargeCopyVerified(Temporary|HardeningCopyStorage $storage, string $dataDir): void {
		$this->markTestSkippedIfNoDiskSpace();

		$this->createLargeFixture($dataDir . '/bigsrc.bin');
		$this->assertLargeContent($storage, $dataDir, 'bigsrc.bin');

		$this->assertTrue($storage->copy('bigsrc.bin', 'bigdst.bin'));
		$this->assertLargeContent($storage, $dataDir, 'bigdst.bin');
		$this->assertSame([], $this->partFiles());

		unlink($dataDir . '/bigsrc.bin');
		unlink($dataDir . '/bigdst.bin');
	}

	private function markTestSkippedIfNoDiskSpace(): void {
		$free = disk_free_space(sys_get_temp_dir());
		if ($free === false || $free < 6 * 1024 * 1024 * 1024) {
			$this->markTestSkipped('large copy test needs >6 GiB of free temporary space');
		}
	}
}
