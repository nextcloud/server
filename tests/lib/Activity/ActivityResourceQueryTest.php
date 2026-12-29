<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Activity;

use OCP\Activity\ActivityResourceQuery;
use Test\TestCase;

class ActivityResourceQueryTest extends TestCase {
	public function testDeduplicatesResourceIds(): void {
		$query = new ActivityResourceQuery('files_storage', [3, 1, 3, 2, 1]);

		$this->assertSame('files_storage', $query->getResourceTypeId());
		$this->assertSame([3, 1, 2], $query->getResourceIds());
	}

	public function testDeduplicatesStringResourceIdsStrictly(): void {
		$query = new ActivityResourceQuery('activity_user', ['alice', '10', '1e1', 'alice', 10]);

		$this->assertSame(['alice', '10', '1e1'], $query->getResourceIds());
	}
}
