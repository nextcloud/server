<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\Service\ClickSettings;
use OCA\Files\Service\OperationDisplaySettings;
use OCA\Files\Service\UserConfig;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ClickSettingsTest extends TestCase {
	public static function clickModes(): array {
		return [
			'open by default' => [false, null, false],
			'select by default' => [true, null, true],
			'personal choice to open' => [true, '0', false],
			'personal choice to select' => [false, '1', true],
		];
	}

	#[DataProvider('clickModes')]
	public function testEffectiveModeUsesPersonalChoiceBeforeServerDefault(bool $default, ?string $personal, bool $expected): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('getValueBool')
			->with('files', 'select_on_click_default', false)->willReturn($default);
		$clickSettings = new ClickSettings($appConfig, $this->createStub(IUserConfig::class));

		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('reader');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn ($userId, $app, $key, $fallback) => $userId === 'reader'
				&& $app === 'files' && $key === 'select_on_click' && $personal !== null ? $personal : $fallback,
		);
		$operationDisplaySettings = new OperationDisplaySettings($this->createStub(IAppConfig::class), $this->createStub(IUserConfig::class));
		$userConfig = new UserConfig($config, $session, $clickSettings, $operationDisplaySettings, $this->createStub(\OCP\App\IAppManager::class));

		$result = $userConfig->getConfigs();
		$this->assertSame($expected, $result['select_on_click']);
		$this->assertSame($default, $result['select_on_click_default']);
	}

	public function testChangingServerDefaultPreservesPersonalPreferences(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('setValueBool')
			->with('files', 'select_on_click_default', true);
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->never())->method('deleteKey');
		(new ClickSettings($appConfig, $userConfig))->setDefault(true);
	}

	public function testApplyingToEveryoneClearsOnlyTheClickPreference(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('setValueBool');
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())->method('deleteKey')
			->with('files', 'select_on_click');
		(new ClickSettings($appConfig, $userConfig))->applyDefaultToEveryone();
	}
}
