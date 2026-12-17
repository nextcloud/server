<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Config;

use OC\Files\Config\MountCacheInvalidationListener;
use OC\Files\SetupManager;
use OCP\EventDispatcher\Event;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IGroup;
use OCP\IUser;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MountCacheInvalidationListenerTest extends TestCase {
	private SetupManager&MockObject $setupManager;
	private MountCacheInvalidationListener $listener;
	private IUser&MockObject $user;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->setupManager = $this->createMock(SetupManager::class);
		$this->listener = new MountCacheInvalidationListener($this->setupManager);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
	}

	public function testUserAddedToGroupInvalidatesUser(): void {
		$this->setupManager->expects($this->once())
			->method('invalidateMountCache')
			->with('alice');

		$this->listener->handle(new UserAddedEvent($this->createMock(IGroup::class), $this->user));
	}

	public function testUserRemovedFromGroupInvalidatesUser(): void {
		$this->setupManager->expects($this->once())
			->method('invalidateMountCache')
			->with('alice');

		$this->listener->handle(new UserRemovedEvent($this->createMock(IGroup::class), $this->user));
	}

	public function testShareCreatedInvalidatesRecipient(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn('bob');
		$this->setupManager->expects($this->once())
			->method('invalidateMountCache')
			->with('bob');

		$this->listener->handle(new ShareCreatedEvent($share));
	}

	public function testShareWithoutRecipientDoesNotInvalidate(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn(null);
		$this->setupManager->expects($this->never())
			->method('invalidateMountCache');

		$this->listener->handle(new ShareCreatedEvent($share));
	}

	public function testInvalidateMountCacheEventForUser(): void {
		$this->setupManager->expects($this->once())
			->method('invalidateMountCache')
			->with('alice');

		$this->listener->handle(new InvalidateMountCacheEvent($this->user));
	}

	public function testInvalidateMountCacheEventForAllUsers(): void {
		$this->setupManager->expects($this->once())
			->method('invalidateMountCache')
			->with(null);

		$this->listener->handle(new InvalidateMountCacheEvent(null));
	}

	public function testUnrelatedEventDoesNotInvalidate(): void {
		$this->setupManager->expects($this->never())
			->method('invalidateMountCache');

		$this->listener->handle(new Event());
	}
}
