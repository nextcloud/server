<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Core\Service;

use OC\Core\Service\CronService;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class CronServiceTest extends TestCase {
	public static function maintenanceWindowProvider(): array {
		return [
			// Window 01:00-04:59 UTC
			[0, 1, false],
			[1, 1, true],
			[4, 1, true],
			[5, 1, false],
			[23, 1, false],
			// Window 00:00-03:59 UTC
			[0, 0, true],
			[3, 0, true],
			[4, 0, false],
			[23, 0, false],
			// Window 20:00-23:59 UTC
			[19, 20, false],
			[20, 20, true],
			[23, 20, true],
			[0, 20, false],
			// Window 21:00-00:59 UTC
			[20, 21, false],
			[21, 21, true],
			[23, 21, true],
			[0, 21, true],
			[1, 21, false],
			// Window 23:00-02:59 UTC
			[22, 23, false],
			[23, 23, true],
			[0, 23, true],
			[2, 23, true],
			[3, 23, false],
			[12, 23, false],
		];
	}

	#[DataProvider('maintenanceWindowProvider')]
	public function testIsWithinMaintenanceWindow(int $currentHour, int $startHour, bool $expected): void {
		$this->assertSame($expected, CronService::isWithinMaintenanceWindow($currentHour, $startHour));
	}
}
