<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\User_LDAP\Tests\Mapping;

use NCU\User\Directory\IUserDirectory;
use OCA\User_LDAP\Mapping\UserMapping;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\Server;
use OCP\Support\Subscription\IAssertion;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Class UserMappingTest
 *
 *
 * @package OCA\User_LDAP\Tests\Mapping
 */
class UserMappingTest extends AbstractMappingTestCase {
	#[\Override]
	public function getMapper(IDBConnection $dbMock, ICacheFactory $cacheFactory, IAppConfig $appConfig, bool $isCLI = true): UserMapping {
		return new UserMapping($dbMock, $cacheFactory, $appConfig, $isCLI, $this->createMock(IAssertion::class), $this->createMock(IRequest::class), Server::get(IUserDirectory::class), $this->createMock(LoggerInterface::class));
	}

	#[Group('DB')]
	public function testIgnoresUsersOfOtherBackends(): void {
		$directory = Server::get(IUserDirectory::class);
		$mapper = $this->getMapper(Server::get(IDBConnection::class), $this->createMock(ICacheFactory::class), $this->createMock(IAppConfig::class));
		$mapper->clear();

		$entry = $directory->assign('database', 'ldap-test-db-user', 'ldap-test-db-user');
		try {
			$this->assertFalse($mapper->getDNByName('ldap-test-db-user'));
			$this->assertFalse($mapper->unmap('ldap-test-db-user'));
			$this->assertFalse($mapper->map('uid=db,dc=example,dc=org', 'ldap-test-db-user', 'db-uuid'));
			$this->assertFalse($mapper->map('uid=db,dc=example,dc=org', 'LDAP-TEST-DB-USER', 'db-uuid'));
			$this->assertSame(0, $mapper->count());
			$this->assertNotNull($directory->getByUid('ldap-test-db-user'));
		} finally {
			$directory->unassign($entry->getBackendId(), $entry);
		}
	}

	#[Group('DB')]
	public function testInvalidatedUuids(): void {
		$mapper = $this->getMapper(Server::get(IDBConnection::class), $this->createMock(ICacheFactory::class), $this->createMock(IAppConfig::class));
		$mapper->clear();
		$mapper->map('uid=valid,dc=example,dc=org', 'ldap-valid', 'valid-uuid');
		$mapper->map('uid=invalid,dc=example,dc=org', 'ldap-invalid', 'invalidated_0123456789ab');

		$this->assertSame(1, $mapper->countInvalidated());
		$this->assertSame([[
			'dn' => 'uid=invalid,dc=example,dc=org',
			'name' => 'ldap-invalid',
			'uuid' => 'invalidated_0123456789ab',
		]], $mapper->getList(0, 10, true));
		$this->assertCount(2, $mapper->getList());
		$mapper->clear();
	}

	#[Group('DB')]
	public function testGetListPagesByOffset(): void {
		$mapper = $this->getMapper(Server::get(IDBConnection::class), $this->createMock(ICacheFactory::class), $this->createMock(IAppConfig::class));
		$mapper->clear();
		for ($i = 0; $i < 7; $i++) {
			$mapper->map('uid=page' . $i . ',dc=example,dc=org', 'ldap-page-' . $i, 'page-uuid-' . $i);
		}

		$names = fn (array $list): array => array_column($list, 'name');
		$this->assertSame(['ldap-page-0', 'ldap-page-1', 'ldap-page-2'], $names($mapper->getList(0, 3)));
		$this->assertSame(['ldap-page-3', 'ldap-page-4', 'ldap-page-5'], $names($mapper->getList(3, 3)));
		$this->assertSame(['ldap-page-6'], $names($mapper->getList(6, 3)));

		$fresh = $this->getMapper(Server::get(IDBConnection::class), $this->createMock(ICacheFactory::class), $this->createMock(IAppConfig::class));
		$this->assertSame(['ldap-page-4', 'ldap-page-5'], $names($fresh->getList(4, 2)));
		$this->assertSame(['ldap-page-5', 'ldap-page-6'], $names($fresh->getList(5)));
		$this->assertSame([], $fresh->getList(7, 3));
		$mapper->clear();
	}
}
