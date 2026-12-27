<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Snowflake;

use OC\Snowflake\APCuSequence;
use OCP\Snowflake\ISnowflakeGenerator;

/**
 * @package Test
 */
class APCuTest extends ISequenceBase {
	private string $path;

	#[\Override]
	public function setUp():void {
		parent::setUp();

		$this->sequence = new APCuSequence();
	}

	public function testNextIdReturnsFalseInRestartSecond(): void {
		if (!function_exists('apcu_enabled') || !apcu_enabled()) {
			$this->markTestSkipped('APCu is not enabled');
		}

		apcu_clear_cache();
		$startTime = (int)apcu_cache_info(true)['start_time'];

		// $seconds is relative to TS_OFFSET, while APCu reports Unix time.
		$this->assertFalse($this->sequence->nextId(42, $startTime - ISnowflakeGenerator::TS_OFFSET, 0));
	}
}
