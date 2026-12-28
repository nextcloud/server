<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Tests\Settings;

use OCA\User_LDAP\Configuration;
use OCA\User_LDAP\Settings\Admin;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\Server;
use OCP\Template\ITemplateManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * @package OCA\User_LDAP\Tests\Settings
 */
class AdminTest extends TestCase {
	private IL10N&MockObject $l10n;
	private ITemplateManager $templateManager;
	private IInitialState&MockObject $initialState;
	private IAppConfig&MockObject $appConfig;
	private Admin $admin;

	protected function setUp(): void {
		parent::setUp();
		$this->l10n = $this->createMock(IL10N::class);
		$this->templateManager = Server::get(ITemplateManager::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->admin = new Admin(
			$this->l10n,
			$this->templateManager,
			$this->initialState,
			$this->appConfig,
		);
	}

	#[Group('DB')]
	public function testGetForm(): void {
		$parameters = [];

		// assign default values
		$config = new Configuration('', false);
		$defaults = $config->getDefaults();
		foreach ($defaults as $key => $default) {
			$parameters[$key . '_default'] = $default;
		}

		$expected = new TemplateResponse('user_ldap', 'settings', $parameters);
		$this->assertEquals($expected, $this->admin->getForm());
	}

	#[Group('DB')]
	public function testGetFormProvidesMarkRemnantsAsDisabled(): void {
		$this->appConfig->method('getAppValueBool')
			->with('backend_mark_remnants_as_disabled')
			->willReturn(true);
		$initialState = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value) use (&$initialState): void {
				$initialState[$key] = $value;
			});

		$this->admin->getForm();
		$this->assertTrue($initialState['markRemnantsAsDisabled']);
	}

	public function testGetSection(): void {
		$this->assertSame('ldap', $this->admin->getSection());
	}

	public function testGetPriority(): void {
		$this->assertSame(5, $this->admin->getPriority());
	}
}
