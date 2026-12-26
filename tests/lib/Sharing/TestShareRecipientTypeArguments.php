<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Test\Sharing;

use NCU\Sharing\Icon\ShareIconSVG;
use NCU\Sharing\Icon\ShareIconURL;
use NCU\Sharing\Recipient\IShareRecipientType;
use OCP\Interaction\InteractionReceiver;
use OCP\IUser;
use OCP\L10N\IFactory;

final class TestShareRecipientTypeArguments implements IShareRecipientType {
	#[\Override]
	public function getDisplayName(IFactory $l10nFactory): string {
		/** @var non-empty-list<non-empty-string> $parts */
		$parts = explode('\\', self::class);
		return end($parts);
	}

	#[\Override]
	public function validateRecipient(string $recipient, ?string $instance): bool {
		return true;
	}

	#[\Override]
	public function getRecipients(?IUser $currentUser, mixed $arguments): array {
		if (is_string($arguments)) {
			return [$arguments];
		}

		return [];
	}

	#[\Override]
	public function getUsers(string $recipient): array {
		return [];
	}

	#[\Override]
	public function getRecipientDisplayName(string $recipient, ?string $instance): ?string {
		return null;
	}

	#[\Override]
	public function getRecipientIcon(string $recipient, ?string $instance): null|ShareIconSVG|ShareIconURL {
		return null;
	}

	#[\Override]
	public function getRecipientInteractionReceiver(string $recipient, ?string $instance): InteractionReceiver {
		return new TestInteractionReceiver($recipient);
	}
}
