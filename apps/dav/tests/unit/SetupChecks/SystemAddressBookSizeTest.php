<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\SetupChecks;

use OCA\DAV\AppInfo\Application;
use OCA\DAV\ConfigLexicon;
use OCA\DAV\SetupChecks\SystemAddressBookSize;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\FakeAppConfig;
use Test\TestCase;

class SystemAddressBookSizeTest extends TestCase {
	private FakeAppConfig $appConfig;
	private IUserManager&MockObject $userManager;
	private IL10N&MockObject $l10n;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = new FakeAppConfig(lexicons: [Application::APP_ID => new ConfigLexicon()]);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(fn ($text, $parameters = []) => vsprintf($text, $parameters));
	}

	public function testSystemAddressBookDisabled() {
		$this->appConfig->setValueBool(Application::APP_ID, ConfigLexicon::SYSTEM_ADDRESSBOOK_EXPOSED, false);

		$check = new SystemAddressBookSize($this->appConfig, $this->userManager, $this->l10n);
		$result = $check->run();
		$this->assertEquals('success', $result->getSeverity());
		$this->assertStringContainsString('disabled', $result->getDescription());
	}

	public function testSystemAddressBookOverLimit() {
		$this->userManager->method('countSeenUsers')
			->willReturn(6000);

		$check = new SystemAddressBookSize($this->appConfig, $this->userManager, $this->l10n);
		$result = $check->run();
		$this->assertEquals('warning', $result->getSeverity());
		$this->assertStringContainsString('more than the configured limit', $result->getDescription());
	}

	public function testSystemAddressBookUnderConfiguredLimit() {
		$this->appConfig->setValueInt(Application::APP_ID, 'system_addressbook_limit', 7000);
		$this->userManager->method('countSeenUsers')
			->willReturn(6000);

		$check = new SystemAddressBookSize($this->appConfig, $this->userManager, $this->l10n);
		$result = $check->run();
		$this->assertEquals('success', $result->getSeverity());
		$this->assertStringContainsString('less than the configured limit', $result->getDescription());
	}
}
