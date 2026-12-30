<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OC\Core\Sharing\Recipient;

use NCU\Sharing\Icon\ShareIconSVG;
use NCU\Sharing\Icon\ShareIconURL;
use NCU\Sharing\Recipient\AShareRecipientTypeSearchCollaborator;
use NCU\Sharing\Recipient\TShareRecipientTypeDisplayNameAddressBook;
use OC\Core\AppInfo\Application;
use OCP\Interaction\InteractionReceiver;
use OCP\Interaction\Receivers\EmailReceiver;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Mail\IEmailValidator;
use OCP\Share\IShare;

final class EmailShareRecipientType extends AShareRecipientTypeSearchCollaborator {
	use TShareRecipientTypeDisplayNameAddressBook;

	public function __construct(
		private readonly IEmailValidator $emailValidator,
	) {
	}

	#[\Override]
	public function getDisplayName(IFactory $l10nFactory): string {
		return $l10nFactory->get(Application::APP_ID)->t('Email');
	}

	#[\Override]
	public function validateRecipient(string $recipient, ?string $instance): bool {
		if ($instance !== null) {
			return false;
		}

		return $this->emailValidator->isValid($recipient);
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
		if ($instance !== null) {
			// An email is always remote and can never have an instance.
			return null;
		}

		return $this->getRecipientDisplayNameFromAddressBook($recipient, 'EMAIL');
	}

	#[\Override]
	public function getRecipientIcon(string $recipient, ?string $instance): null|ShareIconSVG|ShareIconURL {
		return null;
	}

	#[\Override]
	public function getRecipientInteractionReceiver(string $recipient, ?string $instance): InteractionReceiver {
		return new EmailReceiver($recipient);
	}

	#[\Override]
	public function getCollaboratorTypes(): array {
		return [IShare::TYPE_EMAIL];
	}

	#[\Override]
	public function getCollaboratorKeys(): array {
		return ['emails'];
	}

	#[\Override]
	public function splitRemoteInstance(): bool {
		return false;
	}
}
