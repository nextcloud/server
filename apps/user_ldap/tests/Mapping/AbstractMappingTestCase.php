<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\User_LDAP\Tests\Mapping;

use OC\Memcache\ArrayCache;
use OCA\User_LDAP\Mapping\AbstractMapping;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

abstract class AbstractMappingTestCase extends \Test\TestCase {

	private ICacheFactory&MockObject $cacheFactoryMock;

	private IAppConfig&MockObject $configMock;

	abstract public function getMapper(IDBConnection $dbMock, ICacheFactory $cacheFactory, IAppConfig $appConfig, bool $isCLI = true): AbstractMapping;

	protected function setUp(): void {
		parent::setUp();
		$this->cacheFactoryMock = $this->createMock(ICacheFactory::class);
		$this->configMock = $this->createMock(IAppConfig::class);
	}

	/**
	 * kiss test on isColNameValid
	 */
	public function testIsColNameValid(): void {
		$dbMock = $this->createMock(IDBConnection::class);
		$mapper = $this->getMapper($dbMock, $this->cacheFactoryMock, $this->configMock);

		$this->assertTrue($mapper->isColNameValid('ldap_dn'));
		$this->assertFalse($mapper->isColNameValid('foobar'));
	}

	/**
	 * returns an array of test entries with dn, name and uuid as keys
	 * @return array
	 */
	protected static function getTestData(): array {
		return [
			[
				'dn' => 'uid=foobar,dc=example,dc=org',
				'name' => 'Foobar',
				'uuid' => '1111-AAAA-1234-CDEF',
			],
			[
				'dn' => 'uid=barfoo,dc=example,dc=org',
				'name' => 'Barfoo',
				'uuid' => '2222-BBBB-1234-CDEF',
			],
			[
				'dn' => 'uid=barabara,dc=example,dc=org',
				'name' => 'BaraBara',
				'uuid' => '3333-CCCC-1234-CDEF',
			]
		];
	}

	/**
	 * calls map() on the given mapper and asserts result for true
	 * @param AbstractMapping $mapper
	 * @param array $data
	 */
	protected function mapEntries(AbstractMapping $mapper, array $data): void {
		foreach ($data as $entry) {
			$done = $mapper->map($entry['dn'], $entry['name'], $entry['uuid']);
			$this->assertTrue($done);
		}
	}

	/**
	 * initializes environment for a test run and returns an array with
	 * test objects. Preparing environment means that all mappings are cleared
	 * first and then filled with test entries.
	 * @return array 0 = \OCA\User_LDAP\Mapping\AbstractMapping, 1 = array of
	 *               users or groups
	 */
	private function initTest(): array {
		$dbc = Server::get(IDBConnection::class);
		$mapper = $this->getMapper($dbc, $this->cacheFactoryMock, $this->configMock);
		$data = $this->getTestData();
		// make sure DB is pristine, then fill it with test entries
		$mapper->clear();
		$this->mapEntries($mapper, $data);

		return [$mapper, $data];
	}

	/**
	 * A name looked up before it is mapped must be found once the CLI maps it,
	 * because the CLI does not write to the local cache of web requests.
	 */
	#[Group('DB')]
	public function testGetDNByNameFindsNameMappedAfterLookup(): void {
		$localCache = new ArrayCache();
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isLocalCacheAvailable')->willReturn(true);
		$cacheFactory->method('createLocal')->willReturn($localCache);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('yes');
		$dbc = Server::get(IDBConnection::class);
		$data = $this->getTestData();

		$webMapper = $this->getMapper($dbc, $cacheFactory, $config, false);
		$webMapper->clear();
		$this->assertFalse($webMapper->getDNByName($data[0]['name']));
		$this->assertFalse($localCache->hasKey($data[0]['name']));
		// a cached miss
		$localCache->set($data[1]['name'], false);

		$cliMapper = $this->getMapper($dbc, $this->cacheFactoryMock, $this->configMock);
		$this->mapEntries($cliMapper, [$data[0], $data[1]]);

		$webMapper = $this->getMapper($dbc, $cacheFactory, $config, false);
		$this->assertSame($data[0]['dn'], $webMapper->getDNByName($data[0]['name']));
		$this->assertSame($data[1]['dn'], $webMapper->getDNByName($data[1]['name']));
		$this->assertSame($data[0]['dn'], $localCache->get($data[0]['name']));
		$this->assertSame($data[1]['dn'], $localCache->get($data[1]['name']));
	}

