<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OC\Core\Sharing\Recipient;

use NCU\Sharing\Icon\ShareIconSVG;
use NCU\Sharing\Icon\ShareIconURL;
use NCU\Sharing\Recipient\IShareRecipientType;
use NCU\Sharing\Recipient\IShareRecipientTypePublicSecret;
use OC\Core\AppInfo\Application;
use OCP\Interaction\InteractionReceiver;
use OCP\Interaction\Receivers\LinkReceiver;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Share\IManager;

// TODO: Rename to Link?
final readonly class TokenShareRecipientType implements IShareRecipientType, IShareRecipientTypePublicSecret {
	public function __construct(
		private IManager $legacyManager,
	) {
	}

	#[\Override]
	public function getDisplayName(IFactory $l10nFactory): string {
		return $l10nFactory->get(Application::APP_ID)->t('Public link');
	}

	#[\Override]
	public function validateRecipient(string $recipient, ?string $instance): bool {
		if ($instance !== null) {
			return false;
		}

		return strlen($recipient) >= 32 && strlen($recipient) <= 255;
	}

	#[\Override]
	public function getRecipients(?IUser $currentUser, mixed $arguments): array {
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
		return new LinkReceiver();
	}

	#[\Override]
	public function isSecretPublic(string $recipient): bool {
		return true;
	}

	#[\Override]
	public function isSecretUpdatable(string $recipient): bool {
		return $this->legacyManager->allowCustomTokens();
	}
}
