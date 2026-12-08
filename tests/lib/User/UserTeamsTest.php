<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\UserChangedEvent;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class UserTeamsTest extends TestCase {
	private const UID = 'user-teams-test';

	private IUser $user;
	/** @var list<array{mixed, mixed}> */
	private array $changes = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$userManager = Server::get(IUserManager::class);
		$userManager->get(self::UID)?->delete();
		$user = $userManager->createUser(self::UID, 'password-' . self::UID);
		$this->assertInstanceOf(IUser::class, $user);
		$this->user = $user;

		Server::get(IEventDispatcher::class)->addListener(UserChangedEvent::class, function (UserChangedEvent $event): void {
			if ($event->getFeature() === 'teams' && $event->getUser()->getUID() === self::UID) {
				$this->changes[] = [$event->getValue(), $event->getOldValue()];
			}
		});
	}

	#[\Override]
	protected function tearDown(): void {
		$this->user->delete();
		parent::tearDown();
	}

	public function testSetTeams(): void {
		$this->assertSame([], $this->user->getTeams());

		$this->user->setTeams([' Files team ', 'Viewer', '', 'Files team']);
		$this->assertSame(['Files team', 'Viewer'], $this->user->getTeams());
		$this->assertSame([[['Files team', 'Viewer'], []]], $this->changes);

		$this->user->setTeams(['Files team', 'Viewer']);
		$this->assertCount(1, $this->changes, 'no event when nothing changed');

		$this->user->setTeams([]);
		$this->assertSame([], $this->user->getTeams());
		$this->assertSame([[], ['Files team', 'Viewer']], $this->changes[1]);
	}
}
