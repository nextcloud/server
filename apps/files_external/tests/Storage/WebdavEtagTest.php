<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Tests\Storage;

use OC\Files\Storage\DAV;
use OCP\Files\Cache\ICache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class WebdavEtagTest extends TestCase {
	public static function tags(): array {
		$long = str_repeat('a', 50);
		return [
			'strong' => ['"short"', 'short'],
			'weak' => ['W/"short"', md5('W/"short"')],
			'long' => ['"' . $long . '"', md5($long)],
		];
	}

	#[DataProvider('tags')]
	public function testRemoteAndCachedTagsUseTheSameIdentity(string $remote, string $expected): void {
		$storage = $this->getMockBuilder(DAV::class)
			->setConstructorArgs([['host' => 'example.test', 'user' => 'user', 'password' => 'fixture', 'root' => '/']])
			->onlyMethods(['init', 'propfind', 'getCache'])
			->getMock();
		$storage->expects(self::exactly(2))->method('propfind')->with('sample.txt')->willReturn([
			'{DAV:}getetag' => $remote,
			'{DAV:}getcontenttype' => 'text/plain',
		]);
		$cache = $this->createStub(ICache::class);
		$cache->method('get')->willReturn(['etag' => $expected]);
		$storage->method('getCache')->willReturn($cache);
		self::assertSame($expected, $storage->getETag('sample.txt'));
		self::assertFalse($storage->hasUpdated('sample.txt', 0));
	}
}
