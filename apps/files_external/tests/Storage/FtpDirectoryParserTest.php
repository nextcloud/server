<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Tests\Storage;

use OCA\Files_External\Lib\Storage\FtpConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FtpDirectoryParserTest extends TestCase {
	private function parse(string $method, array $rows): array|int|false|null {
		$connection = new class extends FtpConnection {
			public function __construct() {
			}
			public function __destruct() {
			}
		};
		return (new \ReflectionMethod(FtpConnection::class, $method))->invoke($connection, $rows);
	}

	public function testMlstUsesOnlyValidUtcFactsFromACompleteResponse(): void {
		$epoch = (new \DateTimeImmutable('2026-03-30T12:34:56Z'))->getTimestamp();
		$entry = ' type=dir;Modify=20260330123456.123;unique=a; /name with space';
		$this->assertSame($epoch, $this->parse('parseMlstModificationTime', ['250-Listing', $entry, '250 End']));
		$this->assertNull($this->parse('parseMlstModificationTime', ['250-Listing', $entry, '450 Unknown']));
		foreach ([' type=dir; /;Modify=20260330123456;', ' modify=20260231123456; /dir'] as $invalid) {
			$this->assertNull($this->parse('parseMlstModificationTime', ['250-Listing', $invalid, '250 End']));
		}
	}

	public function testMlsdNormalizesTypesAndPreservesNamesAndOpaqueFacts(): void {
		$entries = $this->parse('normalizeMlsdListing', [
			['Type' => 'cDir', 'name' => '.'],
			['TYPE' => 'PDIR', 'name' => '..'],
			['type' => 'Dir', 'name' => '/parent/.Private Folder'],
			['type' => 'File', 'name' => 'Résumé  #%.txt', 'Unique' => 'AbC'],
		]);
		$this->assertSame(['cdir', 'pdir', 'dir', 'file'], array_column($entries, 'type'));
		$this->assertSame(['.', '..', '.Private Folder', 'Résumé  #%.txt'], array_column($entries, 'name'));
		$this->assertSame('AbC', $entries[3]['unique']);
		$this->assertFalse($this->parse('normalizeMlsdListing', [['name' => 'missing type']]));
	}

	public function testUnixListPreservesHiddenNamesAndEmptyDirectory(): void {
		$this->assertSame([], $this->parse('parseRawList', ['total 0']));
		$entries = $this->parse('parseRawList', [
			'total 12',
			'drwxr-xr-x 2 100 100 4096 Dec  2 01:04 .',
			'drwxr-xr-x 3 100 100 4096 Dec  2 01:04 ..',
			'-rw------- 1 100 100    4 Dec  2 01:04 .hidden  Name',
		]);
		$this->assertSame(['cdir', 'pdir', 'file'], array_column($entries, 'type'));
		$this->assertSame('.hidden  Name', $entries[2]['name']);
	}

	public function testWindowsListAcceptsShortAndLongDates(): void {
		$entries = $this->parse('parseRawList', [
			'12-02-26  03:04PM       <DIR>          Mixed Folder',
			'12-02-2026  03:04PM         42          A  B.txt',
			'2026-12-02  15:04          <DIR>          .Hidden',
		]);
		$this->assertSame(['dir', 'file', 'dir'], array_column($entries, 'type'));
		$this->assertSame(['Mixed Folder', 'A  B.txt', '.Hidden'], array_column($entries, 'name'));
		$this->assertSame(['20261202150400', '20261202150400', '20261202150400'], array_column($entries, 'modify'));
	}

	public static function unreadableListings(): array {
		return [
			[['total 1', 'unrecognized record']],
			[['total 1', '12-02-2026  99:99AM   <DIR>   sub']],
			[['12-02-26 03:04PM <UNKNOWN> sub']],
			[['unknown format but with 4 Dec 2 01:04 name']],
			[['-rw-r--r-- 1 100 100 4 Dec 2 01:04 visible', 'invalid trailing record']],
		];
	}

	#[DataProvider('unreadableListings')]
	public function testUnknownListingNeverLooksEmptyOrComplete(array $rows): void {
		$this->assertFalse($this->parse('parseRawList', $rows));
	}
}
