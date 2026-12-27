<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Collaboration\Collaborators;

use OCP\Collaboration\Collaborators\ISearchResult;
use OCP\Contacts\IManager;
use WeakMap;

/**
 * Searches contacts by name and email address for the mail plugins.
 *
 * All plugins of one collaborator search add to the same search result, so the
 * contacts are kept as long as that object exists and shared between them.
 */
class ContactsSearch {
	/** @var WeakMap<ISearchResult, array<string, array>> */
	private WeakMap $contacts;

	public function __construct(
		private readonly IManager $contactsManager,
	) {
		/** @var WeakMap<ISearchResult, array<string, array>> $contacts */
		$contacts = new WeakMap();
		$this->contacts = $contacts;
	}

	/**
	 * @param array{limit: int, offset: int, enumeration: bool, fullmatch: bool} $options see IManager::search()
	 */
	public function search(ISearchResult $searchResult, string $search, array $options): array {
		$key = json_encode([$search, $options], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
		$contacts = $this->contacts[$searchResult] ?? [];
		$contacts[$key] ??= $this->contactsManager->search($search, ['EMAIL', 'FN'], $options);
		$this->contacts[$searchResult] = $contacts;

		return $contacts[$key];
	}
}
