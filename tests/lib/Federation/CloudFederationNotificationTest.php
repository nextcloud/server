<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Federation;

use OC\Federation\CloudFederationNotification;
use OC\Federation\SenderDomainAwareCloudFederationNotification;
use Test\TestCase;

class CloudFederationNotificationTest extends TestCase {
	public function testLegacyNotificationContainsTheProviderId(): void {
		$notification = new CloudFederationNotification();
		$notification->setMessage('SHARE_UNSHARED', 'file', '12', ['sharedSecret' => 'secret']);

		$this->assertSame('12', $notification->getMessage()['providerId']);
	}

	public function testSenderDomainNotificationOnlyOmitsAnEmptyProviderId(): void {
		$notification = new SenderDomainAwareCloudFederationNotification('local.example');
		$notification->setMessage('SHARE_UNSHARED', 'file', '0', []);
		$this->assertSame('0', $notification->getMessage()['providerId']);

		$notification->setMessage('SHARE_UNSHARED', 'file', '', []);
		$this->assertArrayNotHasKey('providerId', $notification->getMessage());
	}
}
