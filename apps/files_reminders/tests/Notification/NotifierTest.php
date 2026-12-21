<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesReminders\Tests\Notification;

use OCA\FilesReminders\Notification\Notifier;
use OCP\Files\IRootFolder;
use OCP\Lockdown\ILockdownManager;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use Test\TestCase;

class NotifierTest extends TestCase {
	public function testPrepareWithoutFileAccess(): void {
		$notifier = $this->createInstanceWithMocks(Notifier::class);
		$this->getAutoMock(ILockdownManager::class)->method('canAccessFilesystem')->willReturn(false);
		$this->getAutoMock(IRootFolder::class)->expects($this->never())->method('getUserFolder');
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('files_reminders');
		$notification->method('getSubject')->willReturn('reminder-due');
		$notification->method('getSubjectParameters')->willReturn(['fileId' => 678]);

		$this->expectException(UnknownNotificationException::class);
		$notifier->prepare($notification, 'en');
	}
}
