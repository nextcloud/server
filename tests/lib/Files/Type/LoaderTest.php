<?php

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Test\Files\Type;

use OC\Files\Type\Loader;
use OC\Memcache\ArrayCache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class LoaderTest extends TestCase {
	protected IDBConnection $db;
	protected ArrayCache $cache;
	protected Loader $loader;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->db = Server::get(IDBConnection::class);
		$this->cache = new ArrayCache('');
		$this->loader = $this->createLoader();
	}

	#[\Override]
	protected function tearDown(): void {
		$deleteMimetypes = $this->db->getQueryBuilder();
		$deleteMimetypes->delete('mimetypes')
			->where($deleteMimetypes->expr()->like(
				'mimetype', $deleteMimetypes->createPositionalParameter('testing/%')
			));
		$deleteMimetypes->executeStatement();
		$this->loader->reset();
		parent::tearDown();
	}

	public function testGetMimetype(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('mimetypes')
			->values([
				'mimetype' => $qb->createPositionalParameter('testing/mymimetype')
			]);
		$qb->executeStatement();

		$this->assertTrue($this->loader->exists('testing/mymimetype'));
		$mimetypeId = $this->loader->getId('testing/mymimetype');
		$this->assertNotNull($mimetypeId);

		$mimetype = $this->loader->getMimetypeById($mimetypeId);
		$this->assertEquals('testing/mymimetype', $mimetype);
	}

	public function testGetNonexistentMimetype(): void {
		$this->assertFalse($this->loader->exists('testing/nonexistent'));
		// hopefully this ID doesn't exist
		$this->assertNull($this->loader->getMimetypeById(12345));
	}

	public function testStore(): void {
		$this->assertFalse($this->loader->exists('testing/mymimetype'));
		$mimetypeId = $this->loader->getId('testing/mymimetype');

		$qb = $this->db->getQueryBuilder();
		$qb->select('mimetype')
			->from('mimetypes')
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($mimetypeId)));

		$result = $qb->executeQuery();
		$mimetype = $result->fetchAssociative();
		$result->closeCursor();
		$this->assertEquals('testing/mymimetype', $mimetype['mimetype']);

		$this->assertEquals('testing/mymimetype', $this->loader->getMimetypeById($mimetypeId));
		$this->assertEquals($mimetypeId, $this->loader->getId('testing/mymimetype'));
	}

	public function testStoreExists(): void {
		$mimetypeId = $this->loader->getId('testing/mymimetype');
		$mimetypeId2 = $this->loader->getId('testing/mymimetype');

		$this->assertEquals($mimetypeId, $mimetypeId2);
	}

	private function createLoader(): Loader {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createLocal')->willReturn($this->cache);
		return new Loader($this->db, $cacheFactory);
	}

	private function insertMimetype(string $mimetype): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('mimetypes')
			->values(['mimetype' => $qb->createPositionalParameter($mimetype)])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	public function testMimetypesAreLoadedFromTheCache(): void {
		$this->cache->set('mimetypes', [123456 => 'testing/cached']);

		$this->assertSame('testing/cached', $this->createLoader()->getMimetypeById(123456));
	}

	public function testMimetypeMissingInTheCacheIsLoadedFromTheDatabase(): void {
		$this->loader->getMimetypeById(1);
		$id = $this->insertMimetype('testing/added-elsewhere');

		$loader = $this->createLoader();
		$this->assertSame('testing/added-elsewhere', $loader->getMimetypeById($id));
		$this->assertTrue($loader->exists('testing/added-elsewhere'));
		$this->assertSame($id, $loader->getId('testing/added-elsewhere'));
	}

	public function testMimetypeAddedElsewhereIsFoundByTheSameLoader(): void {
		$this->loader->getMimetypeById(1);
		$id = $this->insertMimetype('testing/added-elsewhere');

		$this->assertSame('testing/added-elsewhere', $this->loader->getMimetypeById($id));
		$this->assertTrue($this->loader->exists('testing/added-elsewhere'));
		$this->assertSame($id, $this->loader->getId('testing/added-elsewhere'));
	}

	public function testExistsFindsMimetypeAddedElsewhere(): void {
		$this->assertFalse($this->loader->exists('testing/added-elsewhere'));
		$this->insertMimetype('testing/added-elsewhere');

		$this->assertTrue($this->loader->exists('testing/added-elsewhere'));
	}

	public function testStoreInvalidatesTheCache(): void {
		$this->loader->getMimetypeById(1);
		$this->assertTrue($this->cache->hasKey('mimetypes'));

		$this->loader->getId('testing/stored');
		$this->assertFalse($this->cache->hasKey('mimetypes'));
	}
}
