<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Import;

use OCP\AppFramework\Attribute\Consumable;

/**
 * Marks changes as an import: content that already exists elsewhere (another
 * system being migrated, a backup being restored) is written into Nextcloud
 * on behalf of its users.
 *
 * Users don't need to be told about content they already know, and an import
 * can write millions of files and shares. While an import runs, the server
 * skips informing users about the changes it makes: activity events published
 * through {@see \OCP\Activity\IManager} are dropped, notifications are dropped
 * before they are stored or pushed, no mails are sent for new shares or to
 * calendar owners about events written by a delegate, and no "recently
 * contacted" entries are recorded.
 * Everything else (events, hooks, file cache, versions, …) works as usual.
 *
 * Components that inform users on their own have to check
 * {@see IImportScope::isActive()} themselves. The activity app writes the
 * activity entries and queues the mails for file changes and file shares
 * without {@see \OCP\Activity\IManager::publish()}.
 *
 * Mails about changes to existing shares (a new note or password) are still
 * sent. Activity events and notifications are dropped whatever they are
 * about, security events and requests to act included: where recipients have
 * to accept shares, an import itself accepts the shares it creates and the
 * group shares its users gain when it adds them to a group
 * ({@see \OCP\Share\IManager::acceptShare()}).
 * Calendar invitations are still mailed for events written with
 * {@see \OCP\Calendar\ICreateFromString::createFromString()}; an import
 * writes them with
 * {@see \OCP\Calendar\ICreateFromString::createFromStringMinimal()}, which
 * sends none.
 * Verification mails for the additional email addresses of an account are still
 * sent, unless the import marks the addresses as verified
 * ({@see \OCP\Accounts\IAccountProperty::setLocallyVerified()}).
 *
 * @since 36.0.0
 */
#[Consumable(since: '36.0.0')]
interface IImportScope {
	/**
	 * Runs the callback as an import and returns its result. Calls can be
	 * nested; the import ends when the outermost callback returns or throws.
	 * A generator the callback returns only runs once it is iterated, which is
	 * after the import: the callback has to iterate it itself.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 * @since 36.0.0
	 */
	public function run(callable $callback): mixed;

	/**
	 * Whether the code that runs now is part of an import. Components that
	 * inform users about changes check this and skip informing them.
	 *
	 * @since 36.0.0
	 */
	public function isActive(): bool;
}
