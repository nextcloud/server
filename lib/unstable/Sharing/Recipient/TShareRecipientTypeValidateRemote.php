<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace NCU\Sharing\Recipient;

use InvalidArgumentException;
use OCP\AppFramework\Attribute\Implementable;
use OCP\Federation\ICloudIdManager;
use OCP\IURLGenerator;
use OCP\Server;

/**
 * @experimental 36.0.0
 */
#[Implementable(since: '36.0.0')]
trait TShareRecipientTypeValidateRemote {
	/**
	 * Whether the recipient is a valid Federated Cloud ID.
	 *
	 * @experimental 36.0.0
	 */
	public function validateRemoteRecipient(string $recipient, string $instance): bool {
		$cloudIdManager = Server::get(ICloudIdManager::class);
		try {
			$cloudId = $cloudIdManager->resolveCloudId($recipient . '@' . $instance);
		} catch (InvalidArgumentException) {
			return false;
		}

		$recipientServer = strtolower($cloudIdManager->removeProtocolFromUrl($cloudId->getRemote()));
		$localServer = strtolower($cloudIdManager->removeProtocolFromUrl(Server::get(IURLGenerator::class)->getAbsoluteURL('/')));
		return rtrim($recipientServer, '/') !== rtrim($localServer, '/');
	}
}
