<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Tests\Migration;

use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OC\Repair\Events\RepairWarningEvent;
use OCA\User_LDAP\Mapping\UserMapping;
use OCA\User_LDAP\Migration\Version3000Date20261209120000;
use OCA\User_LDAP\Migration\Version3000Date20261209120001;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * Copies the LDAP user mapping into the user directory
 */
#[Group('DB')]
class Version3000Date20261209120000Test extends TestCase {
	private IDBConnection $connection;

	private IUserDirectory $directory;

	private string $prefix;

	private bool $createdTable = false;

	/** @var list<string> */
	private array $names = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
		$this->directory = Server::get(IUserDirectory::class);
		$this->prefix = $this->getUniqueID('ldapmig_');

		if (!$this->connection->tableExists('ldap_user_mapping')) {
			$schema = new SchemaWrapper(Server::get(Connection::class));
			$table = $schema->createTable('ldap_user_mapping');
			$table->addColumn('ldap_dn', Types::STRING, ['notnull' => true, 'length' => 4000, 'default' => '']);
			$table->addColumn('owncloud_name', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$table->addColumn('directory_uuid', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
			$table->addColumn('ldap_dn_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->setPrimaryKey(['owncloud_name']);
			Server::get(Connection::class)->migrateToSchema($schema->getWrappedSchema());
			$this->createdTable = true;
		}
	}

	#[\Override]
	protected function tearDown(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('ldap_user_mapping')
			->where($qb->expr()->in('owncloud_name', $qb->createNamedParameter($this->names, IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
		if ($this->createdTable) {
			$this->connection->dropTable('ldap_user_mapping');
		}
		foreach ($this->names as $name) {
			$entry = $this->directory->getByLegacyUid($name);
			if ($entry !== null && $entry->getLegacyUid() === $name) {
				$this->directory->unassign($entry);
			}
		}
		parent::tearDown();
	}

	private function insertMapping(string $name, ?string $uuid = null, ?string $dn = null): void {
		$this->names[] = $name;
		$dn ??= 'uid=' . $name . ',dc=example,dc=org';
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('ldap_user_mapping')
			->values([
				'ldap_dn' => $qb->createNamedParameter($dn),
				'owncloud_name' => $qb->createNamedParameter($name),
				'directory_uuid' => $qb->createNamedParameter($uuid ?? 'uuid-' . $name),
				'ldap_dn_hash' => $qb->createNamedParameter(hash('sha256', $dn)),
			])
			->executeStatement();
	}

	private function runMigration(IOutput $output, IEventDispatcher $eventDispatcher): void {
		$migration = new Version3000Date20261209120000($this->connection, $this->directory, $eventDispatcher);
		$migration->postSchemaChange($output, fn (): SchemaWrapper => new SchemaWrapper(Server::get(Connection::class)), []);
	}

	private function assertLdapEntry(string $name): IDirectoryEntry {
		$entry = $this->directory->getByExternalId(UserMapping::BACKEND_ID, 'uuid-' . $name);
		$this->assertInstanceOf(IDirectoryEntry::class, $entry);
		$this->assertSame($name, $entry->getLegacyUid());
		$this->assertSame('uid=' . $name . ',dc=example,dc=org', $entry->getExternalRef());
		return $entry;
	}

	public function testCopiesMappingsAndIsRepeatable(): void {
		$alice = $this->prefix . '_alice';
		$bob = $this->prefix . '_bob';
		$this->insertMapping($alice);
		$this->insertMapping($bob);

		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->never())->method('dispatchTyped');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('warning');
		$this->runMigration($output, $eventDispatcher);
		$this->runMigration($output, $eventDispatcher);

		$this->assertLdapEntry($alice);
		$this->assertLdapEntry($bob);
	}

	public function testTakesOverEntriesOfDelegatingBackends(): void {
		$samlUser = $this->prefix . '_saml';
		$oidcUser = $this->prefix . '_oidc';
		$saml = $this->directory->assign('user_saml', $samlUser, $samlUser, 'SAML User', home: '/srv/saml');
		$oidc = $this->directory->assign('user_oidc', 'provider:sub', $oidcUser);
		$this->insertMapping($samlUser);
		$this->insertMapping($oidcUser);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('warning');
		$output->expects($this->exactly(2))->method('info');
		$this->runMigration($output, $this->createMock(IEventDispatcher::class));

		$this->assertSame($saml->getId(), $this->assertLdapEntry($samlUser)->getId());
		$this->assertSame($oidc->getId(), $this->assertLdapEntry($oidcUser)->getId());
		$this->assertNull($this->directory->getByExternalId('user_saml', $samlUser));
		$this->assertNull($this->directory->getByExternalId('user_oidc', 'provider:sub'));
	}

	public function testSkipsUsersOfOtherBackends(): void {
		$name = $this->prefix . '_db';
		$this->directory->assign('database', $name, $name);
		$this->insertMapping($name);

		$warning = 'LDAP user "' . $name . '" was not copied: the database user backend owns this user id';
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($warning);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->once())->method('dispatchTyped')
			->with($this->callback(fn (RepairWarningEvent $event): bool => $event->getMessage() === $warning));
		$this->runMigration($output, $eventDispatcher);

		$this->assertSame('database', $this->directory->getByLegacyUid($name)?->getBackendId());
		$this->assertNull($this->directory->getByExternalId(UserMapping::BACKEND_ID, 'uuid-' . $name));
	}

	public function testCopiesUidsOnlyDifferingByCaseWithAnotherLoginName(): void {
		$name = $this->prefix . '_case';
		$other = $this->prefix . '_CASE';
		$this->names[] = $other;
		$this->directory->assign('user_saml', $other, $other);
		$this->insertMapping($name);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')
			->with($this->stringStartsWith('LDAP user "' . $name . '" only differs by case from user "' . $other . '" of the user_saml user backend and now has the login name "' . $name . '_'));
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->once())->method('dispatchTyped')->with($this->isInstanceOf(RepairWarningEvent::class));
		$this->runMigration($output, $eventDispatcher);

		$entry = $this->assertLdapEntry($name);
		$this->assertNotSame($name, $entry->getIdentifier());
		$this->assertStringStartsWith($name . '_', $entry->getIdentifier());
		$this->assertSame('user_saml', $this->directory->getByLegacyUid($other)?->getBackendId());
	}

	public function testDropsMappingOnlyWhenEveryUserWasCopied(): void {
		$copied = $this->prefix . '_copied';
		$uncopied = $this->prefix . '_db';
		$this->insertMapping($copied);
		$this->runMigration($this->createMock(IOutput::class), $this->createMock(IEventDispatcher::class));
		$this->assertTrue($this->runDropMigration($this->createMock(IOutput::class), $this->createMock(IEventDispatcher::class)));

		$this->directory->assign('database', $uncopied, $uncopied);
		$this->insertMapping($uncopied);
		$this->runMigration($this->createMock(IOutput::class), $this->createMock(IEventDispatcher::class));

		$warning = '1 LDAP users were not copied to the user directory, so the ldap_user_mapping table is kept and nothing is lost';
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($warning);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->once())->method('dispatchTyped')
			->with($this->callback(fn (RepairWarningEvent $event): bool => $event->getMessage() === $warning));
		$this->assertFalse($this->runDropMigration($output, $eventDispatcher));
	}

	/**
	 * @return bool whether the migration drops the mapping table
	 */
	private function runDropMigration(IOutput $output, IEventDispatcher $eventDispatcher): bool {
		$migration = new Version3000Date20261209120001($this->connection, $this->directory, $eventDispatcher);
		$schema = $migration->changeSchema($output, fn (): SchemaWrapper => new SchemaWrapper(Server::get(Connection::class)), []);
		return $schema instanceof ISchemaWrapper && !$schema->hasTable('ldap_user_mapping');
	}

	public function testSkipsDuplicateUuidsAndDnsWithoutFailing(): void {
		$first = $this->prefix . '_a';
		$sameUuid = $this->prefix . '_b';
		$sameDn = $this->prefix . '_c';
		$this->insertMapping($first);
		$this->insertMapping($sameUuid, 'uuid-' . $first, 'uid=other,dc=example,dc=org');
		$this->insertMapping($sameDn, null, 'uid=' . $first . ',dc=example,dc=org');

		$output = $this->createMock(IOutput::class);
		$output->expects($this->exactly(2))->method('warning');
		$this->runMigration($output, $this->createMock(IEventDispatcher::class));

		$this->assertLdapEntry($first);
		$this->assertNull($this->directory->getByExternalId(UserMapping::BACKEND_ID, 'uuid-' . $sameDn));
		$this->assertSame($first, $this->directory->getByExternalId(UserMapping::BACKEND_ID, 'uuid-' . $first)?->getLegacyUid());
	}
}
