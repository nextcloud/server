<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\SetupChecks;

use bantu\IniGetWrapper\IniGetWrapper;
use OCA\Settings\SetupChecks\PhpMaxFileSize;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class PhpMaxFileSizeTest extends TestCase {
	private IL10N&MockObject $l10n;
	private IURLGenerator&MockObject $urlGenerator;
	private IniGetWrapper&MockObject $iniGetWrapper;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(fn (string $message, array $replace = []): string => vsprintf($message, $replace));
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->expects($this->any())
			->method('linkToDocs')
			->willReturn('https://docs.example.com');
		$this->iniGetWrapper = $this->createMock(IniGetWrapper::class);
	}

	public static function dataTimeLimits(): array {
		return [
			'both above recommended' => ['3600', '3600', SetupResult::SUCCESS],
			'both unlimited zero' => ['0', '0', SetupResult::SUCCESS],
			'input unlimited zero, execution valid' => ['0', '3600', SetupResult::SUCCESS],
			'input valid, execution unlimited zero' => ['3600', '0', SetupResult::SUCCESS],
			'input -1 uses unlimited zero execution' => ['-1', '0', SetupResult::SUCCESS],
			'input -1 uses unlimited -1 execution' => ['-1', '-1', SetupResult::SUCCESS],
			'input -1 uses valid execution' => ['-1', '3600', SetupResult::SUCCESS],
			'input -1 uses low execution' => ['-1', '30', SetupResult::WARNING],
			'input low, execution unlimited zero' => ['60', '0', SetupResult::WARNING],
			'input unlimited zero, execution low' => ['0', '60', SetupResult::WARNING],
		];
	}

	#[DataProvider('dataTimeLimits')]
	public function testTimeLimits(string $maxInputTime, string $maxExecutionTime, string $expectedSeverity): void {
		$this->iniGetWrapper->expects($this->any())
			->method('getString')
			->willReturnMap([
				['upload_max_filesize', '16G'],
				['post_max_size', '16G'],
				['max_input_time', $maxInputTime],
				['max_execution_time', $maxExecutionTime],
			]);

		$check = new PhpMaxFileSize($this->l10n, $this->urlGenerator, $this->iniGetWrapper);
		$result = $check->run();

		$this->assertSame($expectedSeverity, $result->getSeverity());
	}
}
