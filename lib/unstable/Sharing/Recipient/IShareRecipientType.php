<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace NCU\Sharing\Recipient;

use NCU\Sharing\Icon\ShareIconSVG;
use NCU\Sharing\Icon\ShareIconURL;
use OCP\AppFramework\Attribute\Implementable;
use OCP\Interaction\InteractionReceiver;
use OCP\IUser;
use OCP\L10N\IFactory;

/**
 * @experimental 35.0.0
 */
#[Implementable(since: '35.0.0')]
interface IShareRecipientType {
	/**
	 * Returns a user friendly display name for this recipient type.
	 *
	 * @return non-empty-string
	 * @experimental 35.0.0
	 */
	public function getDisplayName(IFactory $l10nFactory): string;

	/**
	 * Validate that a recipient exists if local, or that it is a valid Federated Cloud ID if remote.
	 *
	 * Any check if the recipient is allowed to be shared to, must be implemented through {@see RestrictInteractionEvent}.
	 *
	 * @param non-empty-string $recipient
	 * @experimental 35.0.0
	 * @experimental 36.0.0 Added $instance parameter
	 */
	public function validateRecipient(string $recipient, ?string $instance): bool;

	/**
	 * Get possible recipient values for the current user.
	 *
	 * @return list<string>
	 * @experimental 35.0.0
	 */
	public function getRecipients(?IUser $currentUser, mixed $arguments): array;

	/**
	 * Get user ids for a recipient value.
	 *
	 * @return list<IUser>
	 * @experimental 36.0.0
	 */
	public function getUsers(string $recipient): array;

	/**
	 * @param non-empty-string $recipient
	 * @return ?non-empty-string
	 * @experimental 35.0.0
	 */
	public function getRecipientDisplayName(string $recipient, ?string $instance): ?string;

	/**
	 * @param non-empty-string $recipient
	 * @experimental 35.0.0
	 */
	public function getRecipientIcon(string $recipient, ?string $instance): null|ShareIconSVG|ShareIconURL;

	/**
	 * @param non-empty-string $recipient
	 * @experimental 35.0.0
	 * @experimental 36.0.0 Added $instance parameter
	 */
	public function getRecipientInteractionReceiver(string $recipient, ?string $instance): InteractionReceiver;
}
