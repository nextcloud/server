<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Controller;

use OC\Authentication\Login\WebAuthnChain;
use OC\Authentication\WebAuthn\Manager;
use OC\Core\Controller\WebAuthnController;
use OC\URLGenerator;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class WebAuthnControllerTest extends TestCase {
	private Manager&MockObject $manager;
	private ISession&MockObject $session;
	private WebAuthnChain&MockObject $chain;
	private WebAuthnController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(Manager::class);
		$this->manager->method('isWebAuthnAvailable')->willReturn(false);
		$this->session = $this->createMock(ISession::class);
		$this->chain = $this->createMock(WebAuthnChain::class);
		$this->controller = new WebAuthnController(
			'core',
			$this->createMock(IRequest::class),
			$this->manager,
			$this->session,
			$this->createMock(LoggerInterface::class),
			$this->chain,
			$this->createMock(URLGenerator::class),
			$this->createMock(IUserManager::class),
		);
	}

	public function testStartAuthenticationRefusedWhenDisabled(): void {
		$this->manager->expects($this->never())->method('startAuthentication');
		$this->session->expects($this->never())->method('set');

		$response = $this->controller->startAuthentication('alice');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testFinishAuthenticationRefusedWhenDisabled(): void {
		$this->session->method('exists')->willReturn(true);
		$this->manager->expects($this->never())->method('finishAuthentication');
		$this->chain->expects($this->never())->method('process');

		$response = $this->controller->finishAuthentication('{}');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}
}
