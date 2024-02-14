<?php

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2015 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Settings\Tests\Controller;

use OC\IntegrityCheck\Checker;
use OCA\Settings\Controller\CheckSetupController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\SetupCheck\ISetupCheckManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * Class CheckSetupControllerTest
 *
 * @package Tests\Settings\Controller
 */
class CheckSetupControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private IURLGenerator&MockObject $urlGenerator;
	private Checker&MockObject $checker;
	private ISetupCheckManager&MockObject $setupCheckManager;
	private CheckSetupController $checkSetupController;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->checker = $this->createMock(Checker::class);
		$this->setupCheckManager = $this->createMock(ISetupCheckManager::class);
		$this->checkSetupController = new CheckSetupController(
			'settings',
			$this->request,
			$this->urlGenerator,
			$this->checker,
			$this->setupCheckManager,
		);
	}

	public function testCheck(): void {
		$this->setupCheckManager->expects(self::once())
			->method('runAll')
			->willReturn(['category' => [], 'other' => []]);

		$expected = new DataResponse(
			[
				'category' => [],
				'other' => [],
			]
		);
		$this->assertEquals($expected, $this->checkSetupController->check());
	}

	public function testRescanFailedIntegrityCheck(): void {
		$this->checker
			->expects($this->once())
			->method('runInstanceVerification');
		$this->urlGenerator
			->expects($this->once())
			->method('linkToRoute')
			->with('settings.AdminSettings.index')
			->willReturn('/admin');

		$expected = new RedirectResponse('/admin');
		$this->assertEquals($expected, $this->checkSetupController->rescanFailedIntegrityCheck());
	}

	public function testGetFailedIntegrityCheckDisabled(): void {
		$this->checker
			->expects($this->once())
			->method('isCodeCheckEnforced')
			->willReturn(false);

		$expected = new DataDisplayResponse('Integrity checker has been disabled. Integrity cannot be verified.');
		$this->assertEquals($expected, $this->checkSetupController->getFailedIntegrityCheckFiles());
	}

	public function testGetFailedIntegrityCheckFilesWithNoErrorsFound(): void {
		$this->checker
			->expects($this->once())
			->method('isCodeCheckEnforced')
			->willReturn(true);
		$this->checker
			->expects($this->once())
			->method('getResults')
			->willReturn([]);

		$expected = new DataDisplayResponse(
			'No errors have been found.',
			Http::STATUS_OK,
			[
				'Content-Type' => 'text/plain',
			]
		);
		$this->assertEquals($expected, $this->checkSetupController->getFailedIntegrityCheckFiles());
	}

	public function testGetFailedIntegrityCheckFilesWithSomeErrorsFound(): void {
		$this->checker
			->expects($this->once())
			->method('isCodeCheckEnforced')
			->willReturn(true);
		$this->checker
			->expects($this->once())
			->method('getResults')
			->willReturn([
				'core' => [
					'EXTRA_FILE' => ['/testfile' => []],
					'INVALID_HASH' => [
						'/lib/private/integritycheck/checker.php' => [
							'expected' => 'c5a03bac',
							'current' => '88a3a92c',
						],
					],
				],
				'bookmarks' => [
					'EXCEPTION' => [
						'class' => 'OC\\IntegrityCheck\\Exceptions\\InvalidSignatureException',
						'message' => 'Signature data not found.',
					],
				],
			]);

		$expected = new DataDisplayResponse(
			<<<'JSON'
				{
				    "core": {
				        "EXTRA_FILE": {
				            "\/testfile": []
				        },
				        "INVALID_HASH": {
				            "\/lib\/private\/integritycheck\/checker.php": {
				                "expected": "c5a03bac",
				                "current": "88a3a92c"
				            }
				        }
				    },
				    "bookmarks": {
				        "EXCEPTION": {
				            "class": "OC\\IntegrityCheck\\Exceptions\\InvalidSignatureException",
				            "message": "Signature data not found."
				        }
				    }
				}
				JSON,
			Http::STATUS_OK,
			[
				'Content-Type' => 'text/plain',
			]
		);
		$this->assertEquals($expected, $this->checkSetupController->getFailedIntegrityCheckFiles());
	}
}
