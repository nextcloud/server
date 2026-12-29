<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Federation;

use OCA\DAV\CalDAV\Federation\FederatedCalendarEntity;
use OCA\DAV\CalDAV\Federation\FederatedCalendarMapper;
use OCP\IDBConnection;
use OCP\Server;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class FederatedCalendarMapperTest extends TestCase {
	private const PRINCIPAL = 'principals/users/federated-mapper-test';

	private FederatedCalendarMapper $mapper;

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = Server::get(FederatedCalendarMapper::class);

		if (Server::get(IDBConnection::class)->getDatabaseProvider() === IDBConnection::PLATFORM_ORACLE) {
			$this->markTestSkipped('The remote_Url column can not be written on Oracle because of its mixed case name');
		}
	}

	protected function tearDown(): void {
		foreach ($this->mapper->findByPrincipalUri(self::PRINCIPAL) as $calendar) {
			$this->mapper->delete($calendar);
		}

		parent::tearDown();
	}

	private function insertCalendar(string $uri, int $state): int {
		$calendar = new FederatedCalendarEntity();
		$calendar->setPrincipaluri(self::PRINCIPAL);
		$calendar->setUri($uri);
		$calendar->setRemoteUrl('https://remote.tld/' . $uri);
		$calendar->setDisplayName('Calendar');
		$calendar->setToken('token');
		$calendar->setSharedBy('user@remote.tld');
		$calendar->setSharedByDisplayName('User');
		$calendar->setPermissions(1);
		$calendar->setComponents('VEVENT');
		$calendar->setState($state);
		return $this->mapper->insert($calendar)->getId();
	}

	public function testFindByUri(): void {
		$id = $this->insertCalendar('cal1', FederatedCalendarEntity::STATE_PENDING);
		$this->insertCalendar('cal2', FederatedCalendarEntity::STATE_ACCEPTED);

		$this->assertSame($id, $this->mapper->findByUri(self::PRINCIPAL, 'cal1')?->getId());
		$this->assertNull($this->mapper->findByUri(self::PRINCIPAL, 'cal3'));
	}

	public function testFindByUriWithDuplicates(): void {
		$first = $this->insertCalendar('cal1', FederatedCalendarEntity::STATE_PENDING);
		$this->insertCalendar('cal1', FederatedCalendarEntity::STATE_PENDING);
		$this->assertSame($first, $this->mapper->findByUri(self::PRINCIPAL, 'cal1')?->getId());

		$accepted = $this->insertCalendar('cal1', FederatedCalendarEntity::STATE_ACCEPTED);
		$this->insertCalendar('cal1', FederatedCalendarEntity::STATE_ACCEPTED);
		$this->assertSame($accepted, $this->mapper->findByUri(self::PRINCIPAL, 'cal1')?->getId());
	}
}
