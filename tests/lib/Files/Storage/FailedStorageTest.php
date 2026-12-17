<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\FailedStorage;
use OCP\Files\StorageNotAvailableException;
use Test\TestCase;

class FailedStorageTest extends TestCase {
	public function testThrowsStorageNotAvailableWithOriginalException(): void {
		$original = new \Exception('backend is down', 42);
		$storage = new FailedStorage(['exception' => $original]);

		try {
			$storage->file_get_contents('foo.txt');
			$this->fail('Expected StorageNotAvailableException');
		} catch (StorageNotAvailableException $e) {
			$this->assertSame('backend is down', $e->getMessage());
			$this->assertSame(42, $e->getCode());
			$this->assertSame($original, $e->getPrevious());
		}
	}

	public function testThrowsStorageNotAvailableForStringExceptionCode(): void {
		$original = new \PDOException('connection refused');
		(new \ReflectionProperty(\Exception::class, 'code'))->setValue($original, 'HY000');
		$storage = new FailedStorage(['exception' => $original]);

		try {
			$storage->mkdir('foo');
			$this->fail('Expected StorageNotAvailableException');
		} catch (StorageNotAvailableException $e) {
			$this->assertSame('connection refused', $e->getMessage());
			$this->assertSame($original, $e->getPrevious());
		}
	}
}
