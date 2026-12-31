<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Listener;

use NCU\Sharing\Event\PostShareUserStatusUpdatedEvent;
use NCU\Sharing\ShareUserStatus;
use OC\Core\Sharing\Recipient\UserShareRecipientType;
use OCA\Sharing\Federation\FederationSharingService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Notifies remote owners when the recipient accepts or declines their share
 *
 * @template-implements IEventListener<PostShareUserStatusUpdatedEvent>
 */
final readonly class SendFederatedShareDecisionListener implements IEventListener {
	public function __construct(
		private FederationSharingService $federationSharingService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof PostShareUserStatusUpdatedEvent) {
			return;
		}

		$share = $event->getShare();
		if ($share->owner->instance === null) {
			return;
		}

		foreach ($share->recipients as $recipient) {
			if ($recipient->class === UserShareRecipientType::class && $recipient->value === $event->getUserId()) {
				if ($event->getUserStatus() === ShareUserStatus::Accepted) {
					$this->federationSharingService->sendShareAccepted($share);
				} elseif ($event->getUserStatus() === ShareUserStatus::Rejected) {
					$this->federationSharingService->sendShareDeclined($share);
				}
				return;
			}
		}
	}
}
