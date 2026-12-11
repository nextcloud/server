<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\AppConfig;
use OC\Core\AppInfo\ConfigLexicon;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\Exceptions\AppConfigUnknownKeyException;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the same scenarios against \OC\AppConfig and FakeAppConfig,
 * so the fake cannot drift away from the real implementation.
 */
#[Group(name: 'DB')]
class FakeAppConfigTest extends TestCase {
	private const APP = 'fakeappconfigtest';
	private const APP2 = 'fakeappconfigtest2';

	private AppConfig|FakeAppConfig $config;

	public static function implementations(): array {
		return [
			'real' => [AppConfig::class],
			'fake' => [FakeAppConfig::class],
		];
	}

	private function init(string $implementation): void {
		$this->config = $implementation === FakeAppConfig::class
			? new FakeAppConfig(lexicons: ['core' => new ConfigLexicon()])
			: Server::get(AppConfig::class);
	}

	/** Simulates a new request: the real implementation reloads from the database. */
	private function reload(): void {
		$this->config->clearCache();
	}

	#[\Override]
	protected function tearDown(): void {
		$real = Server::get(AppConfig::class);
		$real->deleteApp(self::APP);
		$real->deleteApp(self::APP2);
		$real->deleteKey('core', ConfigLexicon::OCM_DISCOVERY_ENABLED);
		parent::tearDown();
	}

	#[DataProvider('implementations')]
	public function testTypedValues(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueString(self::APP, 'string', 'foo');
		$this->config->setValueInt(self::APP, 'int', 42);
		$this->config->setValueFloat(self::APP, 'float', 4.2);
		$this->config->setValueBool(self::APP, 'bool', true);
		$this->config->setValueArray(self::APP, 'array', ['a' => 1]);
		$this->reload();

		$this->assertSame('foo', $this->config->getValueString(self::APP, 'string'));
		$this->assertSame(42, $this->config->getValueInt(self::APP, 'int'));
		$this->assertSame(4.2, $this->config->getValueFloat(self::APP, 'float'));
		$this->assertTrue($this->config->getValueBool(self::APP, 'bool'));
		$this->assertSame(['a' => 1], $this->config->getValueArray(self::APP, 'array'));
		$this->assertSame('default', $this->config->getValueString(self::APP, 'missing', 'default'));
		$this->assertSame(AppConfig::VALUE_INT, $this->config->getValueType(self::APP, 'int'));
		$this->assertSame(['array', 'bool', 'float', 'int', 'string'], $this->config->getKeys(self::APP));
		$this->assertSame(['array' => ['a' => 1], 'bool' => true, 'float' => 4.2, 'int' => 42, 'string' => 'foo'], $this->sorted($this->config->getAllValues(self::APP)));
		$this->assertSame(['int' => 42], $this->config->getAllValues(self::APP, 'in'));
		$this->assertContains(self::APP, $this->config->getApps());
	}

	#[DataProvider('implementations')]
	public function testMixedValues(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueMixed(self::APP, 'yes', 'yes');
		$this->config->setValueMixed(self::APP, 'no', 'no');
		$this->reload();

		$this->assertTrue($this->config->getValueBool(self::APP, 'yes'));
		$this->assertFalse($this->config->getValueBool(self::APP, 'no'));
		$this->assertSame('no', $this->config->getValueString(self::APP, 'no'));
		$this->assertSame('yes', $this->config->getValueMixed(self::APP, 'yes'));
	}

	#[DataProvider('implementations')]
	public function testTypeConflictOnGet(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueInt(self::APP, 'key', 1);
		$this->expectException(AppConfigTypeConflictException::class);
		$this->config->getValueString(self::APP, 'key');
	}

	#[DataProvider('implementations')]
	public function testTypeConflictOnSet(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueInt(self::APP, 'key', 1);
		$this->expectException(AppConfigTypeConflictException::class);
		$this->config->setValueString(self::APP, 'key', 'foo');
	}

	#[DataProvider('implementations')]
	public function testSetReturnsWhetherValueChanged(string $implementation): void {
		$this->init($implementation);
		$this->assertTrue($this->config->setValueString(self::APP, 'key', 'foo'));
		$this->assertFalse($this->config->setValueString(self::APP, 'key', 'foo'));
		$this->assertTrue($this->config->setValueString(self::APP, 'key', 'bar'));
		$this->assertTrue($this->config->setValueString(self::APP, 'key', 'bar', lazy: true));
	}

