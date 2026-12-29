<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Proxy;

use OCA\DAV\CalDAV\Proxy\Proxy;
use OCA\DAV\CalDAV\Proxy\ProxyMapper;
use OCP\IDBConnection;
use OCP\Server;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ProxyMapperTest extends TestCase {
	private const PREFIX = 'principals/users/proxy-mapper-test';

	private ProxyMapper $mapper;

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = Server::get(ProxyMapper::class);
	}

	#[\Override]
	protected function tearDown(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('dav_cal_proxy')
			->where($qb->expr()->like('owner_id', $qb->createNamedParameter(self::PREFIX . '%')))
			->executeStatement();

		parent::tearDown();
	}

	private function insertProxy(string $owner, string $proxyId): void {
		$proxy = new Proxy();
		$proxy->setOwnerId($owner);
		$proxy->setProxyId($proxyId);
		$proxy->setPermissions(ProxyMapper::PERMISSION_READ);
		$this->mapper->insert($proxy);
	}

	public function testDeleteAllByPrincipal(): void {
		$deleted = self::PREFIX . '_1';
		// Matches the pattern "_1" and starts with the same user id
		$others = [self::PREFIX . 'x1', self::PREFIX . '_12'];
		$owner = self::PREFIX . '-owner';
		$delegate = self::PREFIX . '-delegate';
		foreach ([$deleted, ...$others] as $principal) {
			$this->insertProxy($owner, $principal);
			$this->insertProxy($principal, $delegate);
		}

		$this->mapper->deleteAllByPrincipal($deleted);

		$this->assertEqualsCanonicalizing($others, array_map(static fn (Proxy $proxy) => $proxy->getProxyId(), $this->mapper->getProxiesOf($owner)));
		$this->assertEqualsCanonicalizing($others, array_map(static fn (Proxy $proxy) => $proxy->getOwnerId(), $this->mapper->getProxiesFor($delegate)));
	}
}
