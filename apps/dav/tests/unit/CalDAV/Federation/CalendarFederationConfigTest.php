<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Federation;

use OCA\DAV\AppInfo\Application;
use OCA\DAV\CalDAV\Federation\CalendarFederationConfig;
use OCA\DAV\ConfigLexicon;
use OCP\GlobalScale\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\FakeAppConfig;
use Test\TestCase;

class CalendarFederationConfigTest extends TestCase {
	private CalendarFederationConfig $config;

	private FakeAppConfig $appConfig;
	private IConfig&MockObject $gsConfig;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = new FakeAppConfig();
		$this->gsConfig = $this->createMock(IConfig::class);

		$this->config = new CalendarFederationConfig(
			$this->appConfig,
			$this->gsConfig,
		);
	}

	public function testEnabledByDefault(): void {
		$this->assertTrue($this->config->isFederationEnabled());
		$this->assertTrue($this->config->isOutgoingServer2serverShareEnabled());
		$this->assertTrue($this->config->isIncomingServer2serverShareEnabled());
		$this->assertTrue($this->config->isTrustedShareAutoAcceptEnabled());
	}

	public static function provideIsFederationEnabledData(): array {
		return [
			[true],
			[false],
		];
	}

	#[DataProvider(methodName: 'provideIsFederationEnabledData')]
	public function testIsFederationEnabled(bool $configValue): void {
		$this->appConfig->setValueBool(Application::APP_ID, ConfigLexicon::ENABLE_CALENDAR_FEDERATION, $configValue);

		$this->assertEquals($configValue, $this->config->isFederationEnabled());
	}

	public static function provideIsOutgoingServer2serverShareEnabledData(): array {
		return [
			[false, false, false],
			[false, true, true],
			[true, false, false],
			[true, false, false],
		];
	}

	#[DataProvider(methodName: 'provideIsOutgoingServer2serverShareEnabledData')]
	public function testIsOutgoingServer2serverShareEnabled(
		bool $globalScaleEnabled,
		bool $expected,
		bool $configValue,
	): void {
		$this->gsConfig->expects(self::once())
			->method('onlyInternalFederation')
			->willReturn($globalScaleEnabled);

		$this->appConfig->setValueMixed('files_sharing', 'outgoing_server2server_share_enabled', $configValue ? 'yes' : 'no');

		$this->assertEquals($expected, $this->config->isOutgoingServer2serverShareEnabled());
	}

	public static function provideIsIncomingServer2serverShareEnabledData(): array {
		return [
			[false, false, false],
			[false, true, true],
			[true, false, false],
			[true, false, true],
		];
	}

	#[DataProvider(methodName: 'provideIsIncomingServer2serverShareEnabledData')]
	public function testIsIncomingServer2serverShareEnabled(
		bool $globalScaleEnabled,
		bool $expected,
		bool $configValue,
	): void {
		$this->gsConfig->expects(self::once())
			->method('onlyInternalFederation')
			->willReturn($globalScaleEnabled);

		$this->appConfig->setValueMixed('files_sharing', 'incoming_server2server_share_enabled', $configValue ? 'yes' : 'no');

		$this->assertEquals($expected, $this->config->isIncomingServer2serverShareEnabled());
	}

	public static function provideIsTrustedShareAutoAcceptEnabledData(): array {
		return [
			[true],
			[false],
		];
	}

	#[DataProvider(methodName: 'provideIsTrustedShareAutoAcceptEnabledData')]
	public function testIsTrustedShareAutoAcceptEnabled(bool $configValue): void {
		$this->appConfig->setValueMixed('files_sharing', 'federatedTrustedShareAutoAccept', $configValue ? 'yes' : 'no');

		$this->assertEquals($configValue, $this->config->isTrustedShareAutoAcceptEnabled());
	}
}
