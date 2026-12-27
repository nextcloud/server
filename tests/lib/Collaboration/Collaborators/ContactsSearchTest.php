<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Collaboration\Collaborators;

use OC\Collaboration\Collaborators\ContactsSearch;
use OC\Collaboration\Collaborators\SearchResult;
use OCP\Contacts\IManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ContactsSearchTest extends TestCase {
	private const OPTIONS = ['limit' => 11, 'offset' => 0, 'enumeration' => true, 'fullmatch' => true];

	private IManager&MockObject $contactsManager;
	private ContactsSearch $contactsSearch;
	private int $searches = 0;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->contactsManager = $this->createMock(IManager::class);
		$this->contactsManager->method('search')
			->willReturnCallback(fn (string $pattern): array => [['FN' => $pattern, 'UID' => ++$this->searches]]);
		$this->contactsSearch = new ContactsSearch($this->contactsManager);
	}

	public function testSearchesOncePerSearchResult(): void {
		$searchResult = new SearchResult();
		$first = $this->contactsSearch->search($searchResult, 'ann', self::OPTIONS);

		$this->assertSame([['FN' => 'ann', 'UID' => 1]], $first);
		$this->assertSame($first, $this->contactsSearch->search($searchResult, 'ann', self::OPTIONS));
		$this->assertSame(1, $this->searches);
	}

	public function testRemembersEmptyResult(): void {
		$contactsManager = $this->createMock(IManager::class);
		$contactsManager->expects($this->once())->method('search')->willReturn([]);
		$contactsSearch = new ContactsSearch($contactsManager);
		$searchResult = new SearchResult();

		$this->assertSame([], $contactsSearch->search($searchResult, 'ann', self::OPTIONS));
		$this->assertSame([], $contactsSearch->search($searchResult, 'ann', self::OPTIONS));
	}

	public function testSearchesAgainForOtherParameters(): void {
		$searchResult = new SearchResult();
		$this->contactsSearch->search($searchResult, 'ann', self::OPTIONS);
		$this->contactsSearch->search($searchResult, 'bob', self::OPTIONS);
		$this->contactsSearch->search($searchResult, 'ann', ['enumeration' => false] + self::OPTIONS);

		$this->assertSame(3, $this->searches);
	}

	public function testSearchesAgainForNextSearch(): void {
		$searchResult = new SearchResult();
		$this->contactsSearch->search($searchResult, 'ann', self::OPTIONS);
		$searchResult = new SearchResult();

		$this->assertSame([['FN' => 'ann', 'UID' => 2]], $this->contactsSearch->search($searchResult, 'ann', self::OPTIONS));
	}
}
