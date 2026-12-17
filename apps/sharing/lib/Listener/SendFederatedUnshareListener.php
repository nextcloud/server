<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Listener;

use NCU\Sharing\Event\PostShareDeletedEvent;
use NCU\Sharing\Event\PostShareRecipientRemovedEvent;
use NCU\Sharing\Event\PostShareSourceRemovedEvent;
use NCU\Sharing\Event\PostShareStateUpdatedEvent;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareState;
use OCA\Sharing\Federation\FederationSharingService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Notifies remote recipients when they lose access to an active share
 *
 * @template-implements IEventListener<PostShareStateUpdatedEvent|PostShareRecipientRemovedEvent|PostShareSourceRemovedEvent|PostShareDeletedEvent>
 */
final readonly class SendFederatedUnshareListener implements IEventListener {
	public function __construct(
		private FederationSharingService $federationSharingService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof PostShareStateUpdatedEvent) {
			$share = $event->getShare();
			if ($share->state === ShareState::Active || $event->getPreviousState() !== ShareState::Active) {
				return;
			}

			foreach ($this->getRemoteRecipients($share) as $recipient) {
				$this->federationSharingService->sendUnshare($share->id, $recipient, $share->sources);
			}
		}

		if ($event instanceof PostShareRecipientRemovedEvent) {
			$share = $event->getShare();
			if ($event->getPreviousState() !== ShareState::Active) {
				return;
			}

			// if the share is no longer active, remaining recipients lost access as well
			$recipients = $share->state === ShareState::Active ? [] : $this->getRemoteRecipients($share);
			$recipients[] = $event->getRecipient();
			foreach ($recipients as $recipient) {
				$this->federationSharingService->sendUnshare($share->id, $recipient, $share->sources);
			}
		}

		if ($event instanceof PostShareSourceRemovedEvent) {
			$share = $event->getShare();
			if ($event->getPreviousState() !== ShareState::Active) {
				return;
			}

			// if the share is no longer active, remaining sources are not accessible anymore either
			$sources = $share->state === ShareState::Active ? [] : $share->sources;
			$sources[] = $event->getSource();
			foreach ($this->getRemoteRecipients($share) as $recipient) {
				$this->federationSharingService->sendUnshare($share->id, $recipient, $sources);
			}
		}

		if ($event instanceof PostShareDeletedEvent) {
			$share = $event->getShare();
			if ($share->state !== ShareState::Active) {
				return;
			}

			foreach ($this->getRemoteRecipients($share) as $recipient) {
				$this->federationSharingService->sendUnshare($share->id, $recipient, $share->sources);
			}
		}
	}

	/**
	 * @return list<ShareRecipient>
	 */
	private function getRemoteRecipients(Share $share): array {
		return array_values(array_filter($share->recipients, static fn (ShareRecipient $recipient): bool => $recipient->instance !== null));
	}
}
