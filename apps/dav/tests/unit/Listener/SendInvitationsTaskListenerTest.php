<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Listener;

use OCA\DAV\Listener\SendInvitationsTaskListener;
use OCA\DAV\TaskProcessing\SendInvitationsTaskType;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use Test\TestCase;

class SendInvitationsTaskListenerTest extends TestCase {
	public function testDeletesOnlyInvitationTasks(): void {
		$invitations = new Task(SendInvitationsTaskType::ID, [], 'dav', null);
		$other = new Task('core:text2text', [], 'assistant', null);
		$manager = $this->createMock(IManager::class);
		$manager->expects($this->once())->method('deleteTask')->with($invitations);

		$listener = new SendInvitationsTaskListener($manager);
		$listener->handle(new TaskSuccessfulEvent($other));
		$listener->handle(new TaskSuccessfulEvent($invitations));
	}
}
