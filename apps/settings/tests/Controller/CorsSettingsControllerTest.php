<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\Controller;

use OC\Security\CORS\OriginPolicy;
use OCA\Settings\Controller\CorsSettingsController;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CorsSettingsControllerTest extends TestCase {
	private IAppConfig&MockObject $appConfig;
	private IEventDispatcher&MockObject $eventDispatcher;
	private CorsSettingsController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->controller = new CorsSettingsController(
			'settings',
			$this->createMock(IRequest::class),
			new OriginPolicy($this->appConfig),
			$this->appConfig,
			$this->eventDispatcher,
		);
	}

	public function testUpdate(): void {
		$this->appConfig->expects($this->once())
			->method('setValueArray')
			->with('core', OriginPolicy::CONFIG_ALLOWED_ORIGINS, ['https://*.example.com', 'https://app.test']);
		$this->appConfig->expects($this->once())
			->method('setValueBool')
			->with('core', OriginPolicy::CONFIG_PUBLIC_SHARES, true);
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'settings.cors.updated'
				&& $event->getParameters() === ['origins' => 'https://*.example.com, https://app.test', 'publicShares' => 'enabled']));

		$response = $this->controller->update(['https://app.test/', 'https://*.example.com'], true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['origins' => ['https://*.example.com', 'https://app.test'], 'publicShares' => true], $response->getData());
	}

	public function testUpdateRefusesInvalidOrigin(): void {
		$this->appConfig->expects($this->never())->method('setValueArray');
		$this->appConfig->expects($this->never())->method('setValueBool');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$response = $this->controller->update(['https://app.test', 'null'], false);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'Invalid origin: null'], $response->getData());
	}
}
