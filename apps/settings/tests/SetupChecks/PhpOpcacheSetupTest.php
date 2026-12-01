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
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class PhpOpcacheSetupTest extends TestCase {
	/** @var IL10N|MockObject */
	private $l10n;
	/** @var IURLGenerator|MockObject */
	private $urlGenerator;
	/** @var IniGetWrapper|MockObject */
	private $iniGetWrapper;

	protected function setUp(): void {
		parent::setUp();

		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(function ($message, array $parameters = []) {
				return vsprintf($message, $parameters);
			});
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->expects($this->any())
			->method('linkToDocs')
			->willReturn('');
		$this->iniGetWrapper = $this->createMock(IniGetWrapper::class);
		$this->iniGetWrapper->expects($this->any())
			->method('getBool')
			->willReturnCallback(function (string $key): bool {
				return match ($key) {
					'opcache.enable_cli' => true,
					'opcache.enable' => true,
					'opcache.file_cache_only' => false,
					'opcache.validate_timestamps' => false,
					'opcache.save_comments' => true,
					default => false,
				};
			});
		$this->iniGetWrapper->expects($this->any())
			->method('getString')
			->willReturnCallback(function (string $key): ?string {
				return match ($key) {
					'opcache.restrict_api' => '',
					'disable_functions' => '',
					default => null,
				};
			});
		$this->iniGetWrapper->expects($this->any())
			->method('getNumeric')
			->willReturnCallback(function (string $key): int|float|null {
				return match ($key) {
					'opcache.interned_strings_buffer' => 8,
					'opcache.memory_consumption' => 128,
					'opcache.revalidate_freq' => 2,
					default => null,
				};
			});
	}

	public function testStatusFalseReportsOnlyTheNotWorkingError(): void {
		if (!extension_loaded('Zend OPcache') || opcache_get_status(false) !== false) {
			$this->markTestSkipped('opcache_get_status() does not return false in this environment.');
		}

		$check = new PhpOpcacheSetup($this->l10n, $this->urlGenerator, $this->iniGetWrapper);
		$result = $check->run();
		$this->assertEquals(SetupResult::ERROR, $result->getSeverity());
		$description = (string)$result->getDescription();
		$this->assertStringContainsString('opcache_get_status() returns false', $description);
		$this->assertStringNotContainsString('interned strings', $description);
	}
}
