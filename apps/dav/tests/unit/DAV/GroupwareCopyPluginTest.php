<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\DAV;

use OCA\DAV\DAV\GroupwareCopyPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\CalDAV\ICalendar;
use Sabre\CalDAV\ICalendarObject;
use Sabre\CardDAV\IAddressBook;
use Sabre\CardDAV\ICard;
use Sabre\DAV\Exception\UnsupportedMediaType;
use Sabre\DAV\ICollection;
use Sabre\DAV\IFile;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use Test\TestCase;

class GroupwareCopyPluginTest extends TestCase {
	private Tree&MockObject $tree;
	private GroupwareCopyPlugin $plugin;

	protected function setUp(): void {
		parent::setUp();

		$this->tree = $this->createMock(Tree::class);
		$server = $this->createMock(Server::class);
		$server->tree = $this->tree;
		$server->expects($this->once())
			->method('on')
			->with('beforeCopy', $this->anything());

		$this->plugin = new GroupwareCopyPlugin();
		$this->plugin->initialize($server);
	}

	public static function dataBeforeCopy(): array {
		return [
			'contact into address book' => [IAddressBook::class, ICard::class, false],
			'calendar object into address book' => [IAddressBook::class, ICalendarObject::class, true],
			'file into address book' => [IAddressBook::class, IFile::class, true],
			'folder into address book' => [IAddressBook::class, ICollection::class, true],
			'calendar object into calendar' => [ICalendar::class, ICalendarObject::class, false],
			'contact into calendar' => [ICalendar::class, ICard::class, true],
			'file into calendar' => [ICalendar::class, IFile::class, true],
			'contact into folder' => [ICollection::class, ICard::class, false],
			'file into folder' => [ICollection::class, IFile::class, false],
		];
	}

	/**
	 * @param class-string $destinationParentClass
	 * @param class-string $sourceClass
	 */
	#[DataProvider('dataBeforeCopy')]
	public function testBeforeCopy(string $destinationParentClass, string $sourceClass, bool $rejected): void {
		$destinationParent = $this->createMock($destinationParentClass);
		$source = $this->createMock($sourceClass);
		$this->tree->method('getNodeForPath')
			->willReturnMap([
				['destination/parent', $destinationParent],
				['source/node', $source],
			]);

		if ($rejected) {
			$this->expectException(UnsupportedMediaType::class);
		}

		$this->plugin->beforeCopy('source/node', 'destination/parent/new.vcf');
		$this->addToAssertionCount(1);
	}
}
