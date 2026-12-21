<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContactsInteraction\Service;

use OCP\Contacts\IManager;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;

class ExistingContactFinder {
	public function __construct(
		private IManager $contactsManager,
		private IUserSession $userSession,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * Whether $actor already has a contact with the given uid, email or cloud id
	 *
	 * The contacts manager holds the address books of the session user, so
	 * nothing is found when $actor is not the session user. System address
	 * book cards only count while the system address book is exposed to users.
	 */
	public function exists(IUser $actor,
		?string $uid,
		?string $email,
		?string $cloudId): bool {
		if ($this->userSession->getUser()?->getUID() !== $actor->getUID()) {
			return false;
		}

		$systemAddressBookExposed = $this->appConfig->getValueBool('dav', 'system_addressbook_exposed', true);
		foreach (['UID' => $uid, 'EMAIL' => $email, 'CLOUD' => $cloudId] as $property => $value) {
			if ($value === null) {
				continue;
			}
			foreach ($this->contactsManager->search($value, [$property], ['strict_search' => true, 'fullmatch' => false]) as $contact) {
				if ($systemAddressBookExposed || ($contact['isLocalSystemBook'] ?? false) !== true) {
					return true;
				}
			}
		}

		return false;
	}
}
