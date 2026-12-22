<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Service;

use OC\Route\Router;
use OC\URLGenerator;
use OCA\Theming\ITheme;
use OCA\Theming\Themes\DyslexiaFont;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class DyslexiaFontTest extends TestCase {
	private IURLGenerator $urlGenerator;
	private IConfig&MockObject $config;
	private IL10N&MockObject $l10n;

	private DyslexiaFont $dyslexiaFont;

	protected function setUp(): void {
		$this->config = $this->createMock(IConfig::class);
		$this->l10n = $this->createMock(IL10N::class);

		$this->urlGenerator = new URLGenerator(
			$this->config,
			$this->createMock(IUserSession::class),
			$this->createMock(ICacheFactory::class),
			$this->createMock(IRequest::class),
			$this->createMock(Router::class),
		);

		$this->l10n
			->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});

		$this->dyslexiaFont = new DyslexiaFont(
			$this->l10n,
			$this->urlGenerator,
		);

		parent::setUp();
	}

	public function testGetId(): void {
		$this->assertEquals('opendyslexic', $this->dyslexiaFont->getId());
	}

	public function testGetType(): void {
		$this->assertEquals(ITheme::TYPE_FONT, $this->dyslexiaFont->getType());
	}

	public function testGetTitle(): void {
		$this->assertNotEmpty($this->dyslexiaFont->getTitle());
	}

	public function testGetEnableLabel(): void {
		$this->assertNotEmpty($this->dyslexiaFont->getEnableLabel());
	}

	public function testGetDescription(): void {
		$this->assertNotEmpty($this->dyslexiaFont->getDescription());
	}

	public function testGetMediaQuery(): void {
		$this->assertEquals('', $this->dyslexiaFont->getMediaQuery());
	}

	public function testGetCSSVariables(): void {
		$this->assertStringStartsWith('OpenDyslexic', $this->dyslexiaFont->getCSSVariables()['--font-face']);
	}

	public static function dataTestGetCustomCss(): array {
		return [
			['', true],
			['', false],
			['/subfolder', true],
			['/subfolder', false],
		];
	}

	/**
	 * Ensure the fonts are always loaded from the web root
	 * despite having url rewriting enabled or not
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestGetCustomCss')]
	public function testGetCustomCss(string $webRoot, bool $prettyUrlsEnabled): void {
		\OC::$WEBROOT = $webRoot;
		$this->config->expects($this->any())
			->method('getSystemValue')
			->with('htaccess.IgnoreFrontController', false)
			->willReturn($prettyUrlsEnabled);

		$this->assertStringContainsString("'$webRoot/apps/theming/fonts/OpenDyslexic-Regular.otf'", $this->dyslexiaFont->getCustomCss());
		$this->assertStringNotContainsString('index.php', $this->dyslexiaFont->getCustomCss());
	}
}
