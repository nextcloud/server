<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Command;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Sharing\Backend as CalendarSharingBackend;
use OCA\DAV\CalDAV\Sharing\Service as CalendarSharingService;
use OCA\DAV\Command\ClearCalendarUnshares;
use OCA\DAV\Connector\Sabre\Principal;
use OCA\DAV\DAV\Sharing\Backend;
use OCA\DAV\DAV\Sharing\SharingMapper;
use OCP\IAppConfig;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class ClearCalendarUnsharesTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private IAppConfig&MockObject $appConfig;
	private Principal&MockObject $principal;
	private CalDavBackend&MockObject $caldav;
	private CalendarSharingBackend&MockObject $sharingBackend;
	private CalendarSharingService&MockObject $sharingService;
	private SharingMapper&MockObject $mapper;
	private ClearCalendarUnshares $command;

	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->principal = $this->createMock(Principal::class);
		$this->caldav = $this->createMock(CalDavBackend::class);
		$this->sharingBackend = $this->createMock(CalendarSharingBackend::class);
		$this->sharingService = $this->createMock(CalendarSharingService::class);
		$this->mapper = $this->createMock(SharingMapper::class);

		$this->command = new ClearCalendarUnshares(
			$this->userManager,
			$this->appConfig,
			$this->principal,
			$this->caldav,
			$this->sharingBackend,
			$this->sharingService,
			$this->mapper,
		);
	}

	public function testListsOnlyUnshares(): void {
		$user = 'bob';
		$principalUri = 'principals/users/' . $user;

		$this->userManager->expects($this->once())
			->method('userExists')
			->with($user)
			->willReturn(true);
		$this->principal->expects($this->once())
			->method('getPrincipalByPath')
			->with($principalUri)
			->willReturn(['uri' => $principalUri]);
		$this->mapper->expects($this->once())
			->method('getSharesByPrincipals')
			->with([$principalUri], 'calendar')
			->willReturn([
				[
					'id' => 10,
					'access' => Backend::ACCESS_READ,
					'resourceid' => 100,
				],
				[
					'id' => 11,
					'access' => Backend::ACCESS_UNSHARED,
					'resourceid' => 101,
				],
			]);
		$this->caldav->method('getCalendarById')
			->willReturnMap([
				[100, [
					'uri' => 'regular-calendar',
					'{DAV:}displayname' => 'Regular calendar',
				]],
				[101, [
					'uri' => 'unshared-calendar',
					'{DAV:}displayname' => 'Unshared calendar',
				]],
			]);
		$this->mapper->expects($this->once())
			->method('deleteUnsharesByPrincipal')
			->with($principalUri, 'calendar');

		$commandTester = new CommandTester($this->command);
		$commandTester->setInputs(['yes']);
		$commandTester->execute(['uid' => $user]);

		$display = $commandTester->getDisplay();
		$this->assertStringContainsString('Unshared calendar', $display);
		$this->assertStringNotContainsString('Regular calendar', $display);
		$this->assertStringContainsString('Calendar unshares for user bob deleted', $display);
	}
}
