<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Activity;

use OCA\Files\Activity\StorageResourceType;
use OCP\Activity\IManager;
use OCP\Server;
use Test\TestCase;

class StorageResourceTypeTest extends TestCase {
	public function testRegisteredWithActivityManager(): void {
		$type = Server::get(IManager::class)->getActivityResourceType('files_storage');

		$this->assertInstanceOf(StorageResourceType::class, $type);
	}
}
