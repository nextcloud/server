<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Tests\External;

use OC\Lockdown\LockdownManager;
use OCA\Files_Sharing\External\ExternalShare;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class ExternalShareTest extends TestCase {
	public static function tokens(): array {
		return [
			'full access' => [false, 'secret'],
			'scoped' => [true, ''],
		];
	}

	#[DataProvider('tokens')]
	public function testSerializedShareSecret(bool $scoped, string $expected): void {
		$lockdownManager = $this->createMock(LockdownManager::class);
		$lockdownManager->method('isScoped')->willReturn($scoped);
		$this->overwriteService(LockdownManager::class, $lockdownManager);
		$share = new ExternalShare();
		$share->setRefreshToken('secret');

		$this->assertSame($expected, $share->jsonSerialize()['refresh_token']);
	}
}
