<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Federation;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Federation\FederatedCalendarEntity;
use OCA\DAV\CalDAV\Federation\FederatedCalendarMapper;
use OCA\DAV\CalDAV\Federation\FederatedCalendarSyncService;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\BadRequest;
use Test\TestCase;

class FederatedCalendarSyncServiceTest extends TestCase {
	private FederatedCalendarSyncService $federatedCalendarSyncService;

	private FederatedCalendarMapper&MockObject $federatedCalendarMapper;
	private LoggerInterface&MockObject $logger;
	private CalDavBackend&MockObject $backend;
	private ICloudIdManager&MockObject $cloudIdManager;
	private IClientService&MockObject $clientService;
	private IConfig&MockObject $config;

	protected function setUp(): void {
		parent::setUp();

		$this->federatedCalendarMapper = $this->createMock(FederatedCalendarMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->backend = $this->createMock(CalDavBackend::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->config = $this->createMock(IConfig::class);

		$this->federatedCalendarSyncService = new FederatedCalendarSyncService(
			$this->clientService,
			$this->config,
			$this->federatedCalendarMapper,
			$this->logger,
			$this->backend,
			$this->cloudIdManager,
		);
	}

	public function testSyncOne(): void {
		$calendar = new FederatedCalendarEntity();
		$calendar->setId(1);
		$calendar->setPrincipaluri('principals/users/user1');
		$calendar->setRemoteUrl('https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2');
		$calendar->setSyncToken(100);
		$calendar->setToken('token');

		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')
			->willReturn('user1@nextcloud.testing');
		$this->cloudIdManager->expects(self::once())
			->method('getCloudId')
			->with('user1')
			->willReturn($cloudId);

		// Mock HTTP client for sync report
		$client = $this->createMock(IClient::class);
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')
			->willReturn('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"><d:sync-token>http://sabre.io/ns/sync/101</d:sync-token></d:multistatus>');

		$client->expects(self::once())
			->method('request')
			->with('REPORT', 'https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2', self::anything())
			->willReturn($response);

		$this->clientService->method('newClient')
			->willReturn($client);

		$this->config->method('getSystemValueInt')
			->willReturn(30);
		$this->config->method('getSystemValue')
			->willReturn(false);

		$this->federatedCalendarMapper->expects(self::once())
			->method('updateSyncTokenAndTime')
			->with(1, 101);
		$this->federatedCalendarMapper->expects(self::never())
			->method('updateSyncTime');

		$this->assertEquals(0, $this->federatedCalendarSyncService->syncOne($calendar));
	}

	public function testSyncOneUnchanged(): void {
		$calendar = new FederatedCalendarEntity();
		$calendar->setId(1);
		$calendar->setPrincipaluri('principals/users/user1');
		$calendar->setRemoteUrl('https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2');
		$calendar->setSyncToken(100);
		$calendar->setToken('token');

		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')
			->willReturn('user1@nextcloud.testing');
		$this->cloudIdManager->expects(self::once())
			->method('getCloudId')
			->with('user1')
			->willReturn($cloudId);

		// Mock HTTP client for sync report
		$client = $this->createMock(IClient::class);
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')
			->willReturn('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"><d:sync-token>http://sabre.io/ns/sync/100</d:sync-token></d:multistatus>');

		$client->expects(self::once())
			->method('request')
			->with('REPORT', 'https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2', self::anything())
			->willReturn($response);

		$this->clientService->method('newClient')
			->willReturn($client);

		$this->config->method('getSystemValueInt')
			->willReturn(30);
		$this->config->method('getSystemValue')
			->willReturn(false);

		$this->federatedCalendarMapper->expects(self::never())
			->method('updateSyncTokenAndTime');
		$this->federatedCalendarMapper->expects(self::once())
			->method('updateSyncTime')
			->with(1);

		$this->assertEquals(0, $this->federatedCalendarSyncService->syncOne($calendar));
	}

	public static function provideExistingObjectData(): array {
		return [
			'new object' => [null, 1, 0],
			'existing object' => [['id' => 10], 0, 1],
		];
	}

	#[DataProvider(methodName: 'provideExistingObjectData')]
	public function testSyncOneWithChangedObject(?array $existingObject, int $createCalls, int $updateCalls): void {
		$calendar = new FederatedCalendarEntity();
		$calendar->setId(1);
		$calendar->setPrincipaluri('principals/users/user1');
		$calendar->setRemoteUrl('https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2');
		$calendar->setSyncToken(100);
		$calendar->setToken('token');

		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')
			->willReturn('user1@nextcloud.testing');
		$this->cloudIdManager->expects(self::once())
			->method('getCloudId')
			->with('user1')
			->willReturn($cloudId);

		$client = $this->createMock(IClient::class);
		$reportResponse = $this->createMock(IResponse::class);
		$reportResponse->method('getBody')
			->willReturn('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"><d:response><d:href>/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2/event1.ics</d:href><d:propstat><d:prop><d:getetag>"abc"</d:getetag></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response><d:sync-token>http://sabre.io/ns/sync/101</d:sync-token></d:multistatus>');
		$client->expects(self::once())
			->method('request')
			->with('REPORT', 'https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2', self::anything())
			->willReturn($reportResponse);

		$calendarData = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n";
		$getResponse = $this->createMock(IResponse::class);
		$getResponse->method('getBody')
			->willReturn($calendarData);
		$client->expects(self::once())
			->method('get')
			->with('https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2/event1.ics', self::anything())
			->willReturn($getResponse);

		$this->clientService->method('newClient')
			->willReturn($client);

		$this->config->method('getSystemValueInt')
			->willReturn(30);
		$this->config->method('getSystemValue')
			->willReturn(false);

		$this->backend->expects(self::once())
			->method('getCalendarObject')
			->with(1, 'event1.ics', CalDavBackend::CALENDAR_TYPE_FEDERATED)
			->willReturn($existingObject);
		$this->backend->expects(self::exactly($createCalls))
			->method('createCalendarObject')
			->with(1, 'event1.ics', $calendarData, CalDavBackend::CALENDAR_TYPE_FEDERATED);
		$this->backend->expects(self::exactly($updateCalls))
			->method('updateCalendarObject')
			->with(1, 'event1.ics', $calendarData, CalDavBackend::CALENDAR_TYPE_FEDERATED);

		$this->federatedCalendarMapper->expects(self::once())
			->method('updateSyncTokenAndTime')
			->with(1, 101);

		$this->assertEquals(1, $this->federatedCalendarSyncService->syncOne($calendar));
	}

	public static function provideUnexpectedSyncTokenData(): array {
		return [
			['http://sabre.io/ns/sync/'],
			['http://sabre.io/ns/sync/foobar'],
			['http://sabre.io/ns/sync/23abc'],
			['http://nextcloud.com/ns/sync/33'],
		];
	}

	#[DataProvider(methodName: 'provideUnexpectedSyncTokenData')]
	public function testSyncOneWithUnexpectedSyncTokenFormat(string $syncToken): void {
		$calendar = new FederatedCalendarEntity();
		$calendar->setId(1);
		$calendar->setPrincipaluri('principals/users/user1');
		$calendar->setRemoteUrl('https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2');
		$calendar->setSyncToken(100);
		$calendar->setToken('token');

		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')
			->willReturn('user1@nextcloud.testing');
		$this->cloudIdManager->expects(self::once())
			->method('getCloudId')
			->with('user1')
			->willReturn($cloudId);

		// Mock HTTP client for sync report with unexpected token format
		$client = $this->createMock(IClient::class);
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')
			->willReturn('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"><d:sync-token>' . $syncToken . '</d:sync-token></d:multistatus>');

		$client->expects(self::once())
			->method('request')
			->with('REPORT', 'https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2', self::anything())
			->willReturn($response);

		$this->clientService->method('newClient')
			->willReturn($client);

		$this->config->method('getSystemValueInt')
			->willReturn(30);
		$this->config->method('getSystemValue')
			->willReturn(false);

		$this->federatedCalendarMapper->expects(self::never())
			->method('updateSyncTokenAndTime');
		$this->federatedCalendarMapper->expects(self::never())
			->method('updateSyncTime');

		$this->assertEquals(0, $this->federatedCalendarSyncService->syncOne($calendar));
	}

	public static function provideSyncedObjectNames(): array {
		return [
			// [name in the response, stored names, expected name]
			'plain name' => ['event.ics', ['event.ics'], 'event.ics'],
			'created by the sharee' => ['with%20space%2B1.ics', ['with space+1.ics'], 'with space+1.ics'],
			'synced by an older version' => ['with%20space.ics', ['with%20space.ics'], 'with%20space.ics'],
			'not stored yet' => ['event%3Ffoo%23bar.ics', [], 'event?foo#bar.ics'],
			'name looks encoded itself' => ['with%2520space.ics', [], 'with%2520space.ics'],
			'encoded slash' => ['foo%2Fevent.ics', [], 'foo%2Fevent.ics'],
		];
	}

	#[DataProvider(methodName: 'provideSyncedObjectNames')]
	public function testSyncedObjectName(string $responseName, array $storedNames, string $expectedName): void {
		$calendar = $this->createWritableCalendar();
		$path = '/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2/' . $responseName;

		$changed = '<d:propstat><d:prop><d:getetag>"abc"</d:getetag></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>';
		$deleted = '<d:status>HTTP/1.1 404 Not Found</d:status>';
		$responses = array_map(function (string $status) use ($path): IResponse {
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')
				->willReturn('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"><d:response><d:href>' . $path . '</d:href>' . $status . '</d:response><d:sync-token>http://sabre.io/ns/sync/101</d:sync-token></d:multistatus>');
			return $response;
		}, [$changed, $deleted]);
		$getResponse = $this->createMock(IResponse::class);
		$getResponse->method('getBody')
			->willReturn('data');
		$client = $this->createMock(IClient::class);
		$client->method('request')
			->willReturnOnConsecutiveCalls(...$responses);
		$client->expects(self::once())
			->method('get')
			->with('https://remote.tld' . $path, self::anything())
			->willReturn($getResponse);
		$this->clientService->method('newClient')
			->willReturn($client);

		$this->backend->method('getCalendarObject')
			->willReturnCallback(static fn (int $id, string $name): ?array => in_array($name, $storedNames, true) ? ['id' => 10] : null);
		$this->backend->expects(self::once())
			->method($storedNames === [] ? 'createCalendarObject' : 'updateCalendarObject')
			->with(1, $expectedName, 'data', CalDavBackend::CALENDAR_TYPE_FEDERATED);
		$this->backend->expects(self::once())
			->method('deleteCalendarObject')
			->with(1, $expectedName, CalDavBackend::CALENDAR_TYPE_FEDERATED, true);

		$this->federatedCalendarSyncService->syncOne($calendar);
		$this->federatedCalendarSyncService->syncOne($calendar);
	}

	public function testSyncOneRemovesCalendarWhenUnauthorized(): void {
		$calendar = $this->createWritableCalendar();
		$client = $this->createMock(IClient::class);
		$client->method('request')
			->willThrowException(new class('Unauthorized', 401) extends \Exception implements ClientExceptionInterface {
			});
		$this->clientService->method('newClient')
			->willReturn($client);

		$this->backend->expects(self::once())
			->method('deleteFederatedCalendar')
			->with(1);

		$this->assertSame(0, $this->federatedCalendarSyncService->syncOne($calendar));
	}

	private function createWritableCalendar(): FederatedCalendarEntity {
		$calendar = new FederatedCalendarEntity();
		$calendar->setId(1);
		$calendar->setPrincipaluri('principals/users/user1');
		$calendar->setRemoteUrl('https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2');
		$calendar->setToken('token');

		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')
			->willReturn('user1@nextcloud.testing');
		$this->cloudIdManager->method('getCloudId')
			->with('user1')
			->willReturn($cloudId);
		$this->config->method('getSystemValue')
			->willReturn(false);

		return $calendar;
	}

	public static function provideObjectNames(): array {
		return [
			['event.ics', 'event.ics'],
			['uid@example.org.ics', 'uid%40example.org.ics'],
			['with space.ics', 'with%20space.ics'],
			["\u{fc}ml\u{e4}ut.ics", '%C3%BCml%C3%A4ut.ics'],
			['100%.ics', '100%25.ics'],
			// Synced objects might be stored percent-encoded
			['with%20space.ics', 'with%20space.ics'],
			// Characters with a meaning in uris
			['20270105T10:00:00-abc.ics', '20270105T10%3A00%3A00-abc.ics'],
			['meeting:1', 'meeting%3A1'],
			['uid:1@example.org.ics', 'uid%3A1%40example.org.ics'],
			['event.ics?foo=bar', 'event.ics%3Ffoo%3Dbar'],
			['event.ics#foo', 'event.ics%23foo'],
		];
	}

	#[DataProvider(methodName: 'provideObjectNames')]
	public function testObjectUrl(string $name, string $expectedSegment): void {
		$calendar = $this->createWritableCalendar();
		$expectedUrl = 'https://remote.tld/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user2/' . $expectedSegment;

		$response = $this->createMock(IResponse::class);
		$response->method('getHeader')
			->with('ETag')
			->willReturn('"etag"');
		$client = $this->createMock(IClient::class);
		$client->expects(self::exactly(2))
			->method('put')
			->with($expectedUrl, self::anything())
			->willReturn($response);
		$client->expects(self::once())
			->method('delete')
			->with($expectedUrl, self::anything());
		$this->clientService->method('newClient')
			->willReturn($client);

		$this->federatedCalendarSyncService->createCalendarObject($calendar, $name, 'data');
		$this->federatedCalendarSyncService->updateCalendarObject($calendar, $name, 'data');
		$this->federatedCalendarSyncService->deleteCalendarObject($calendar, $name);
	}

	public static function provideInvalidObjectNames(): array {
		return [[''], ['.'], ['..'], ['%2e%2E'], ['foo/event.ics'], ['foo%2Fevent.ics']];
	}

	#[DataProvider(methodName: 'provideInvalidObjectNames')]
	public function testInvalidObjectName(string $name): void {
		$calendar = $this->createWritableCalendar();
		$this->clientService->expects(self::never())
			->method('newClient');

		$service = $this->federatedCalendarSyncService;
		foreach ([
			static fn () => $service->createCalendarObject($calendar, $name, 'data'),
			static fn () => $service->updateCalendarObject($calendar, $name, 'data'),
			static fn () => $service->deleteCalendarObject($calendar, $name),
		] as $request) {
			try {
				$request();
				$this->fail('Expected a BadRequest exception');
			} catch (BadRequest $e) {
				$this->assertSame('Invalid calendar object name', $e->getMessage());
			}
		}
	}
}
