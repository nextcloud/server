<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\SetupChecks;

use OC\IntegrityCheck\Checker;
use OCA\Settings\SetupChecks\CodeIntegrity;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CodeIntegrityTest extends TestCase {

	private IL10N&MockObject $l10n;
	private IURLGenerator&MockObject $urlGenerator;
	private Checker&MockObject $checker;

	protected function setUp(): void {
		parent::setUp();

		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(function ($message, array $replace) {
				return vsprintf($message, $replace);
			});
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->checker = $this->createMock(Checker::class);
	}

	public function testSkipOnDisabled(): void {
		$this->checker->expects($this->atLeastOnce())
			->method('isCodeCheckEnforced')
			->willReturn(false);

		$check = new CodeIntegrity(
			$this->l10n,
			$this->urlGenerator,
			$this->checker,
		);
		$this->assertEquals(SetupResult::INFO, $check->run()->getSeverity());
	}

	public function testSuccessOnEmptyResults(): void {
		$this->checker->expects($this->atLeastOnce())
			->method('isCodeCheckEnforced')
			->willReturn(true);
		$this->checker->expects($this->atLeastOnce())
			->method('getResults')
			->willReturn([]);
		$this->checker->expects(($this->atLeastOnce()))
			->method('hasPassedCheck')
			->willReturn(true);

		$check = new CodeIntegrity(
			$this->l10n,
			$this->urlGenerator,
			$this->checker,
		);
		$this->assertEquals(SetupResult::SUCCESS, $check->run()->getSeverity());
	}

	public function testCheckerIsReRunWithoutResults(): void {
		$this->checker->expects($this->atLeastOnce())
			->method('isCodeCheckEnforced')
			->willReturn(true);
		$this->checker->expects($this->atLeastOnce())
			->method('getResults')
			->willReturn(null);
		$this->checker->expects(($this->atLeastOnce()))
			->method('hasPassedCheck')
			->willReturn(true);

		// This is important and must be called
		$this->checker->expects($this->once())
			->method('runInstanceVerification');

		$check = new CodeIntegrity(
			$this->l10n,
			$this->urlGenerator,
			$this->checker,
		);
		$this->assertEquals(SetupResult::SUCCESS, $check->run()->getSeverity());
	}

	public function testCheckerIsNotReReInAdvance(): void {
		$this->checker->expects($this->atLeastOnce())
			->method('isCodeCheckEnforced')
			->willReturn(true);
		$this->checker->expects($this->atLeastOnce())
			->method('getResults')
			->willReturn(['mocked']);
		$this->checker->expects(($this->atLeastOnce()))
			->method('hasPassedCheck')
			->willReturn(true);

		// There are results thus this must never be called
		$this->checker->expects($this->never())
			->method('runInstanceVerification');

		$check = new CodeIntegrity(
			$this->l10n,
			$this->urlGenerator,
			$this->checker,
		);
		$this->assertEquals(SetupResult::SUCCESS, $check->run()->getSeverity());
	}

	public function testErrorOnMissingIntegrity(): void {
		$this->checker->expects($this->atLeastOnce())
			->method('isCodeCheckEnforced')
			->willReturn(true);
		$this->checker->expects($this->atLeastOnce())
			->method('getResults')
			->willReturn([
				'core' => [
					'EXTRA_FILE' => ['/core/extra_file.php' => []],
					'INVALID_HASH' => [
						'/lib/base.php' => ['expected' => 'abc', 'current' => 'def'],
					],
				],
				'bookmarks' => [
					'EXCEPTION' => [
						'class' => 'OC\\IntegrityCheck\\Exceptions\\InvalidSignatureException',
						'message' => 'Signature data not found.',
					],
				],
			]);
		$this->checker->expects(($this->atLeastOnce()))
			->method('hasPassedCheck')
			->willReturn(false);

		$check = new CodeIntegrity(
			$this->l10n,
			$this->urlGenerator,
			$this->checker,
		);
		$result = $check->run();
		$this->assertEquals(SetupResult::ERROR, $result->getSeverity());

		$description = $result->getDescription();
		$this->assertStringContainsString("\n\n#### Technical information\n", $description);
		$this->assertStringContainsString("- core\n", $description);
		$this->assertStringContainsString("\t- Unexpected file\n\t\t- '/core/extra\\_file\\.php'\n", $description);
		$this->assertStringContainsString("\t- Invalid file (hash mismatch)\n\t\t- '/lib/base\\.php'\n", $description);
		$this->assertStringContainsString("- bookmarks\n\t- Exception\n", $description);
		$this->assertStringContainsString("\t\t- Signature data not found\\.\n", $description);
	}

	public function testNumericFileNameIsListed(): void {
		$this->checker->expects($this->atLeastOnce())
			->method('isCodeCheckEnforced')
			->willReturn(true);
		$this->checker->expects($this->atLeastOnce())
			->method('getResults')
			->willReturn([
				'core' => [
					'EXTRA_FILE' => ['123' => ['expected' => '', 'current' => 'abc']],
				],
			]);
		$this->checker->expects(($this->atLeastOnce()))
			->method('hasPassedCheck')
			->willReturn(false);

		$check = new CodeIntegrity(
			$this->l10n,
			$this->urlGenerator,
			$this->checker,
		);
		$result = $check->run();
		$this->assertEquals(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString("\t- Unexpected file\n\t\t- '123'\n", $result->getDescription());
	}
}
