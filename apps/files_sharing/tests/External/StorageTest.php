<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Tests\External;

use OC\Files\Cache\CacheEntry;
use OC\Memcache\ArrayCache;
use OCA\Files_Sharing\External\Storage;
use OCP\Constants;
use OCP\Files\Cache\ICache;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Sabre\DAV\Xml\Property\ResourceType;
use Test\TestCase;

#[Group(name: 'DB')]
class StorageTest extends TestCase {
	private const OCM = '{http://open-cloud-mesh.org/ns}share-permissions';
	private const OCS = '{http://open-collaboration-services.org/ns}share-permissions';
	private const OC = '{http://owncloud.org/ns}permissions';

	/**
	 * A remote file with an unchanged ETag and the given cached permissions
	 */
	private function getStorage(array $properties, int $cached = Constants::PERMISSION_READ): Storage {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(new CacheEntry(['etag' => 'abc', 'permissions' => $cached]));
		$storage = $this->getMockBuilder(Storage::class)
			->disableOriginalConstructor()
			->onlyMethods(['propfind', 'getCache', 'init'])
			->getMock();
		$storage->method('getCache')->willReturn($cache);
		self::invokePrivate($storage, 'statCache', [new ArrayCache()]);
		$storage->method('propfind')->willReturn($properties + [
			'{DAV:}getetag' => '"abc"',
			'{DAV:}resourcetype' => new ResourceType(),
			'{DAV:}getcontenttype' => 'text/plain',
		]);
		return $storage;
	}

	#[TestWith(['["read"]', Constants::PERMISSION_READ])]
	#[TestWith(['["read","update"]', Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE])]
	#[TestWith(['["read","delete"]', Constants::PERMISSION_READ | Constants::PERMISSION_DELETE])]
	#[TestWith(['["read","create"]', Constants::PERMISSION_READ | Constants::PERMISSION_CREATE])]
	#[TestWith(['["read","write"]', Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE])]
	#[TestWith(['[]', 0])]
	public function testOcmPermissionsOnly(string $ocmPermissions, int $expected): void {
		$storage = $this->getStorage([self::OCM => $ocmPermissions]);

		$this->assertSame($expected, $storage->getPermissions(''));
		$this->assertSame($expected, $storage->getMetaData('')['permissions']);
	}

	#[TestWith(['["read","update"]', Constants::PERMISSION_READ, true])]
	#[TestWith(['["read"]', Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, true])]
	#[TestWith(['["read"]', Constants::PERMISSION_READ, false])]
	public function testChangedOcmPermissionsAreAnUpdate(string $ocmPermissions, int $cached, bool $updated): void {
		$this->assertSame($updated, $this->getStorage([self::OCM => $ocmPermissions], $cached)->hasUpdated('', 0));
	}

	/**
	 * Cached and checked permissions agree with both properties, and a change
	 * with the same ETag is noticed
	 */
	#[TestWith(['1', Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE])]
	#[TestWith(['3', Constants::PERMISSION_READ])]
	public function testOcsAndOcmPermissions(string $ocsPermissions, int $cached): void {
		$storage = $this->getStorage([self::OCS => $ocsPermissions, self::OCM => '["read"]'], $cached);

		$this->assertSame((int)$ocsPermissions, $storage->getPermissions(''));
		$this->assertSame((int)$ocsPermissions, $storage->getMetaData('')['permissions']);
		$this->assertTrue($storage->hasUpdated('', 0));
	}

	public function testOwnCloudPermissionsStayCached(): void {
		$storage = $this->getStorage([self::OCS => '1', self::OC => 'GW']);

		$this->assertSame(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, $storage->getMetaData('')['permissions']);
	}
}
