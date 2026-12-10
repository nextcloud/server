<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Tests\Migration;

use OC\AppFramework\Services\AppConfig;
use OCA\User_LDAP\Migration\RearrangeMarkRemnantsAsDisabled;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group(name: 'DB')]
class RearrangeMarkRemnantsAsDisabledTest extends TestCase {
	private const KEYS = [
		'ldap_mark_remnants_as_disabled',
		's01ldap_mark_remnants_as_disabled',
		's02ldap_mark_remnants_as_disabled',
		'backend_mark_remnants_as_disabled',
	];

	private IAppConfig $appConfig;
	private RearrangeMarkRemnantsAsDisabled $repairStep;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = Server::get(IAppConfig::class);
		$this->repairStep = new RearrangeMarkRemnantsAsDisabled(
			new AppConfig(Server::get(IConfig::class), $this->appConfig, 'user_ldap'),
		);
		$this->deleteKeys();
	}

	protected function tearDown(): void {
		$this->deleteKeys();
		parent::tearDown();
	}

	private function deleteKeys(): void {
		foreach (self::KEYS as $key) {
			$this->appConfig->deleteKey('user_ldap', $key);
		}
	}

	public static function dataRun(): array {
		return [
			'no configuration' => [[], false],
			'all disabled' => [['ldap_mark_remnants_as_disabled' => '0', 's01ldap_mark_remnants_as_disabled' => '0'], false],
			'enabled for one configuration' => [['ldap_mark_remnants_as_disabled' => '0', 's01ldap_mark_remnants_as_disabled' => '1', 's02ldap_mark_remnants_as_disabled' => '0'], true],
		];
	}

	#[DataProvider('dataRun')]
	public function testRun(array $oldValues, bool $expected): void {
		$config = Server::get(IConfig::class);
		foreach ($oldValues as $key => $value) {
			$config->setAppValue('user_ldap', $key, $value);
		}

		$this->repairStep->run($this->createMock(IOutput::class));

		$this->assertSame($expected, $this->appConfig->getValueBool('user_ldap', 'backend_mark_remnants_as_disabled', !$expected));
		foreach (array_keys($oldValues) as $key) {
			$this->assertFalse($this->appConfig->hasKey('user_ldap', $key), $key . ' should have been removed');
		}
	}

	public function testRunKeepsExistingGlobalValue(): void {
		$this->appConfig->setValueBool('user_ldap', 'backend_mark_remnants_as_disabled', false);
		Server::get(IConfig::class)->setAppValue('user_ldap', 's01ldap_mark_remnants_as_disabled', '1');

		$this->repairStep->run($this->createMock(IOutput::class));

		$this->assertFalse($this->appConfig->getValueBool('user_ldap', 'backend_mark_remnants_as_disabled'));
	}
}
