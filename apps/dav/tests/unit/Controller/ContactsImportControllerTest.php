<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\DAV\Controller;

use OC\Lockdown\LockdownManager;
use OCA\DAV\CardDAV\Import\ImportService;
use OCA\DAV\Controller\ContactsImportController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\Contacts\IManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ContactsImportControllerTest extends TestCase {
	private IManager&MockObject $contactsManager;
	private LockdownManager&MockObject $lockdownManager;
	private ContactsImportController $controller;

	protected function setUp(): void {
		parent::setUp();

		$userSession = $this->createMock(IUserSession::class);
		$userManager = $this->createMock(IUserManager::class);
		$groupManager = $this->createMock(IGroupManager::class);
		$this->contactsManager = $this->createMock(IManager::class);
		$this->lockdownManager = $this->createMock(LockdownManager::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$userSession->method('isLoggedIn')->willReturn(true);
		$userSession->method('getUser')->willReturn($user);
		$userManager->method('userExists')->willReturn(true);
		$groupManager->method('isAdmin')->with('admin')->willReturn(true);

		$this->controller = new ContactsImportController(
			$this->createMock(IRequest::class),
			$userSession,
			$userManager,
			$groupManager,
			$this->createMock(ITempManager::class),
			$this->contactsManager,
			$this->createMock(ImportService::class),
			$this->lockdownManager,
		);
	}

	public function testAdminImportsForOtherUser(): void {
		$this->lockdownManager->method('isScoped')->willReturn(false);
		$this->contactsManager->expects($this->once())
			->method('getAddressBooksForPrincipal')
			->with('principals/users/alice', ['contacts'])
			->willReturn([]);

		$response = $this->controller->import('1', 'contacts', [], '', 'alice');

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testScopedAppPasswordCannotImportForOtherUser(): void {
		$this->lockdownManager->method('isScoped')->willReturn(true);
		$this->contactsManager->expects($this->never())
			->method('getAddressBooksForPrincipal');

		$response = $this->controller->import('1', 'contacts', [], '', 'alice');

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}
}