	/**
	 * tests map() method with input that should result in not-mapping.
	 * Hint: successful mapping is tested inherently with mapEntries().
	 */
	#[Group('DB')]
	public function testMap(): void {
		[$mapper, $data] = $this->initTest();

		// test that mapping will not happen when it shall not
		$tooLongDN = 'uid=joann,ou=Secret Small Specialized Department,ou=Some Tremendously Important Department,ou=Another Very Important Department,ou=Pretty Meaningful Derpartment,ou=Quite Broad And General Department,ou=The Topmost Department,dc=hugelysuccessfulcompany,dc=com';
		$paramKeys = ['', 'dn', 'name', 'uuid', $tooLongDN];
		foreach ($paramKeys as $key) {
			$failEntry = $data[0];
			if (!empty($key)) {
				$failEntry[$key] = 'do-not-get-mapped';
			}
			$isMapped = $mapper->map($failEntry['dn'], $failEntry['name'], $failEntry['uuid']);
			$this->assertFalse($isMapped);
		}
	}

	/**
	 * tests unmap() for both successful and unsuccessful removing of
	 * mapping entries
	 */
	#[Group('DB')]
	public function testUnmap(): void {
		[$mapper, $data] = $this->initTest();

		foreach ($data as $entry) {
			$fdnBefore = $mapper->getDNByName($entry['name']);
			$result = $mapper->unmap($entry['name']);
			$fdnAfter = $mapper->getDNByName($entry['name']);
			$this->assertTrue($result);
			$this->assertSame($fdnBefore, $entry['dn']);
			$this->assertFalse($fdnAfter);
		}

		$result = $mapper->unmap('notAnEntry');
		$this->assertFalse($result);
	}

	/**
	 * tests getDNByName(), getNameByDN() and getNameByUUID() for successful
	 * and unsuccessful requests.
	 */
	#[Group('DB')]
	public function testGetMethods(): void {
		[$mapper, $data] = $this->initTest();

		foreach ($data as $entry) {
			$fdn = $mapper->getDNByName($entry['name']);
			$this->assertSame($fdn, $entry['dn']);
		}
		$fdn = $mapper->getDNByName('nosuchname');
		$this->assertFalse($fdn);

		foreach ($data as $entry) {
			$name = $mapper->getNameByDN($entry['dn']);
			$this->assertSame($name, $entry['name']);
		}
		$name = $mapper->getNameByDN('nosuchdn');
		$this->assertFalse($name);

		foreach ($data as $entry) {
			$name = $mapper->getNameByUUID($entry['uuid']);
			$this->assertSame($name, $entry['name']);
		}
		$name = $mapper->getNameByUUID('nosuchuuid');
		$this->assertFalse($name);
	}

	/**
	 * tests getNamesBySearch() for successful and unsuccessful requests.
	 */
	#[Group('DB')]
	public function testSearch(): void {
		[$mapper,] = $this->initTest();

		$names = $mapper->getNamesBySearch('oo', '%', '%');
		$this->assertIsArray($names);
		$this->assertSame(2, count($names));
		$this->assertContains('Foobar', $names);
		$this->assertContains('Barfoo', $names);
		$names = $mapper->getNamesBySearch('nada');
		$this->assertIsArray($names);
		$this->assertCount(0, $names);
	}

