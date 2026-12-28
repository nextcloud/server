<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre\Exception;

use OCA\DAV\Connector\Sabre\Exception\StorageNotAvailable;
use OCP\Files\StorageNotAvailableException;
use Sabre\DAV\Exception\ServiceUnavailable;

class StorageNotAvailableTest extends \Test\TestCase {
	public function testMessageWithoutDetail(): void {
		$exception = new StorageNotAvailable();

		$this->assertInstanceOf(ServiceUnavailable::class, $exception);
		$this->assertSame('Storage is temporarily not available', $exception->getMessage());
		$this->assertSame(503, $exception->getHTTPCode());
	}

	public function testMessageWithDetail(): void {
		$previous = new StorageNotAvailableException();
		$exception = new StorageNotAvailable('Failed to unlink: ', $previous);

		$this->assertSame('Storage is temporarily not available: Failed to unlink: ', $exception->getMessage());
		$this->assertSame($previous, $exception->getPrevious());
	}
}
