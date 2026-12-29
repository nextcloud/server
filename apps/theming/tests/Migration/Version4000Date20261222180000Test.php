<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Migration;

use OCA\Theming\AppInfo\Application;
use OCA\Theming\Migration\Version4000Date20261222180000;
use OCP\Config\IUserConfig;
use OCP\DB\ISchemaWrapper;
use OCP\IConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class Version4000Date20261222180000Test extends TestCase {
	private IUserConfig&MockObject $userConfig;
	private IConfig&MockObject $config;
	private Version4000Date20261222180000 $migration;

	/** @var array<string, array<string, string>> */
	private array $stored = [];

	protected function setUp(): void {
		parent::setUp();

		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->config = $this->createMock(IConfig::class);
		$this->migration = new Version4000Date20261222180000($this->userConfig, $this->config);
		$this->stored = [];

		$this->userConfig->method('hasKey')
			->willReturnCallback(fn (string $userId, string $app, string $key): bool => isset($this->stored[$userId][$key]));
		$this->config->method('setUserValue')
			->willReturnCallback(function (string $userId, string $app, string $key, string $value): void {
				$this->stored[$userId][$key] = $value;
			});
	}

	public static function dataLegacyAppearances(): array {
		return [
			['["light"]', 'light', 'no', '["default"]'],
			['["dark"]', 'dark', 'no', '["default"]'],
			['["light-highcontrast"]', 'light', 'yes', '["default"]'],
			['["dark-highcontrast"]', 'dark', 'yes', '["default"]'],
			['["highcontrast"]', 'default', 'yes', '["default"]'],
			['["dark","opendyslexic"]', 'dark', 'no', '["default","opendyslexic"]'],
			['["highcontrast","reduced-motion"]', 'default', 'yes', '["default","reduced-motion"]'],
			['["default","dark-highcontrast","opendyslexic","reduced-motion"]', 'dark', 'yes', '["default","opendyslexic","reduced-motion"]'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataLegacyAppearances')]
	public function testMigratesLegacyAppearance(string $enabledThemes, string $colorSchema, string $highContrast, string $expectedEnabledThemes): void {
		$this->userConfig->method('getValuesByUsers')
			->with(Application::APP_ID, 'enabled-themes')
			->willReturn(['alice' => $enabledThemes]);

		$this->runMigration();

		$this->assertSame($colorSchema, $this->stored['alice']['color_schema']);
		$this->assertSame($highContrast, $this->stored['alice']['high_contrast']);
		$this->assertSame($expectedEnabledThemes, $this->stored['alice']['enabled-themes']);
	}

	public function testLeavesAlreadyMigratedUsersUnchanged(): void {
		$this->stored['alice'] = [
			'color_schema' => 'light',
			'high_contrast' => 'no',
			'enabled-themes' => '["default","opendyslexic"]',
		];
		$this->userConfig->method('getValuesByUsers')
			->with(Application::APP_ID, 'enabled-themes')
			->willReturn(['alice' => '["default","opendyslexic"]']);

		$this->runMigration();

		$this->assertSame([
			'color_schema' => 'light',
			'high_contrast' => 'no',
			'enabled-themes' => '["default","opendyslexic"]',
		], $this->stored['alice']);
	}

	public function testKeepsExistingAppearancePreferences(): void {
		$this->stored['alice'] = [
			'color_schema' => 'light',
			'high_contrast' => 'no',
		];
		$this->userConfig->method('getValuesByUsers')
			->with(Application::APP_ID, 'enabled-themes')
			->willReturn(['alice' => '["dark","opendyslexic"]']);

		$this->runMigration();

		$this->assertSame('light', $this->stored['alice']['color_schema']);
		$this->assertSame('no', $this->stored['alice']['high_contrast']);
		$this->assertSame('["default","opendyslexic"]', $this->stored['alice']['enabled-themes']);
	}

	public function testSkipsInvalidEnabledThemes(): void {
		$this->userConfig->method('getValuesByUsers')
			->with(Application::APP_ID, 'enabled-themes')
			->willReturn([
				'alice' => 'not-json',
				'bob' => '["opendyslexic"]',
			]);

		$this->runMigration();

		$this->assertSame([], $this->stored);
	}

	private function runMigration(): void {
		$output = $this->createMock(IOutput::class);
		$this->migration->postSchemaChange($output, fn () => $this->createMock(ISchemaWrapper::class), []);
	}
}
