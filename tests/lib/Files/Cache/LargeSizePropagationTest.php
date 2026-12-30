<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * On 32-bit PHP, sizes beyond PHP_INT_MAX reach the cache update path as
 * float. These tests call the update path with float arguments from a
 * strict_types file, which reproduces the exact signature violation those
 * production failures show (TypeError at int parameters) on 64-bit PHP as
 * well, and verifies that the propagated sizes stay exact: every size and
 * delta below stays below 2^53, so the float comparisons are exact on
 * 32-bit and 64-bit PHP alike and no value is narrowed to int.
 */

namespace Test\Files\Cache;

use OC\Files\Storage\Temporary;
use OCP\Files\Storage\IStorage;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class LargeSizePropagationTest extends TestCase {
	private const float BIG = 3000000000.0; // > 2^31
	private const float SECOND = 1500000000.0;

	private IStorage $storage;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->storage = new Temporary();
		$this->storage->mkdir('foo/bar');
		$this->storage->file_put_contents('foo/bar/file.txt', 'bar');
		$this->storage->getScanner()->scan('');
	}

	/**
	 * Cached sizes come back as int or float depending on the platform and
	 * the database driver; every value compared here is exact below 2^53,
	 * so the float normalization loses nothing on either bitness.
	 */
	private function floatSizes(): array {
		$cache = $this->storage->getCache();
		return [
			'' => (float)$cache->get('')->getSize(),
			'foo' => (float)$cache->get('foo')->getSize(),
			'foo/bar' => (float)$cache->get('foo/bar')->getSize(),
		];
	}

	public function testPropagateChangeAcceptsFloatSizeDifference(): void {
		$old = $this->floatSizes();

		$this->storage->getPropagator()->propagateChange('foo/bar/file.txt', time(), self::BIG);

		foreach ($old as $path => $oldSize) {
			$this->assertSame($oldSize + self::BIG, $this->floatSizes()[$path], "size of $path");
		}
	}

	public function testPropagateChangeAcceptsNegativeFloatDelta(): void {
		$this->storage->getPropagator()->propagateChange('foo/bar/file.txt', time(), -self::BIG);

		foreach ($this->floatSizes() as $path => $size) {
			$this->assertSame(-1.0, $size, "size of $path must clamp at -1");
		}
	}

	public function testBatchedPropagationAccumulatesFloatSizes(): void {
		$oldRoot = $this->floatSizes()[''];

		$propagator = $this->storage->getPropagator();
		$propagator->beginBatch();
		$propagator->propagateChange('foo/bar/file.txt', time(), self::BIG);
		$propagator->propagateChange('foo/bar/file.txt', time(), self::SECOND);
		$propagator->commitBatch();

		// the accumulated 4.5e9 delta exceeds 2^32, far beyond the 32-bit
		// int range, and must land in the cache exactly
		$this->assertSame($oldRoot + self::BIG + self::SECOND, $this->floatSizes()['']);
	}

	public function testBatchedPropagationAccumulatesBeyondDoubleIntRange(): void {
		$base = $this->floatSizes()[''];

		$propagator = $this->storage->getPropagator();
		$propagator->beginBatch();
		$propagator->propagateChange('foo/bar/file.txt', time(), self::BIG);
		$propagator->propagateChange('foo/bar/file.txt', time(), self::BIG);
		$propagator->commitBatch();

		// base + 6e9: the accumulated delta alone is twice the 32-bit int
		// range
		$this->assertSame($base + self::BIG + self::BIG, $this->floatSizes()['']);
	}

	public function testNegativeDeltaFromLargeBaseStaysExact(): void {
		$base = $this->floatSizes()[''];

		$propagator = $this->storage->getPropagator();
		$propagator->beginBatch();
		$propagator->propagateChange('foo/bar/file.txt', time(), self::BIG);
		$propagator->propagateChange('foo/bar/file.txt', time(), self::BIG);
		$propagator->commitBatch();

		$this->storage->getPropagator()->propagateChange('foo/bar/file.txt', time(), -self::BIG);

		// base + 6e9 - 3e9: back past the 32-bit int range in the other
		// direction, still exact
		$this->assertSame($base + self::BIG, $this->floatSizes()['']);
	}

	public function testUpdaterAcceptsFloatSizeDifference(): void {
		$updater = $this->storage->getUpdater();

		// update() rescans the file and propagates the real size change,
		// the float argument only has to pass the signature boundary
		$this->storage->file_put_contents('foo/bar/file.txt', 'longer-content');
		$updater->update('foo/bar/file.txt', null, self::BIG);

		$this->assertSame(14.0, (float)$this->storage->getCache()->get('foo/bar/file.txt')->getSize());
	}
}