	#[DataProvider('implementations')]
	public function testLazyValues(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueString(self::APP, 'lazy', 'foo', lazy: true);
		$this->config->setValueString(self::APP, 'fast', 'bar');
		$this->reload();

		$this->assertSame('default', $this->config->getValueString(self::APP, 'lazy', 'default'));
		$this->assertSame('foo', $this->config->getValueString(self::APP, 'lazy', 'default', lazy: true));
		$this->assertSame('bar', $this->config->getValueString(self::APP, 'fast', 'default', lazy: true));
		$this->assertFalse($this->config->hasKey(self::APP, 'lazy'));
		$this->assertTrue($this->config->hasKey(self::APP, 'lazy', true));
		$this->assertTrue($this->config->hasKey(self::APP, 'lazy', null));
		$this->assertTrue($this->config->isLazy(self::APP, 'lazy'));
		$this->assertFalse($this->config->isLazy(self::APP, 'fast'));
		$this->assertSame(['lazy'], $this->config->searchKeys(self::APP, '', true));
		$this->assertSame(['fast'], $this->config->searchKeys(self::APP));

		$this->assertTrue($this->config->updateLazy(self::APP, 'lazy', false));
		$this->assertFalse($this->config->updateLazy(self::APP, 'lazy', false));
		$this->assertFalse($this->config->updateLazy(self::APP, 'missing', true));
		$this->reload();
		$this->assertSame('foo', $this->config->getValueString(self::APP, 'lazy'));
	}

	#[DataProvider('implementations')]
	public function testSensitiveValues(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueString(self::APP, 'secret', 'foo', sensitive: true);
		$this->config->setValueString(self::APP, 'public', 'bar');
		$this->reload();

		$this->assertSame('foo', $this->config->getValueString(self::APP, 'secret'));
		$this->assertTrue($this->config->isSensitive(self::APP, 'secret'));
		$this->assertFalse($this->config->isSensitive(self::APP, 'public'));
		$this->assertSame(['public' => 'bar', 'secret' => IConfig::SENSITIVE_VALUE], $this->sorted($this->config->getAllValues(self::APP, filtered: true)));
		$this->assertSame(['public' => 'bar', 'secret' => 'foo'], $this->sorted($this->config->getAllValues(self::APP)));

		// Sensitivity is kept when the value is updated without the flag.
		$this->config->setValueString(self::APP, 'secret', 'baz');
		$this->reload();
		$this->assertTrue($this->config->isSensitive(self::APP, 'secret'));
		$this->assertSame('baz', $this->config->getValueString(self::APP, 'secret'));

		$this->assertTrue($this->config->updateSensitive(self::APP, 'public', true));
		$this->assertFalse($this->config->updateSensitive(self::APP, 'public', true));
		$this->reload();
		$this->assertTrue($this->config->isSensitive(self::APP, 'public'));
		$this->assertSame('bar', $this->config->getValueString(self::APP, 'public'));
	}

	#[DataProvider('implementations')]
	public function testDelete(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueString(self::APP, 'a', 'foo');
		$this->config->setValueString(self::APP, 'b', 'bar');
		$this->config->deleteKey(self::APP, 'a');
		$this->reload();

		$this->assertFalse($this->config->hasKey(self::APP, 'a'));
		$this->assertSame(['b'], $this->config->getKeys(self::APP));

		$this->config->deleteApp(self::APP);
		$this->reload();
		$this->assertSame([], $this->config->getKeys(self::APP));
		$this->assertNotContains(self::APP, $this->config->getApps());
	}

	#[DataProvider('implementations')]
	public function testUnknownKey(string $implementation): void {
		$this->init($implementation);
		$this->expectException(AppConfigUnknownKeyException::class);
		$this->config->isLazy(self::APP, 'missing');
	}

	#[DataProvider('implementations')]
	public function testSearchValues(string $implementation): void {
		$this->init($implementation);
		$this->config->setValueBool(self::APP, 'shared', true);
		$this->config->setValueBool(self::APP2, 'shared', false);
		$this->reload();

		$this->assertSame([self::APP => true, self::APP2 => false], $this->sorted(array_intersect_key(
			$this->config->searchValues('shared'),
			[self::APP => 1, self::APP2 => 1],
		)));
	}

	#[DataProvider('implementations')]
	public function testLexicon(string $implementation): void {
		$this->init($implementation);
		$this->config->deleteKey('core', ConfigLexicon::OCM_DISCOVERY_ENABLED);
		$this->reload();

		// The lexicon default wins over the default given by the caller.
		$this->assertTrue($this->config->getValueBool('core', ConfigLexicon::OCM_DISCOVERY_ENABLED, false));
		$this->assertSame(AppConfig::VALUE_BOOL, $this->config->getValueType('core', ConfigLexicon::OCM_DISCOVERY_ENABLED));

		$this->config->setValueBool('core', ConfigLexicon::OCM_DISCOVERY_ENABLED, false);
		$this->reload();
		$this->assertFalse($this->config->getValueBool('core', ConfigLexicon::OCM_DISCOVERY_ENABLED, true));

		$this->expectException(AppConfigTypeConflictException::class);
		$this->config->getValueString('core', ConfigLexicon::OCM_DISCOVERY_ENABLED);
	}

	private function sorted(array $values): array {
		ksort($values);
		return $values;
	}
}
