<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User;

use OC\User\DepartmentLeads;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\UserChangedEvent;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class UserDepartmentsTest extends TestCase {
	private const FILES = ['Files department'];
	private const FILES_TEAM = ['Files department', 'Files team'];
	private const IDP_TEAM = ['Files department', 'IDP team'];

	/** @var array<string, IUser> */
	private array $users = [];
	/** @var list<array{string, string, mixed, mixed}> */
	private array $changes = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$userManager = Server::get(IUserManager::class);
		foreach (['director', 'dev', 'lead', 'idp', 'outsider'] as $name) {
			$uid = 'departments-test-' . $name;
			$userManager->get($uid)?->delete();
			$user = $userManager->createUser($uid, 'password-' . $uid);
			$this->assertInstanceOf(IUser::class, $user);
			$this->users[$name] = $user;
		}
		Server::get(DepartmentLeads::class)->reset();

		Server::get(IEventDispatcher::class)->addListener(UserChangedEvent::class, function (UserChangedEvent $event): void {
			if (str_starts_with($event->getUser()->getUID(), 'departments-test-')) {
				$this->changes[] = [substr($event->getUser()->getUID(), 17), $event->getFeature(), $event->getValue(), $event->getOldValue()];
			}
		});
	}

	#[\Override]
	protected function tearDown(): void {
		foreach ($this->users as $user) {
			$user->delete();
		}
		Server::get(DepartmentLeads::class)->reset();
		parent::tearDown();
	}

	private function uid(string $name): string {
		return $this->users[$name]->getUID();
	}

	public function testSetDepartmentsNormalizesPaths(): void {
		$dev = $this->users['dev'];
		$this->assertSame([], $dev->getDepartments());

		$dev->setDepartments([[' Files department ', 'Files team', ''], ['Files department', 'Files team'], [], ['Viewer']]);
		$this->assertSame([self::FILES_TEAM, ['Viewer']], $dev->getDepartments());
		$this->assertContains(['dev', 'departments', [self::FILES_TEAM, ['Viewer']], []], $this->changes);

		$this->changes = [];
		$dev->setDepartments([self::FILES_TEAM, ['Viewer']]);
		$this->assertSame([], $this->changes, 'no event when nothing changed');
	}

	public function testManagerComesFromTheDepartmentLead(): void {
		// The director leads the department and its Files team, the lead another team below it
		$this->users['director']->setDepartments([self::FILES]);
		$this->users['director']->setManagedDepartments([self::FILES, self::FILES_TEAM]);
		$this->users['lead']->setDepartments([self::FILES]);
		$this->users['lead']->setManagedDepartments([self::IDP_TEAM]);
		$this->users['dev']->setDepartments([self::FILES_TEAM]);
		$this->users['idp']->setDepartments([self::IDP_TEAM]);

		$this->assertSame([$this->uid('director')], $this->users['dev']->getManagerUids());
		$this->assertSame([$this->uid('director')], $this->users['lead']->getManagerUids());
		$this->assertSame([$this->uid('lead')], $this->users['idp']->getManagerUids());
		// Leads the top department, nobody above
		$this->assertSame([], $this->users['director']->getManagerUids());
	}

	public function testManagerSetByHandIsTheFallback(): void {
		$this->users['outsider']->setManagerUids([$this->uid('director')]);
		$this->assertSame([$this->uid('director')], $this->users['outsider']->getManagerUids());

		$this->users['lead']->setManagedDepartments([self::IDP_TEAM]);
		$this->users['outsider']->setDepartments([self::IDP_TEAM]);
		$this->assertSame([$this->uid('lead')], $this->users['outsider']->getManagerUids());

		$this->users['outsider']->setDepartments([]);
		$this->assertSame([$this->uid('director')], $this->users['outsider']->getManagerUids());
	}

	public function testManagingADepartmentNotifiesItsMembers(): void {
		$this->users['dev']->setDepartments([self::FILES_TEAM]);
		$this->users['idp']->setDepartments([self::IDP_TEAM]);
		$this->changes = [];

		$this->users['director']->setManagedDepartments([self::FILES]);

		$managerChanges = array_values(array_filter($this->changes, static fn (array $change): bool => $change[1] === 'managers'));
		$this->assertEqualsCanonicalizing([
			['dev', 'managers', [$this->uid('director')], []],
			['idp', 'managers', [$this->uid('director')], []],
		], $managerChanges);
	}

	public function testAllPathsIncludeTheDepartmentsAbove(): void {
		$this->users['dev']->setDepartments([self::FILES_TEAM]);
		$this->users['lead']->setManagedDepartments([['files department', 'IDP team']]);

		$paths = Server::get(DepartmentLeads::class)->getAllPaths();

		$this->assertContains(self::FILES, $paths);
		$this->assertContains(self::FILES_TEAM, $paths);
		$this->assertCount(1, array_filter($paths, static fn (array $path): bool => count($path) === 1 && mb_strtolower($path[0]) === 'files department'), 'one spelling per path');
	}
}