	/**
	 * tests setDNbyUUID() for successful and unsuccessful update.
	 */
	#[Group('DB')]
	public function testSetDNMethod(): void {
		[$mapper, $data] = $this->initTest();

		$newDN = 'uid=modified,dc=example,dc=org';
		$done = $mapper->setDNbyUUID($newDN, $data[0]['uuid']);
		$this->assertTrue($done);
		$fdn = $mapper->getDNByName($data[0]['name']);
		$this->assertSame($fdn, $newDN);

		$newDN = 'uid=notme,dc=example,dc=org';
		$done = $mapper->setDNbyUUID($newDN, 'iamnothere');
		$this->assertFalse($done);
		$name = $mapper->getNameByDN($newDN);
		$this->assertFalse($name);
	}

	/**
	 * tests setUUIDbyDN() for successful and unsuccessful update.
	 */
	#[Group('DB')]
	public function testSetUUIDMethod(): void {
		/** @var AbstractMapping $mapper */
		[$mapper, $data] = $this->initTest();

		$newUUID = 'ABC737-DEF754';

		$done = $mapper->setUUIDbyDN($newUUID, 'uid=notme,dc=example,dc=org');
		$this->assertFalse($done);
		$name = $mapper->getNameByUUID($newUUID);
		$this->assertFalse($name);

		$done = $mapper->setUUIDbyDN($newUUID, $data[0]['dn']);
		$this->assertTrue($done);
		$uuid = $mapper->getUUIDByDN($data[0]['dn']);
		$this->assertSame($uuid, $newUUID);
	}

	/**
	 * tests clear() for successful update.
	 */
	#[Group('DB')]
	public function testClear(): void {
		[$mapper, $data] = $this->initTest();

		$done = $mapper->clear();
		$this->assertTrue($done);
		foreach ($data as $entry) {
			$name = $mapper->getNameByUUID($entry['uuid']);
			$this->assertFalse($name);
		}
	}

	/**
	 * tests clear() for successful update.
	 */
	#[Group('DB')]
	public function testClearCb(): void {
		[$mapper, $data] = $this->initTest();

		$callbackCalls = 0;
		$test = $this;

		$callback = function (string $id) use ($test, &$callbackCalls): void {
			$test->assertTrue(trim($id) !== '');
			$callbackCalls++;
		};

		$done = $mapper->clearCb($callback, $callback);
		$this->assertTrue($done);
		$this->assertSame(count($data) * 2, $callbackCalls);
		foreach ($data as $entry) {
			$name = $mapper->getNameByUUID($entry['uuid']);
			$this->assertFalse($name);
		}
	}

	/**
	 * tests getList() method
	 */
	#[Group('DB')]
	public function testList(): void {
		[$mapper, $data] = $this->initTest();

		// get all entries without specifying offset or limit
		$results = $mapper->getList();
		$this->assertCount(3, $results);

		// get all-1 entries by specifying offset, and an high limit
		// specifying only offset without limit will not work by underlying lib
		$results = $mapper->getList(1, 999);
		$this->assertCount(count($data) - 1, $results);

		// get first 2 entries by limit, but not offset
		$results = $mapper->getList(0, 2);
		$this->assertCount(2, $results);

		// get 2nd entry by specifying both offset and limit
		$results = $mapper->getList(1, 1);
		$this->assertCount(1, $results);
	}

	#[Group('DB')]
	public function testGetListOfIdsByDn(): void {
		/** @var AbstractMapping $mapper */
		[$mapper,] = $this->initTest();

		$listOfDNs = [];
		// List size exceeds any single-query chunk limit (65k for most DBs, 9k for SQLite, 5k for Oracle), forcing multiple chunked queries
		for ($i = 0; $i < 66640; $i++) {
			$name = 'as_' . $i;
			$dn = 'uid=' . $name . ',dc=example,dc=org';
			$listOfDNs[] = $dn;
			if ($i % 5000 === 0) {
				$mapper->map($dn, $name, 'fake-uuid-' . $i);
			}
		}

		$result = $mapper->getListOfIdsByDn($listOfDNs);
		$this->assertCount(14, $result);
	}
}
