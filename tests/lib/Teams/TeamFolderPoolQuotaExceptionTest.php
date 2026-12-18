<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Teams;

use OCP\Teams\TeamFolderPoolQuotaException;
use OCP\Teams\TeamFolderStoragePool;
use Test\TestCase;

class TeamFolderPoolQuotaExceptionTest extends TestCase {
	public function testExposesPoolAndConflictCode(): void {
		$pool = new TeamFolderStoragePool('default', null, 100, 150, false);
		$exception = new TeamFolderPoolQuotaException($pool);

		$this->assertSame($pool, $exception->pool);
		$this->assertSame(409, $exception->getCode());
		$this->assertSame('The team folder quota exceeds the storage pool limit', $exception->getMessage());
	}
}
