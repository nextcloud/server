<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OCA\DAV\Connector\Sabre\CachingTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\CalDAV\ICalendar;
use Sabre\CalDAV\ICalendarObject;
use Sabre\CardDAV\IAddressBook;
use Sabre\CardDAV\ICard;
use Sabre\DAV\Exception\UnsupportedMediaType;
use Sabre\DAV\ICollection;
use Sabre\DAV\IFile;
use Sabre\DAV\SimpleCollection;
use Test\TestCase;

class CachingTreeTest extends TestCase {
	public static function dataCopyIntoCollection(): array {
		return [
			'contact into address book' => [IAddressBook::class, ICard::class, false],
			'calendar object into address book' => [IAddressBook::class, ICalendarObject::class, true],
			'file into address book' => [IAddressBook::class, IFile::class, true],
			'calendar object into calendar' => [ICalendar::class, ICalendarObject::class, false],
			'contact into calendar' => [ICalendar::class, ICard::class, true],
			'file into calendar' => [ICalendar::class, IFile::class, true],
			'contact into folder' => [ICollection::class, ICard::class, false],
			'file into folder' => [ICollection::class, IFile::class, false],
		];
	}

	/**
	 * @param class-string<ICollection> $destinationClass
	 * @param class-string<IFile> $sourceClass
	 */
	#[DataProvider('dataCopyIntoCollection')]
	public function testCopy(string $destinationClass, string $sourceClass, bool $rejected): void {
		$destination = $this->createNode($destinationClass, 'destination');
		$source = $this->createNode($sourceClass, 'source');
		$tree = new CachingTree(new SimpleCollection('root', [
			$destination,
			new SimpleCollection('origin', [$source]),
		]));

		$this->expectWrite($destination, $source, $rejected);
		$tree->copy('origin/source', 'destination/new');
	}

	/**
	 * @param class-string<ICollection> $destinationClass
	 * @param class-string<IFile> $sourceClass
	 */
	#[DataProvider('dataCopyIntoCollection')]
	public function testMove(string $destinationClass, string $sourceClass, bool $rejected): void {
		$destination = $this->createNode($destinationClass, 'destination');
		$source = $this->createNode($sourceClass, 'source');
		$tree = new CachingTree(new SimpleCollection('root', [
			$destination,
			new SimpleCollection('origin', [$source]),
		]));

		$source->expects($rejected ? $this->never() : $this->once())
			->method('delete');
		$this->expectWrite($destination, $source, $rejected);
		$tree->move('origin/source', 'destination/new');
	}

	private function expectWrite(ICollection&MockObject $destination, IFile&MockObject $source, bool $rejected): void {
		$source->method('get')
			->willReturn('data');
		$destination->expects($rejected ? $this->never() : $this->once())
			->method('createFile')
			->with('new');

		if ($rejected) {
			$this->expectException(UnsupportedMediaType::class);
		}
	}

	/**
	 * @template T of ICollection|IFile
	 * @param class-string<T> $class
	 * @return T&MockObject
	 */
	private function createNode(string $class, string $name): MockObject {
		$node = $this->createMock($class);
		$node->method('getName')
			->willReturn($name);
		return $node;
	}
}
