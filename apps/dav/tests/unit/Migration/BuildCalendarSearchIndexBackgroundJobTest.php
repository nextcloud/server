<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Migration;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\Migration\BuildCalendarSearchIndexBackgroundJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group('DB')]
class BuildCalendarSearchIndexBackgroundJobTest extends TestCase {
	private IDBConnection $db;
	private CalDavBackend&MockObject $calDavBackend;
	private LoggerInterface&MockObject $logger;
	private IJobList&MockObject $jobList;
	private ITimeFactory&MockObject $timeFactory;
	private BuildCalendarSearchIndexBackgroundJob $job;
	/** @var list<int> */
	private array $insertedIds = [];

	protected function setUp(): void {
		parent::setUp();

		$this->db = Server::get(IDBConnection::class);
		$this->calDavBackend = $this->createMock(CalDavBackend::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getTime')->willReturn(1700000000);

		$this->job = new BuildCalendarSearchIndexBackgroundJob(
			$this->db,
			$this->calDavBackend,
			$this->logger,
			$this->jobList,
			$this->timeFactory,
		);
	}

	protected function tearDown(): void {
		$query = $this->db->getQueryBuilder();
		$query->delete('calendarobjects')
			->where($query->expr()->in('id', $query->createNamedParameter($this->insertedIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();

		parent::tearDown();
	}

	private function insertCalendarObject(string $uri): int {
		$query = $this->db->getQueryBuilder();
		$query->insert('calendarobjects')
			->values([
				'calendarid' => $query->createNamedParameter(42, IQueryBuilder::PARAM_INT),
				'calendartype' => $query->createNamedParameter(CalDavBackend::CALENDAR_TYPE_CALENDAR, IQueryBuilder::PARAM_INT),
				'uri' => $query->createNamedParameter($uri),
				'calendardata' => $query->createNamedParameter('BEGIN:VCALENDAR' . "\r\n" . 'END:VCALENDAR', IQueryBuilder::PARAM_LOB),
				'componenttype' => $query->createNamedParameter('VEVENT'),
				'size' => $query->createNamedParameter(28, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		$id = $query->getLastInsertId();
		$this->insertedIds[] = $id;
		return $id;
	}

	public function testRunContinuesAfterObjectThatFailsToIndex(): void {
		$prefix = 'build-search-index-' . bin2hex(random_bytes(8));
		$brokenId = $this->insertCalendarObject($prefix . '-broken.ics');
		$healthyId = $this->insertCalendarObject($prefix . '-healthy.ics');

		$indexedUris = [];
		$this->calDavBackend->method('updateProperties')
			->willReturnCallback(function ($calendarId, string $objectUri) use ($prefix, &$indexedUris): void {
				if (!str_starts_with($objectUri, $prefix)) {
					return;
				}
				if ($objectUri === $prefix . '-broken.ics') {
					throw new \InvalidArgumentException('Calendarobject does not exists: ' . $objectUri);
				}
				$indexedUris[] = $objectUri;
			});
		$this->logger->expects($this->once())
			->method('error');
		$this->jobList->expects($this->never())
			->method('add');

		$this->job->run([
			'offset' => $brokenId - 1,
			'stopAt' => $healthyId,
		]);

		$this->assertSame([$prefix . '-healthy.ics'], $indexedUris);
	}
}
