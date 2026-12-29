<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\DAV\Controller;

use OC\Lockdown\LockdownManager;
use OCA\DAV\CalDAV\Import\ImportService;
use OCA\DAV\Controller\CalendarImportController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\Calendar\IManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CalendarImportControllerTest extends TestCase {
	private IGroupManager&MockObject $groupManager;
	private IManager&MockObject $calendarManager;
	private LockdownManager&MockObject $lockdownManager;
	private CalendarImportController $controller;

	protected function setUp(): void {
		parent::setUp();

		$userSession = $this->createMock(IUserSession::class);
		$userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->calendarManager = $this->createMock(IManager::class);
		$this->lockdownManager = $this->createMock(LockdownManager::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$userSession->method('isLoggedIn')->willReturn(true);
		$userSession->method('getUser')->willReturn($user);
		$userManager->method('userExists')->willReturn(true);
		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);

		$this->controller = new CalendarImportController(
			$this->createMock(IRequest::class),
			$userSession,
			$userManager,
			$this->groupManager,
			$this->createMock(ITempManager::class),
			$this->calendarManager,
			$this->createMock(ImportService::class),
			$this->lockdownManager,
		);
	}

	public function testAdminImportsForOtherUser(): void {
		$this->lockdownManager->method('isScoped')->willReturn(false);
		$this->calendarManager->expects($this->once())
			->method('getCalendarsForPrincipal')
			->with('principals/users/alice', ['personal'])
			->willReturn([]);

		$response = $this->controller->import('1', 'personal', [], '', 'alice');

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testScopedAppPasswordCannotImportForOtherUser(): void {
		$this->lockdownManager->method('isScoped')->willReturn(true);
		$this->calendarManager->expects($this->never())
			->method('getCalendarsForPrincipal');

		$response = $this->controller->import('1', 'personal', [], '', 'alice');

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	public function testScopedAppPasswordImportsForItself(): void {
		$this->lockdownManager->method('isScoped')->willReturn(true);
		$this->calendarManager->expects($this->once())
			->method('getCalendarsForPrincipal')
			->with('principals/users/admin', ['personal'])
			->willReturn([]);

		$response = $this->controller->import('1', 'personal', [], '', 'admin');

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}
}
