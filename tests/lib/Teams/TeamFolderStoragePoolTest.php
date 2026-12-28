<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Teams;

use OCP\Teams\TeamFolderStoragePool;
use Test\TestCase;

class TeamFolderStoragePoolTest extends TestCase {
	public function testSerializesGroupPoolWithDefaults(): void {
		$pool = new TeamFolderStoragePool('group:admins', 'admins', 2048, 1024, false);

		$this->assertSame([
			'id' => 'group:admins',
			'groupId' => 'admins',
			'teamId' => null,
			'limit' => 2048,
			'allocated' => 1024,
			'hasUnlimitedFolders' => false,
			'used' => null,
		], $pool->jsonSerialize());
	}

	public function testSerializesTeamPoolWithUsage(): void {
		$pool = new TeamFolderStoragePool('team:abc', null, null, 0, true, 'abc', 512);

		$this->assertSame([
			'id' => 'team:abc',
			'groupId' => null,
			'teamId' => 'abc',
			'limit' => null,
			'allocated' => 0,
			'hasUnlimitedFolders' => true,
			'used' => 512,
		], $pool->jsonSerialize());
	}
}
