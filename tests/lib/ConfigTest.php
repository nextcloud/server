<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\Config;
use OCP\Files;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;

class ConfigTest extends TestCase {
	public const TESTCONTENT = '<?php $CONFIG=array("foo"=>"bar", "beers" => array("Appenzeller", "Guinness", "Kölsch"), "alcohol_free" => false);';

	private string $configFile;
	private string $randomTmpDir;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$randomTmpDir = Server::get(ITempManager::class)->getTemporaryFolder();
		if ($randomTmpDir === false) {
			throw new \RuntimeException('Could not create temporary directory for ConfigTest');
		}
		$this->randomTmpDir = $randomTmpDir;
		$this->configFile = $this->randomTmpDir . 'testconfig.php';
		file_put_contents($this->configFile, self::TESTCONTENT);
	}

	#[\Override]
	protected function tearDown(): void {
		Files::rmdirr($this->randomTmpDir);
		parent::tearDown();
	}

	private function getConfig(): Config {
		return new Config($this->randomTmpDir, 'testconfig.php');
	}

	public function testGetKeys(): void {
		$expectedConfig = ['foo', 'beers', 'alcohol_free'];
		$this->assertSame($expectedConfig, $this->getConfig()->getKeys());
	}

	#[WithEnvironmentVariable('NC_foo', 'baz')]
	public function testGetKeysDoesNotDuplicateEnvironmentOverrideKey(): void {
		$config = $this->getConfig();

		$this->assertSame(['foo', 'beers', 'alcohol_free'], $config->getKeys());
		$this->assertSame('baz', $config->getValue('foo'));
	}

	#[WithEnvironmentVariable('NC_taste', 'great')]
	public function testGetKeysReturnsEnvironmentKeysIfSet(): void {
		$expectedConfig = ['foo', 'beers', 'alcohol_free', 'taste'];
		$this->assertSame($expectedConfig, $this->getConfig()->getKeys());
	}

	public function testGetValue(): void {
		$config = $this->getConfig();
		$this->assertSame('bar', $config->getValue('foo'));
		$this->assertSame(null, $config->getValue('bar'));
		$this->assertSame('moo', $config->getValue('bar', 'moo'));
		$this->assertSame(false, $config->getValue('alcohol_free', 'someBogusValue'));
		$this->assertSame(['Appenzeller', 'Guinness', 'Kölsch'], $config->getValue('beers', 'someBogusValue'));
		$this->assertSame(['Appenzeller', 'Guinness', 'Kölsch'], $config->getValue('beers'));
	}

	#[WithEnvironmentVariable('NC_foo', 'baz')]
	public function testGetValueReturnsEnvironmentValueIfSet(): void {
		$config = $this->getConfig();
		$this->assertSame('baz', $config->getValue('foo'));
	}

	#[WithEnvironmentVariable('NC_foo', '0')]
	public function testGetValueReturnsEnvironmentValueIfSetToZero(): void {
		$config = $this->getConfig();
		$this->assertSame('0', $config->getValue('foo'));
	}

	#[WithEnvironmentVariable('NC_foo', 'false')]
	public function testGetValueReturnsEnvironmentValueIfSetToFalse(): void {
		$config = $this->getConfig();
		$this->assertSame('false', $config->getValue('foo'));
	}

	public function testSetValue(): void {
		$config = $this->getConfig();
		$config->setValue('foo', 'moo');
		$this->assertSame('moo', $config->getValue('foo'));

		$content = file_get_contents($this->configFile);
		$expected = "<?php\n";
		$expected .= Config::CONF_WARNING;
		$expected .= "\$CONFIG = array (\n  'foo' => 'moo',\n  'beers' => \n  array (\n    0 => 'Appenzeller',\n  "
			. "  1 => 'Guinness',\n    2 => 'Kölsch',\n  ),\n  'alcohol_free' => false,\n);\n";
		$this->assertSame($expected, $content);

		$config->setValue('bar', 'red');
		$config->setValue('apps', ['files', 'gallery']);
		$this->assertSame('red', $config->getValue('bar'));
		$this->assertSame(['files', 'gallery'], $config->getValue('apps'));

		$content = file_get_contents($this->configFile);

		$expected = "<?php\n";
		$expected .= Config::CONF_WARNING;
		$expected .= "\$CONFIG = array (\n  'foo' => 'moo',\n  'beers' => \n  array (\n    0 => 'Appenzeller',\n  "
			. "  1 => 'Guinness',\n    2 => 'Kölsch',\n  ),\n  'alcohol_free' => false,\n  'bar' => 'red',\n  'apps' => \n "
			. " array (\n    0 => 'files',\n    1 => 'gallery',\n  ),\n);\n";
		$this->assertSame($expected, $content);
	}

	public function testSetValueReturnsWhetherConfigChanged(): void {
		$config = $this->getConfig();
		$this->assertTrue($config->setValue('foo', 'moo'));
		$this->assertFalse($config->setValue('foo', 'moo'));
	}

	public function testSetValueWritesValueOverriddenByEnvironment(): void {
		putenv('NC_foo=baz');
		try {
			$this->assertTrue($this->getConfig()->setValue('foo', 'baz'));
		} finally {
			putenv('NC_foo');
		}
		$this->assertSame('baz', $this->getConfig()->getValue('foo'));
	}

	public function testSetValues(): void {
		$config = $this->getConfig();
		$content = file_get_contents($this->configFile);
		$this->assertSame(self::TESTCONTENT, $content);

		// Setting values to their current values or deleting non-existent keys
		// should not rewrite config.php.
		$config->setValues([
			'foo' => 'bar',
			'not_exists' => null,
		]);

		$this->assertSame('bar', $config->getValue('foo'));
		$this->assertSame(null, $config->getValue('not_exists'));
		$content = file_get_contents($this->configFile);
		$this->assertSame(self::TESTCONTENT, $content);

		$config->setValues([
			'foo' => 'moo',
			'alcohol_free' => null,
		]);
		$this->assertSame('moo', $config->getValue('foo'));
		$this->assertSame('missing', $config->getValue('alcohol_free', 'missing'));

		$content = file_get_contents($this->configFile);
		$expected = "<?php\n";
		$expected .= Config::CONF_WARNING;
		$expected .= "\$CONFIG = array (\n  'foo' => 'moo',\n  'beers' => \n  array (\n    0 => 'Appenzeller',\n  "
			. "  1 => 'Guinness',\n    2 => 'Kölsch',\n  ),\n);\n";
		$this->assertSame($expected, $content);
	}

	public function testDeleteKey(): void {
		$config = $this->getConfig();
		$config->deleteKey('foo');
		$this->assertSame('this_was_clearly_not_set_before', $config->getValue('foo', 'this_was_clearly_not_set_before'));
		$content = file_get_contents($this->configFile);

		$expected = "<?php\n";
		$expected .= Config::CONF_WARNING;
		$expected .= "\$CONFIG = array (\n  'beers' => \n  array (\n    0 => 'Appenzeller',\n  "
			. "  1 => 'Guinness',\n    2 => 'Kölsch',\n  ),\n  'alcohol_free' => false,\n);\n";
		$this->assertSame($expected, $content);
	}

	public function testConfigMerge(): void {
		// Create additional config
		$additionalConfig = '<?php $CONFIG=array("php53"=>"totallyOutdated");';
		$additionalConfigPath = $this->randomTmpDir . 'additionalConfig.testconfig.php';
		file_put_contents($additionalConfigPath, $additionalConfig);

		// Reinstantiate the config to force a read-in of the additional configs
		$config = new Config($this->randomTmpDir, 'testconfig.php');

		// Ensure that the config value can be read and the config has not been modified
		$this->assertSame('totallyOutdated', $config->getValue('php53', 'bogusValue'));
		$this->assertSame(self::TESTCONTENT, file_get_contents($this->configFile));

		// Write a new value to the config
		$config->setValue('CoolWebsites', ['demo.owncloud.org', 'owncloud.org', 'owncloud.com']);
		$expected = "<?php\n";
		$expected .= Config::CONF_WARNING;
		$expected .= "\$CONFIG = array (\n  'foo' => 'bar',\n  'beers' => \n  array (\n    0 => 'Appenzeller',\n  "
			. "  1 => 'Guinness',\n    2 => 'Kölsch',\n  ),\n  'alcohol_free' => false,\n  'php53' => 'totallyOutdated',\n  'CoolWebsites' => \n  array (\n  "
			. "  0 => 'demo.owncloud.org',\n    1 => 'owncloud.org',\n    2 => 'owncloud.com',\n  ),\n);\n";
		$this->assertSame($expected, file_get_contents($this->configFile));
	}
}
