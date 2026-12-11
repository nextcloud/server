<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Search;

use OC\Search\Filter\BooleanFilter;
use OC\Search\FilterCollection;
use OC\Search\SearchQuery;
use OCA\Files\Search\FilesSearchProvider;
use OC\Files\Search\SearchQuery as FilesSearchQuery;
use OCP\Files\File;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IURLGenerator;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FilesSearchProviderTest extends TestCase {
	private IRootFolder&MockObject $rootFolder;
	private FilesSearchProvider $provider;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$mimeTypeDetector = $this->createMock(IMimeTypeDetector::class);
		$mimeTypeDetector->method('mimeTypeIcon')->willReturn('icon-text');
		$this->rootFolder = $this->createMock(IRootFolder::class);

		$this->provider = new FilesSearchProvider(
			$l10n,
			$this->createMock(IURLGenerator::class),
			$mimeTypeDetector,
			$this->rootFolder,
			$this->createMock(IPreview::class),
		);
	}

	public function testSearchExposesLastModified(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getName')->willReturn('report.txt');
		$file->method('getPath')->willReturn('/alice/files/Docs/report.txt');
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getMTime')->willReturn(1761866199);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('search')->willReturn([$file]);
		$userFolder->method('getRelativePath')->with('/alice/files/Docs/report.txt')->willReturn('/Docs/report.txt');
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$result = $this->provider->search($user, new SearchQuery(new FilterCollection()))->jsonSerialize();

		$this->assertCount(1, $result['entries']);
		$this->assertSame([
			'fileId' => '42',
			'path' => '/Docs/report.txt',
			'lastModified' => '2025-10-30T23:16:39+00:00',
		], $result['entries'][0]->jsonSerialize()['attributes']);
	}

	/**
	 * Runs the search with the given filters and returns the comparisons it sent to the file search.
	 *
	 * @return array<int, array{0: string, 1: mixed}>
	 */
	private function searchComparisons(array $filters): array {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$captured = null;
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('search')->willReturnCallback(function (FilesSearchQuery $query) use (&$captured): array {
			$captured = $query;
			return [];
		});
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$filterObjects = [];
		foreach ($filters as $name => $value) {
			$filterObjects[$name] = new BooleanFilter($value);
		}

		$this->provider->search($user, new SearchQuery(new FilterCollection(...$filterObjects)));

		$this->assertInstanceOf(FilesSearchQuery::class, $captured);
		$operator = $captured->getSearchOperation();

		$result = [];
		foreach ($operator->getArguments() as $comparison) {
			$result[] = [$comparison->getField(), $comparison->getValue()];
		}
		return $result;
	}

	public function testSearchWithIsFavoriteAddsFavoriteComparison(): void {
		$comparisons = $this->searchComparisons(['is-favorite' => '1']);

		$this->assertSame([['favorite', true]], $comparisons);
	}

	public function testSearchWithIsFavoriteFalseSendsNoFavoriteComparison(): void {
		$comparisons = $this->searchComparisons(['is-favorite' => '0']);

		$this->assertSame([], $comparisons);
	}

	public function testSearchWithTitleOnlyIsANoOp(): void {
		$comparisons = $this->searchComparisons(['title-only' => '1']);

		$this->assertSame([], $comparisons);
	}
}
