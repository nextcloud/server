<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\Controller;

use OC\Authentication\WebAuthn\Manager;
use OCA\Settings\Controller\WebAuthnController;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class WebAuthnControllerTest extends TestCase {
	private Manager&MockObject $manager;
	private IUserSession&MockObject $userSession;
	private ISession&MockObject $session;
	private WebAuthnController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(Manager::class);
		$this->manager->method('isWebAuthnAvailable')->willReturn(false);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->session = $this->createMock(ISession::class);
		$this->controller = new WebAuthnController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->manager,
			$this->userSession,
			$this->session,
		);
	}

	public function testStartRegistrationRefusedWhenDisabled(): void {
		$this->manager->expects($this->never())->method('startRegistration');

		$response = $this->controller->startRegistration();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testFinishRegistrationRefusedWhenDisabled(): void {
		$this->session->method('exists')->willReturn(true);
		$this->manager->expects($this->never())->method('finishRegister');

		$response = $this->controller->finishRegistration('My key', '{}');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testDeleteRegistrationAllowedWhenDisabled(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->manager->expects($this->once())->method('deleteRegistration');

		$this->controller->deleteRegistration(17);
	}
}
