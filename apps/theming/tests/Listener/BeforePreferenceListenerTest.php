<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Listener;

use OCA\Theming\Listener\BeforePreferenceListener;
use OCP\App\IAppManager;
use OCP\Config\BeforePreferenceDeletedEvent;
use OCP\Config\BeforePreferenceSetEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class BeforePreferenceListenerTest extends TestCase {
	private BeforePreferenceListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->listener = new BeforePreferenceListener($this->createMock(IAppManager::class));
	}

	public static function dataColorSchema(): array {
		return [
			['light', true],
			['default', true],
			['dark', true],
			['system', false],
			['light-highcontrast', false],
			['', false],
		];
	}

	#[DataProvider(methodName: 'dataColorSchema')]
	public function testColorSchemaPreference(string $value, bool $valid): void {
		$event = new BeforePreferenceSetEvent('user', 'theming', 'color_schema', $value);
		$this->listener->handle($event);
		$this->assertSame($valid, $event->isValid());
	}

	public function testColorSchemaCanBeDeleted(): void {
		$event = new BeforePreferenceDeletedEvent('user', 'theming', 'color_schema');
		$this->listener->handle($event);
		$this->assertTrue($event->isValid());
	}

	public static function dataHighContrast(): array {
		return [
			['yes', true],
			['no', true],
			['true', false],
			['', false],
		];
	}

	#[DataProvider(methodName: 'dataHighContrast')]
	public function testHighContrastPreference(string $value, bool $valid): void {
		$event = new BeforePreferenceSetEvent('user', 'theming', 'high_contrast', $value);
		$this->listener->handle($event);
		$this->assertSame($valid, $event->isValid());
	}

	public function testHighContrastCanBeDeleted(): void {
		$event = new BeforePreferenceDeletedEvent('user', 'theming', 'high_contrast');
		$this->listener->handle($event);
		$this->assertTrue($event->isValid());
	}
}
