<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\BackgroundJob;

use OCA\DAV\BackgroundJob\FederatedCalendarPeriodicSyncJob;
use OCA\DAV\CalDAV\Federation\CalendarFederationConfig;
use OCA\DAV\CalDAV\Federation\FederatedCalendarEntity;
use OCA\DAV\CalDAV\Federation\FederatedCalendarMapper;
use OCA\DAV\CalDAV\Federation\FederatedCalendarSyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Sabre\Xml\ParseException;
use Test\TestCase;

class FederatedCalendarPeriodicSyncJobTest extends TestCase {
	private FederatedCalendarSyncService&MockObject $syncService;
	private FederatedCalendarMapper&MockObject $mapper;
	private LoggerInterface&MockObject $logger;
	private FederatedCalendarPeriodicSyncJob $job;

	protected function setUp(): void {
		parent::setUp();

		$this->syncService = $this->createMock(FederatedCalendarSyncService::class);
		$this->mapper = $this->createMock(FederatedCalendarMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$config = $this->createMock(CalendarFederationConfig::class);
		$config->method('isFederationEnabled')
			->willReturn(true);

		$this->job = new FederatedCalendarPeriodicSyncJob(
			$this->createMock(ITimeFactory::class),
			$this->syncService,
			$this->mapper,
			$config,
			$this->logger,
		);
	}

	private function createCalendar(int $id): FederatedCalendarEntity {
		$calendar = new FederatedCalendarEntity();
		$calendar->setId($id);
		$calendar->setUri("calendar$id");
		$calendar->setState(FederatedCalendarEntity::STATE_ACCEPTED);
		$calendar->setLastSync(1000);
		return $calendar;
	}

	public static function provideSyncFailures(): array {
		return [
			'failed request' => [new class extends \Exception implements ClientExceptionInterface {
			}],
			'malformed response' => [new ParseException()],
		];
	}

	#[DataProvider(methodName: 'provideSyncFailures')]
	public function testRunContinuesWithNextCalendarAfterFailure(\Exception $failure): void {
		$failing = $this->createCalendar(1);
		$working = $this->createCalendar(2);
		$this->mapper->method('findUnsyncedSinceBefore')
			->willReturn([$failing, $working]);

		$synced = [];
		$this->syncService->method('syncOne')
			->willReturnCallback(function (FederatedCalendarEntity $calendar) use ($failing, $failure, &$synced): int {
				if ($calendar === $failing) {
					throw $failure;
				}
				$synced[] = $calendar->getId();
				return 1;
			});
		$this->logger->expects(self::once())
			->method('error');

		self::invokePrivate($this->job, 'run', [null]);

		$this->assertSame([2], $synced);
	}
}
