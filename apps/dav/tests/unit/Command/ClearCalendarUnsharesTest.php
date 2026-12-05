<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Command;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Sharing\Backend;
use OCA\DAV\CalDAV\Sharing\Service;
use OCA\DAV\Command\ClearCalendarUnshares;
use OCA\DAV\Connector\Sabre\Principal;
use OCA\DAV\DAV\Sharing\Backend as BackendAlias;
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
	private Backend&MockObject $sharingBackend;
	private Service&MockObject $sharingService;
	private SharingMapper&MockObject $sharingMapper;
	private ClearCalendarUnshares $command;

	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->principal = $this->createMock(Principal::class);
		$this->caldav = $this->createMock(CalDavBackend::class);
		$this->sharingBackend = $this->createMock(Backend::class);
		$this->sharingService = $this->createMock(Service::class);
		$this->sharingMapper = $this->createMock(SharingMapper::class);

		$this->command = new ClearCalendarUnshares(
			$this->userManager,
			$this->appConfig,
			$this->principal,
			$this->caldav,
			$this->sharingBackend,
			$this->sharingService,
			$this->sharingMapper,
		);
	}

	public function testUserUnknown(): void {
		$user = 'bob';

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage("User $user is unknown");

		$this->userManager->expects($this->once())
			->method('userExists')
			->with($user)
			->willReturn(false);

		$commandTester = new CommandTester($this->command);
		$commandTester->execute([
			'uid' => $user,
		]);
	}

	public function testPrincipalNotFound(): void {
		$user = 'bob';

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage("Unable to fetch principal for user $user");

		$this->userManager->expects($this->once())
			->method('userExists')
			->with($user)
			->willReturn(true);

		$this->principal->expects($this->once())
			->method('getPrincipalByPath')
			->with('principals/users/' . $user)
			->willReturn(null);

		$commandTester = new CommandTester($this->command);
		$commandTester->execute([
			'uid' => $user,
		]);
	}

	public function testNoCalendarUnshares(): void {
		$user = 'bob';

		$this->userManager->expects($this->once())
			->method('userExists')
			->with($user)
			->willReturn(true);

		$this->principal->expects($this->once())
			->method('getPrincipalByPath')
			->with('principals/users/' . $user)
			->willReturn([
				'uri' => 'principals/users/' . $user,
			]);

		$this->sharingMapper->expects($this->once())
			->method('getSharesByPrincipals')
			->with(['principals/users/' . $user], 'calendar')
			->willReturn([]);

		$commandTester = new CommandTester($this->command);
		$commandTester->execute([
			'uid' => $user,
		]);

		$this->assertStringContainsString(
			"User $user has no calendar unshares",
			$commandTester->getDisplay()
		);
	}

	public function testTableListsOnlyUnshares(): void {
		$user = 'bob';

		$this->userManager->expects($this->once())
			->method('userExists')
			->with($user)
			->willReturn(true);

		$this->principal->expects($this->once())
			->method('getPrincipalByPath')
			->with('principals/users/' . $user)
			->willReturn([
				'uri' => 'principals/users/' . $user,
			]);

		$this->sharingMapper->expects($this->once())
			->method('getSharesByPrincipals')
			->with(['principals/users/' . $user], 'calendar')
			->willReturn([
				[
					'id' => 1000,
					'principaluri' => 'principals/users/bob',
					'type' => 'calendar',
					'access' => BackendAlias::ACCESS_READ_WRITE,
					'resourceid' => 10,
				],
				[
					'id' => 1001,
					'principaluri' => 'principals/users/bob',
					'type' => 'calendar',
					'access' => BackendAlias::ACCESS_UNSHARED,
					'resourceid' => 11,
				],
			]);

		$this->caldav->expects($this->once())
			->method('getCalendarById')
			->with(11)
			->willReturn([
				'id' => 11,
				'uri' => 'personal',
				'{DAV:}displayname' => 'Personal',
			]);

		$this->sharingMapper->expects($this->once())
			->method('deleteUnsharesByPrincipal')
			->with('principals/users/' . $user, 'calendar');

		$commandTester = new CommandTester($this->command);
		$commandTester->setInputs(['y']);
		$commandTester->execute([
			'uid' => $user,
		]);

		$this->assertStringContainsString('1001', $commandTester->getDisplay());
		$this->assertStringNotContainsString('1000', $commandTester->getDisplay());
		$this->assertStringContainsString(
			"Calendar unshares for user $user deleted",
			$commandTester->getDisplay()
		);
	}

	public function testDeclinedConfirmationKeepsUnshares(): void {
		$user = 'bob';

		$this->userManager->expects($this->once())
			->method('userExists')
			->with($user)
			->willReturn(true);

		$this->principal->expects($this->once())
			->method('getPrincipalByPath')
			->with('principals/users/' . $user)
			->willReturn([
				'uri' => 'principals/users/' . $user,
			]);

		$this->sharingMapper->expects($this->once())
			->method('getSharesByPrincipals')
			->with(['principals/users/' . $user], 'calendar')
			->willReturn([
				[
					'id' => 1001,
					'principaluri' => 'principals/users/bob',
					'type' => 'calendar',
					'access' => BackendAlias::ACCESS_UNSHARED,
					'resourceid' => 11,
				],
			]);

		$this->caldav->expects($this->once())
			->method('getCalendarById')
			->with(11)
			->willReturn([
				'id' => 11,
				'uri' => 'personal',
				'{DAV:}displayname' => 'Personal',
			]);

		$this->sharingMapper->expects($this->never())
			->method('deleteUnsharesByPrincipal');

		$commandTester = new CommandTester($this->command);
		$commandTester->setInputs(['n']);
		$commandTester->execute([
			'uid' => $user,
		]);

		$this->assertStringNotContainsString('deleted', $commandTester->getDisplay());
	}
}
