<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Tests;

use OCA\User_LDAP\Helper;
use OCP\IDBConnection;
use Test\FakeAppConfig;

class HelperTest extends \Test\TestCase {
	private FakeAppConfig $appConfig;

	private Helper $helper;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = new FakeAppConfig();
		$this->helper = new Helper(
			$this->appConfig,
			$this->createMock(IDBConnection::class),
		);
	}

	public function testGetServerConfigurationPrefixes(): void {
		$this->appConfig->setValues(['user_ldap' => [
			'foo' => '',
			'ldap_configuration_active' => '',
			's1ldap_configuration_active' => '',
		]]);

		$result = $this->helper->getServerConfigurationPrefixes(false);

		$this->assertEquals(['', 's1'], $result);
	}

	public function testGetServerConfigurationPrefixesActive(): void {
		$this->appConfig->setValues(['user_ldap' => [
			'foo' => '',
			'ldap_configuration_active' => '',
			's1ldap_configuration_active' => '1',
		]]);

		$result = $this->helper->getServerConfigurationPrefixes(true);

		$this->assertEquals(['s1'], $result);
	}

	public function testGetServerConfigurationHostFromAppKeys(): void {
		$this->appConfig->setValues(['user_ldap' => [
			'foo' => '',
			'ldap_host' => 'example.com',
			's1ldap_host' => 'foo.bar.com',
			's02ldap_host' => '',
			'ldap_configuration_active' => '',
			's1ldap_configuration_active' => '',
			's02ldap_configuration_active' => '',
		]]);

		$result = $this->helper->getServerConfigurationHosts();

		$this->assertEquals([
			'' => 'example.com',
			's1' => 'foo.bar.com',
			's02' => '',
		], $result);
	}

	public function testGetServerConfigurationHost(): void {
		$this->appConfig->setValues(['user_ldap' => [
			'configuration_prefixes' => ['', 's1', 's02'],
			'ldap_host' => 'example.com',
			's1ldap_host' => 'foo.bar.com',
		]]);

		$result = $this->helper->getServerConfigurationHosts();

		$this->assertEquals([
			'' => 'example.com',
			's1' => 'foo.bar.com',
			's02' => '',
		], $result);
	}
}
