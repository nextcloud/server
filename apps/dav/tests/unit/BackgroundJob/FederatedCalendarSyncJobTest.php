<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\BackgroundJob;

use OCA\DAV\BackgroundJob\FederatedCalendarSyncJob;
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

class FederatedCalendarSyncJobTest extends TestCase {
	private FederatedCalendarSyncService&MockObject $syncService;
	private FederatedCalendarMapper&MockObject $mapper;
	private LoggerInterface&MockObject $logger;
	private FederatedCalendarSyncJob $job;

	protected function setUp(): void {
		parent::setUp();

		$this->syncService = $this->createMock(FederatedCalendarSyncService::class);
		$this->mapper = $this->createMock(FederatedCalendarMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$config = $this->createMock(CalendarFederationConfig::class);
		$config->method('isFederationEnabled')
			->willReturn(true);

		$this->job = new FederatedCalendarSyncJob(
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
	public function testRunHandsCalendarToPeriodicJobAfterFailure(\Exception $failure): void {
		$calendar = $this->createCalendar(1);
		$this->mapper->method('find')
			->with(1)
			->willReturn($calendar);
		$this->syncService->method('syncOne')
			->willThrowException($failure);
		$this->logger->expects(self::once())
			->method('error');
		$this->mapper->expects(self::once())
			->method('update')
			->with($calendar);

		self::invokePrivate($this->job, 'run', [[FederatedCalendarSyncJob::ARGUMENT_ID => 1]]);

		$this->assertSame(1, $calendar->getLastSync());
	}
}
