<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Tests\Notification;

use OCA\Files_Sharing\Notification\Notifier;
use OCP\Lockdown\ILockdownManager;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Test\TestCase;

class NotifierTest extends TestCase {
	public function testPrepareWithoutFileAccess(): void {
		$notifier = $this->createInstanceWithMocks(Notifier::class);
		$this->getAutoMock(ILockdownManager::class)->method('canAccessFilesystem')->willReturn(false);
		$share = $this->createMock(IShare::class);
		$share->expects($this->never())->method('getNode');
		$this->getAutoMock(IManager::class)->method('getShareById')->willReturn($share);
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('files_sharing');
		$notification->method('getObjectType')->willReturn('share');
		$notification->method('getSubject')->willReturn(Notifier::INCOMING_USER_SHARE);
		$notification->method('getObjectId')->willReturn('42');
		$notification->method('getUser')->willReturn('alice');

		$this->expectException(UnknownNotificationException::class);
		$notifier->prepare($notification, 'en');
	}
}
