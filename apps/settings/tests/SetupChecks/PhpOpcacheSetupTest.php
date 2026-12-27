<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\SetupChecks;

use bantu\IniGetWrapper\IniGetWrapper;
use OCA\Settings\SetupChecks\PhpOpcacheSetup;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class PhpOpcacheSetupTest extends TestCase {
	private PhpOpcacheSetup $check;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->check = new PhpOpcacheSetup(
			$this->createMock(IL10N::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(IniGetWrapper::class),
		);
	}

	public static function dataHasChangedPreloadedScripts(): array {
		$script = \OC::$SERVERROOT . '/version.php';
		$changed = filectime($script);
		return [
			'no preloading' => [null, $changed - 1, false],
			'unchanged' => [[$script], $changed + 1, false],
			'changed' => [[$script], $changed - 1, true],
			'deleted' => [[\OC::$SERVERROOT . '/deleted.php'], $changed + 1, true],
			'other application' => [['/other/deleted.php'], $changed + 1, false],
		];
	}

	#[DataProvider('dataHasChangedPreloadedScripts')]
	public function testHasChangedPreloadedScripts(?array $scripts, int $startTime, bool $expected): void {
		$status = ['opcache_statistics' => ['start_time' => $startTime]];
		if ($scripts !== null) {
			$status['preload_statistics'] = ['scripts' => $scripts];
		}

		$this->assertSame($expected, self::invokePrivate($this->check, 'hasChangedPreloadedScripts', [$status]));
	}
}
