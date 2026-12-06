<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\ConfigLexicon;
use OCA\Files\Controller\OperationDisplayController;
use OCA\Files\Service\ClickSettings;
use OCA\Files\Service\OperationDisplaySettings;
use OCA\Files\Service\UserConfig;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\Route;
use OCP\AppFramework\Http\Attribute\SubAdminRequired;
use OCP\Config\IUserConfig;
use OCP\Config\Lexicon\Entry;
use OCP\Config\ValueType;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OperationDisplaySettingsTest extends TestCase {

	public static function displayModes(): array {
		return [
			'inherit legacy' => [false, null, false],
			'inherit beta' => [true, null, true],
			'personal legacy stays when server defaults to beta' => [true, '0', false],
			'personal beta stays when server defaults to legacy' => [false, '1', true],
		];
	}

	#[DataProvider('displayModes')]
	public function testEffectiveDisplayModeUsesPersonalChoiceBeforeServerDefault(bool $default, ?string $personal, bool $expected): void {
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(static fn ($app, $key, $fallback) => $key === 'operations_beta_default' ? $default : $fallback);
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn ($userId, $app, $key, $fallback) => $userId === 'reader'
				&& $app === 'files' && $key === 'operations_beta' && $personal !== null ? $personal : $fallback,
		);

		$result = $this->makeUserConfig($config, $appConfig)->getConfigs();

		$this->assertSame($expected, $result['operations_beta']);
		$this->assertSame($default, $result['operations_beta_default']);
	}

	public function testSettingThePersonalChoicePersistsOnlyThatChoice(): void {
		$config = $this->createMock(IConfig::class);
		$config->expects($this->once())->method('setUserValue')->with('reader', 'files', 'operations_beta', '0');

		$this->makeUserConfig($config, $this->createStub(IAppConfig::class))->setConfig('operations_beta', '0');
	}

	public function testPersonalConfigCannotSetTheServerDefault(): void {
		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())->method('setUserValue');
		$this->expectException(\InvalidArgumentException::class);

		$this->makeUserConfig($config, $this->createStub(IAppConfig::class))->setConfig('operations_beta_default', '1');
	}

	public function testSettingTheDefaultViaOcsPreservesPersonalChoices(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('setValueBool')->with('files', 'operations_beta_default', true);
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->never())->method('deleteKey');
		$controller = new OperationDisplayController('files', $this->createStub(IRequest::class), new OperationDisplaySettings($appConfig, $userConfig));

		$this->assertSame(['enabled' => true], $controller->setDefault(true)->getData());
	}

	public function testApplyingTheDefaultViaOcsClearsOnlyPersonalOperationDisplayChoices(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('setValueBool');
		$appConfig->expects($this->once())->method('getValueBool')->with('files', 'operations_beta_default', false)->willReturn(true);
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())->method('deleteKey')->with('files', 'operations_beta');
		$controller = new OperationDisplayController('files', $this->createStub(IRequest::class), new OperationDisplaySettings($appConfig, $userConfig));

		$this->assertSame(['enabled' => true], $controller->applyDefault()->getData());
	}

	public static function ocsRoutes(): array {
		return [
			'behaviour default' => ['setBehaviour', 'PUT', '/api/v1/operation-display/behaviour/{key}'],
			'behaviour reset' => ['applyBehaviour', 'POST', '/api/v1/operation-display/behaviour/{key}/apply-default'],
			'set default' => ['setDefault', 'PUT', '/api/v1/operation-display/default'],
			'apply default' => ['applyDefault', 'POST', '/api/v1/operation-display/apply-default'],
		];
	}

	#[DataProvider('ocsRoutes')]
	public function testOperationDisplayRoutesRequireAnAdministrator(string $method, string $verb, string $url): void {
		$reflection = new \ReflectionMethod(OperationDisplayController::class, $method);
		$this->assertSame([], $reflection->getAttributes(AuthorizedAdminSetting::class));
		$this->assertSame([], $reflection->getAttributes(NoAdminRequired::class));
		$this->assertSame([], $reflection->getAttributes(NoCSRFRequired::class));
		$this->assertSame([], $reflection->getAttributes(SubAdminRequired::class));
		$this->assertSame([], $reflection->getAttributes(PublicPage::class));
		$attributes = $reflection->getAttributes(Route::class, \ReflectionAttribute::IS_INSTANCEOF);
		$this->assertCount(1, $attributes);
		$route = $attributes[0]->newInstance();
		$this->assertSame(Route::TYPE_API, $route->getType());
		$this->assertSame(['verb' => $verb, 'url' => $url], $route->toArray());
	}

	public function testLexiconDefinesTheServerDefaultAndTheOptionalPersonalChoice(): void {
		$lexicon = new ConfigLexicon();
		$keyAndType = static fn (Entry $entry) => [$entry->getKey(), $entry->getValueType()];

		$this->assertContains(['operations_beta_default', ValueType::BOOL], array_map($keyAndType, $lexicon->getAppConfigs()));
		$this->assertContains(['operations_beta', ValueType::STRING], array_map($keyAndType, $lexicon->getUserConfigs()));
	}

	public function testDisabledTrashRequiresConfirmationEvenWithPersonalOptOut(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(static fn ($user, $app, $key, $default) => $key === 'show_dialog_deletion' ? '0' : $default);
		$prefs = $this->makeUserConfig($config, $this->createStub(IAppConfig::class), false);
		$this->assertTrue($prefs->getConfigs()['show_dialog_deletion']);
		$this->expectException(\InvalidArgumentException::class);
		$prefs->setConfig('show_dialog_deletion', false);
	}

	private function makeUserConfig(IConfig $config, IAppConfig $appConfig, bool $trash = true): UserConfig {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('reader');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$userConfig = $this->createStub(IUserConfig::class);

		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn($trash);
		return new UserConfig(
			$config,
			$session,
			new ClickSettings($this->createStub(IAppConfig::class), $userConfig),
			new OperationDisplaySettings($appConfig, $userConfig),
			$apps,
		);
	}
}
