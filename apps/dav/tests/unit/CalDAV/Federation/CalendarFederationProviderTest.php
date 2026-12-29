<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Federation;

use OC\BackgroundJob\JobList;
use OCA\DAV\BackgroundJob\FederatedCalendarSyncJob;
use OCA\DAV\CalDAV\Federation\CalendarFederationConfig;
use OCA\DAV\CalDAV\Federation\CalendarFederationProvider;
use OCA\DAV\CalDAV\Federation\FederatedCalendarEntity;
use OCA\DAV\CalDAV\Federation\FederatedCalendarInvitationService;
use OCA\DAV\CalDAV\Federation\FederatedCalendarMapper;
use OCP\BackgroundJob\IJobList;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\Exceptions\IncomingRequestException;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Security\Signature\ISignatureManager;
use OCP\Share\Exceptions\ShareNotFound;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class CalendarFederationProviderTest extends TestCase {
	private CalendarFederationProvider $calendarFederationProvider;

	private LoggerInterface&MockObject $logger;
	private FederatedCalendarMapper&MockObject $federatedCalendarMapper;
	private CalendarFederationConfig&MockObject $calendarFederationConfig;
	private IJobList&MockObject $jobList;
	private ICloudIdManager&MockObject $cloudIdManager;
	private FederatedCalendarInvitationService&MockObject $invitationService;
	private IOCMDiscoveryService&MockObject $ocmDiscoveryService;
	private ISignatureManager&MockObject $signatureManager;

	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->federatedCalendarMapper = $this->createMock(FederatedCalendarMapper::class);
		$this->calendarFederationConfig = $this->createMock(CalendarFederationConfig::class);
		$this->jobList = $this->createMock(JobList::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->invitationService = $this->createMock(FederatedCalendarInvitationService::class);
		$this->ocmDiscoveryService = $this->createMock(IOCMDiscoveryService::class);
		$this->signatureManager = $this->createMock(ISignatureManager::class);

		$this->calendarFederationProvider = new CalendarFederationProvider(
			$this->logger,
			$this->federatedCalendarMapper,
			$this->calendarFederationConfig,
			$this->jobList,
			$this->cloudIdManager,
			$this->invitationService,
			$this->ocmDiscoveryService,
			$this->signatureManager,
		);
	}

	public function testGetShareType(): void {
		$this->assertEquals('calendar', $this->calendarFederationProvider->getShareType());
	}

	public function testGetSupportedShareTypes(): void {
		$this->assertEqualsCanonicalizing(
			['user'],
			$this->calendarFederationProvider->getSupportedShareTypes(),
		);
	}

	public function testShareReceived(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');
		$share->method('getOwnerDisplayName')
			->willReturn('User 1');
		// The sharer is always taken from the owner
		$share->method('getSharedBy')
			->willReturn('user2@other.remote');
		$share->method('getSharedByDisplayName')
			->willReturn('User 2');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::exactly(2))
			->method('findByUri')
			->with(
				'principals/users/sharee1',
				'ae4b8ab904076fff2b955ea21b1a0d92',
			)
			->willReturn(null);

		$this->federatedCalendarMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(function (FederatedCalendarEntity $calendar) {
				$this->assertEquals('principals/users/sharee1', $calendar->getPrincipaluri());
				$this->assertEquals('ae4b8ab904076fff2b955ea21b1a0d92', $calendar->getUri());
				$this->assertEquals('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1', $calendar->getRemoteUrl());
				$this->assertEquals('Calendar 1', $calendar->getDisplayName());
				$this->assertEquals('#ff0000', $calendar->getColor());
				$this->assertEquals('token', $calendar->getToken());
				$this->assertEquals('user1@nextcloud.remote', $calendar->getSharedBy());
				$this->assertEquals('User 1', $calendar->getSharedByDisplayName());
				$this->assertEquals(1, $calendar->getPermissions());
				$this->assertEquals('VEVENT,VTODO', $calendar->getComponents());
				$this->assertEquals(FederatedCalendarEntity::STATE_PENDING, $calendar->getState());

				$calendar->setId(10);
				return $calendar;
			});

		$this->invitationService->expects(self::once())
			->method('shouldAutoAccept')
			->with(
				'user1@nextcloud.remote',
				'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
			)
			->willReturn(false);
		$this->invitationService->expects(self::once())
			->method('notifyAboutNewShare')
			->with(self::callback(
				static fn (FederatedCalendarEntity $calendar) => $calendar->getId() === 10,
			));
		$this->invitationService->expects(self::never())
			->method('accept');
		$this->jobList->expects(self::never())
			->method('add');

		$this->assertEquals(10, $this->calendarFederationProvider->shareReceived($share));
	}

	public function testShareReceivedWithAutoAccept(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');
		$share->method('getOwnerDisplayName')
			->willReturn('User 1');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::exactly(2))
			->method('findByUri')
			->willReturn(null);

		$this->federatedCalendarMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(function (FederatedCalendarEntity $calendar) {
				$this->assertEquals(FederatedCalendarEntity::STATE_PENDING, $calendar->getState());
				$calendar->setId(10);
				return $calendar;
			});

		$this->invitationService->expects(self::once())
			->method('shouldAutoAccept')
			->with(
				'user1@nextcloud.remote',
				'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
			)
			->willReturn(true);
		$this->invitationService->expects(self::once())
			->method('accept')
			->with(self::callback(
				static fn (FederatedCalendarEntity $calendar) => $calendar->getId() === 10,
			));
		$this->invitationService->expects(self::never())
			->method('notifyAboutNewShare');
		$this->jobList->expects(self::never())
			->method('add');

		$this->assertEquals(10, $this->calendarFederationProvider->shareReceived($share));
	}

	public static function provideConcurrentShareData(): array {
		return [
			// The other request is a copy of the same share
			'same token' => ['token', false],
			// The other request is for a different share
			'other token' => ['other-token', true],
		];
	}

	#[DataProvider(methodName: 'provideConcurrentShareData')]
	public function testShareReceivedWithConcurrentRequest(string $otherToken, bool $isRejected): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedBy')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedByDisplayName')
			->willReturn('User 1');

		$this->calendarFederationConfig->method('isFederationEnabled')
			->willReturn(true);
		$this->calendarFederationConfig->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$otherCalendar = new FederatedCalendarEntity();
		$otherCalendar->setId(9);
		$otherCalendar->setPrincipaluri('principals/users/sharee1');
		$otherCalendar->setUri('ae4b8ab904076fff2b955ea21b1a0d92');
		$otherCalendar->setRemoteUrl('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1');
		$otherCalendar->setToken($otherToken);
		$otherCalendar->setState(FederatedCalendarEntity::STATE_PENDING);

		// Inserted by the other request after the first lookup
		$this->federatedCalendarMapper->expects(self::exactly(2))
			->method('findByUri')
			->with('principals/users/sharee1', 'ae4b8ab904076fff2b955ea21b1a0d92')
			->willReturnOnConsecutiveCalls(null, $otherCalendar);
		$this->federatedCalendarMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(static function (FederatedCalendarEntity $calendar) {
				$calendar->setId(10);
				return $calendar;
			});
		$this->federatedCalendarMapper->expects(self::once())
			->method('deleteById')
			->with(10);
		$this->federatedCalendarMapper->expects($isRejected ? self::never() : self::once())
			->method('update')
			->with($otherCalendar);
		$this->invitationService->expects(self::never())
			->method('notifyAboutNewShare');

		if ($isRejected) {
			$this->expectException(ProviderCouldNotAddShareException::class);
			$this->expectExceptionCode(403);
		}
		$this->assertEquals(9, $this->calendarFederationProvider->shareReceived($share));
	}

	public function testShareReceivedWithExistingCalendar(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('new-token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedBy')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedByDisplayName')
			->willReturn('User 1');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$existingCalendar = new FederatedCalendarEntity();
		$existingCalendar->setId(10);
		$existingCalendar->setPrincipaluri('principals/users/sharee1');
		$existingCalendar->setUri('ae4b8ab904076fff2b955ea21b1a0d92');
		$existingCalendar->setRemoteUrl('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1');
		$existingCalendar->setToken('old-token');
		$existingCalendar->setPermissions(1);
		$existingCalendar->setComponents('VEVENT');
		$existingCalendar->setState(FederatedCalendarEntity::STATE_ACCEPTED);

		$this->federatedCalendarMapper->expects(self::once())
			->method('findByUri')
			->with(
				'principals/users/sharee1',
				'ae4b8ab904076fff2b955ea21b1a0d92',
			)
			->willReturn($existingCalendar);

		$signedRequest = $this->createMock(IIncomingSignedRequest::class);
		$signedRequest->method('getOrigin')
			->willReturn('nextcloud.remote');
		$this->ocmDiscoveryService->expects(self::once())
			->method('getIncomingSignedRequest')
			->with('user1@nextcloud.remote')
			->willReturn($signedRequest);
		$this->signatureManager->expects(self::once())
			->method('extractIdentityFromUri')
			->with('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1')
			->willReturn('nextcloud.remote');

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');

		$this->federatedCalendarMapper->expects(self::once())
			->method('update')
			->willReturnCallback(function (FederatedCalendarEntity $calendar) {
				$this->assertEquals('new-token', $calendar->getToken());
				$this->assertEquals(1, $calendar->getPermissions());
				$this->assertEquals('VEVENT,VTODO', $calendar->getComponents());
				$this->assertEquals(FederatedCalendarEntity::STATE_ACCEPTED, $calendar->getState());
				// Accepted calendars are owned by the sharee, the sharer's
				// metadata must not overwrite them
				$this->assertEquals('', $calendar->getDisplayName());
				return $calendar;
			});

		$this->invitationService->expects(self::never())
			->method('shouldAutoAccept');
		$this->invitationService->expects(self::never())
			->method('accept');
		$this->invitationService->expects(self::never())
			->method('notifyAboutNewShare');
		$this->jobList->expects(self::once())
			->method('add')
			->with(FederatedCalendarSyncJob::class, ['id' => 10]);

		$this->assertEquals(10, $this->calendarFederationProvider->shareReceived($share));
	}

	public function testShareReceivedWithExistingPendingCalendar(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');
		$share->method('getOwnerDisplayName')
			->willReturn('User 1');
		// The sharer is always taken from the owner
		$share->method('getSharedBy')
			->willReturn('user2@other.remote');
		$share->method('getSharedByDisplayName')
			->willReturn('User 2');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$existingCalendar = new FederatedCalendarEntity();
		$existingCalendar->setId(10);
		$existingCalendar->setPrincipaluri('principals/users/sharee1');
		$existingCalendar->setUri('ae4b8ab904076fff2b955ea21b1a0d92');
		$existingCalendar->setRemoteUrl('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1');
		$existingCalendar->setToken('token');
		$existingCalendar->setState(FederatedCalendarEntity::STATE_PENDING);

		$this->federatedCalendarMapper->expects(self::once())
			->method('findByUri')
			->willReturn($existingCalendar);
		$this->ocmDiscoveryService->expects(self::never())
			->method('getIncomingSignedRequest');
		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->federatedCalendarMapper->expects(self::once())
			->method('update')
			->willReturnCallback(function (FederatedCalendarEntity $calendar) {
				$this->assertEquals('token', $calendar->getToken());
				$this->assertEquals(FederatedCalendarEntity::STATE_PENDING, $calendar->getState());
				// A pending invitation keeps showing the sharer's metadata
				$this->assertEquals('Calendar 1', $calendar->getDisplayName());
				$this->assertEquals('#ff0000', $calendar->getColor());
				$this->assertEquals('User 1', $calendar->getSharedByDisplayName());
				return $calendar;
			});

		$this->invitationService->expects(self::once())
			->method('shouldAutoAccept')
			->with(
				'user1@nextcloud.remote',
				'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
			)
			->willReturn(false);
		$this->invitationService->expects(self::never())
			->method('accept');
		// The original invitation notification is still open, do not notify twice
		$this->invitationService->expects(self::never())
			->method('notifyAboutNewShare');
		$this->jobList->expects(self::never())
			->method('add');

		$this->assertEquals(10, $this->calendarFederationProvider->shareReceived($share));
	}

	public static function provideUnrelatedSenderData(): array {
		return [
			'unsigned, accepted' => [null, FederatedCalendarEntity::STATE_ACCEPTED],
			'unsigned, pending' => [null, FederatedCalendarEntity::STATE_PENDING],
			'signed by another server, accepted' => ['other.remote', FederatedCalendarEntity::STATE_ACCEPTED],
			'signed by another server, pending' => ['other.remote', FederatedCalendarEntity::STATE_PENDING],
		];
	}

	#[DataProvider('provideUnrelatedSenderData')]
	public function testShareReceivedWithExistingCalendarFromUnrelatedSender(?string $signedOrigin, int $state): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 2,
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('new-token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedBy')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedByDisplayName')
			->willReturn('User 1');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$existingCalendar = new FederatedCalendarEntity();
		$existingCalendar->setId(10);
		$existingCalendar->setPrincipaluri('principals/users/sharee1');
		$existingCalendar->setUri('ae4b8ab904076fff2b955ea21b1a0d92');
		$existingCalendar->setRemoteUrl('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1');
		$existingCalendar->setToken('old-token');
		$existingCalendar->setSharedBy('user1@nextcloud.remote');
		$existingCalendar->setPermissions(1);
		$existingCalendar->setState($state);

		$this->federatedCalendarMapper->expects(self::once())
			->method('findByUri')
			->willReturn($existingCalendar);

		$signedRequest = null;
		if ($signedOrigin !== null) {
			$signedRequest = $this->createMock(IIncomingSignedRequest::class);
			$signedRequest->method('getOrigin')
				->willReturn($signedOrigin);
		}
		$this->ocmDiscoveryService->expects(self::once())
			->method('getIncomingSignedRequest')
			->willReturn($signedRequest);
		$this->signatureManager->method('extractIdentityFromUri')
			->willReturn('nextcloud.remote');

		$this->assertExistingCalendarIsNotTouched();

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('Calendar is already shared with the sharee');
		$this->expectExceptionCode(403);
		$this->calendarFederationProvider->shareReceived($share);
	}

	public function testShareReceivedWithExistingCalendarAndInvalidSignature(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 2,
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('new-token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$existingCalendar = new FederatedCalendarEntity();
		$existingCalendar->setId(10);
		$existingCalendar->setRemoteUrl('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1');
		$existingCalendar->setToken('old-token');
		$existingCalendar->setState(FederatedCalendarEntity::STATE_ACCEPTED);

		$this->federatedCalendarMapper->expects(self::once())
			->method('findByUri')
			->willReturn($existingCalendar);

		$this->ocmDiscoveryService->expects(self::once())
			->method('getIncomingSignedRequest')
			->willThrowException(new IncomingRequestException('Invalid signature'));

		$this->assertExistingCalendarIsNotTouched();

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionCode(403);
		$this->calendarFederationProvider->shareReceived($share);
	}

	private function assertExistingCalendarIsNotTouched(): void {
		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->federatedCalendarMapper->expects(self::never())
			->method('update');
		$this->invitationService->expects(self::never())
			->method('shouldAutoAccept');
		$this->invitationService->expects(self::never())
			->method('accept');
		$this->invitationService->expects(self::never())
			->method('notifyAboutNewShare');
		$this->jobList->expects(self::never())
			->method('add');
	}

	public function testShareReceivedWithInvalidProtocolVersion(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'unknown',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]);

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('Invalid or unsupported protocol payload');
		$this->expectExceptionCode(400);
		$this->assertEquals(10, $this->calendarFederationProvider->shareReceived($share));
	}

	public function testShareReceivedWithoutProtocolVersion(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]);

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('Invalid or unsupported protocol payload');
		$this->expectExceptionCode(400);
		$this->assertEquals(10, $this->calendarFederationProvider->shareReceived($share));
	}

	public function testShareReceivedWithDisabledConfig(): void {
		$share = $this->createMock(ICloudFederationShare::class);

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(false);

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('Server does not support calendar federation');
		$this->expectExceptionCode(503);
		$this->calendarFederationProvider->shareReceived($share);
	}

	public function testShareReceivedWithIncomingServer2serverShareDisabled(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(false);

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('Instance does not support receiving federated calendar shares');
		$this->expectExceptionCode(503);
		$this->calendarFederationProvider->shareReceived($share);
	}

	public function testShareReceivedWithUnsupportedShareType(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('foobar');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('Support for sharing with non-users not implemented yet');
		$this->expectExceptionCode(501);
		$this->calendarFederationProvider->shareReceived($share);
	}

	public static function provideIncompleteProtocolData(): array {
		return [
			[[
				'version' => 'v1',
				'url' => '',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]],
			[[
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => '',
				'color' => '#ff0000',
				'access' => 3,
				'components' => 'VEVENT,VTODO',
			]],
		];
	}

	#[DataProvider(methodName: 'provideIncompleteProtocolData')]
	public function testShareReceivedWithIncompleteProtocolData(array $protocol): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn($protocol);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('token');
		$share->method('getSharedBy')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedByDisplayName')
			->willReturn('User 1');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('Incomplete protocol data');
		$this->expectExceptionCode(400);
		$this->calendarFederationProvider->shareReceived($share);
	}

	public function testShareReceivedWithReadWriteAccess(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 2, // Backend::ACCESS_READ_WRITE
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('token');
		$share->method('getOwner')
			->willReturn('user1@nextcloud.remote');
		$share->method('getOwnerDisplayName')
			->willReturn('User 1');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::exactly(2))
			->method('findByUri')
			->with(
				'principals/users/sharee1',
				'ae4b8ab904076fff2b955ea21b1a0d92',
			)
			->willReturn(null);

		$this->federatedCalendarMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(function (FederatedCalendarEntity $calendar) {
				$this->assertEquals('principals/users/sharee1', $calendar->getPrincipaluri());
				$this->assertEquals('ae4b8ab904076fff2b955ea21b1a0d92', $calendar->getUri());
				$this->assertEquals('https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1', $calendar->getRemoteUrl());
				$this->assertEquals('Calendar 1', $calendar->getDisplayName());
				$this->assertEquals('#ff0000', $calendar->getColor());
				$this->assertEquals('token', $calendar->getToken());
				$this->assertEquals('user1@nextcloud.remote', $calendar->getSharedBy());
				$this->assertEquals('User 1', $calendar->getSharedByDisplayName());
				$this->assertEquals(15, $calendar->getPermissions()); // READ | CREATE | UPDATE | DELETE
				$this->assertEquals('VEVENT,VTODO', $calendar->getComponents());

				$calendar->setId(10);
				return $calendar;
			});

		$this->invitationService->expects(self::once())
			->method('shouldAutoAccept')
			->willReturn(false);
		$this->invitationService->expects(self::once())
			->method('notifyAboutNewShare');
		$this->jobList->expects(self::never())
			->method('add');

		$this->assertEquals(10, $this->calendarFederationProvider->shareReceived($share));
	}

	public function testShareReceivedWithUnsupportedAccess(): void {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getShareType')
			->willReturn('user');
		$share->method('getProtocol')
			->willReturn([
				'version' => 'v1',
				'url' => 'https://nextcloud.remote/remote.php/dav/remote-calendars/abcdef123/cal1_shared_by_user1',
				'displayName' => 'Calendar 1',
				'color' => '#ff0000',
				'access' => 999, // Invalid access value
				'components' => 'VEVENT,VTODO',
			]);
		$share->method('getShareWith')
			->willReturn('sharee1');
		$share->method('getShareSecret')
			->willReturn('token');
		$share->method('getSharedBy')
			->willReturn('user1@nextcloud.remote');
		$share->method('getSharedByDisplayName')
			->willReturn('User 1');

		$this->calendarFederationConfig->expects(self::once())
			->method('isFederationEnabled')
			->willReturn(true);

		$this->calendarFederationConfig->expects(self::once())
			->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);

		$this->federatedCalendarMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessageMatches('/Unsupported access value: [0-9]+/');
		$this->expectExceptionCode(400);
		$this->calendarFederationProvider->shareReceived($share);
	}

	public function testNotificationReceivedWithUnknownNotification(): void {
		$actual = $this->calendarFederationProvider->notificationReceived('UNKNOWN', 'calendar', [
			'sharedSecret' => 'token',
			'foobar' => 'baz',
		]);
		$this->assertEquals([], $actual);
	}

	public function testNotificationReceivedWithInvalidProviderId(): void {
		$this->expectException(BadRequestException::class);
		$this->calendarFederationProvider->notificationReceived('SYNC_CALENDAR', 'foobar', [
			'sharedSecret' => 'token',
			'shareWith' => 'remote1@nextcloud.remote',
			'calendarUrl' => 'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
		]);
	}

	public function testNotificationReceivedWithSyncCalendarNotification(): void {
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')
			->willReturn('remote1@nextcloud.remote');
		$cloudId->method('getUser')
			->willReturn('remote1');
		$cloudId->method('getRemote')
			->willReturn('nextcloud.remote');

		$this->cloudIdManager->expects(self::once())
			->method('resolveCloudId')
			->with('remote1@nextcloud.remote')
			->willReturn($cloudId);

		$calendar1 = new FederatedCalendarEntity();
		$calendar1->setId(10);
		$calendar2 = new FederatedCalendarEntity();
		$calendar2->setId(11);
		$calendars = [
			$calendar1,
			$calendar2,
		];
		$this->federatedCalendarMapper->expects(self::once())
			->method('findByRemoteUrl')
			->with(
				'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
				'principals/users/remote1',
				'token',
				FederatedCalendarEntity::STATE_ACCEPTED,
			)
			->willReturn($calendars);

		$this->jobList->expects(self::exactly(2))
			->method('add')
			->willReturnMap([
				[FederatedCalendarSyncJob::class, ['id' => 10]],
				[FederatedCalendarSyncJob::class, ['id' => 11]],
			]);

		$actual = $this->calendarFederationProvider->notificationReceived(
			'SYNC_CALENDAR',
			'calendar',
			[
				'sharedSecret' => 'token',
				'shareWith' => 'remote1@nextcloud.remote',
				'calendarUrl' => 'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
			],
		);
		$this->assertEquals([], $actual);
	}

	public static function provideIncompleteSyncCalendarNotificationData(): array {
		return [
			// Missing shareWith
			[[
				'sharedSecret' => 'token',
				'shareWith' => '',
				'calendarUrl' => 'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
			]],
			[[
				'sharedSecret' => 'token',
				'calendarUrl' => 'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
			]],

			// Missing calendarUrl
			[[
				'sharedSecret' => 'token',
				'shareWith' => 'remote1@nextcloud.remote',
				'calendarUrl' => '',
			]],
			[[
				'sharedSecret' => 'token',
				'shareWith' => 'remote1@nextcloud.remote',
			]],
		];
	}

	#[DataProvider(methodName: 'provideIncompleteSyncCalendarNotificationData')]
	public function testNotificationReceivedWithSyncCalendarNotificationAndIncompleteData(
		array $notification,
	): void {
		$this->cloudIdManager->expects(self::never())
			->method('resolveCloudId');
		$this->federatedCalendarMapper->expects(self::never())
			->method('findByRemoteUrl');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(BadRequestException::class);
		$this->calendarFederationProvider->notificationReceived(
			'SYNC_CALENDAR',
			'calendar',
			$notification,
		);
	}

	public function testNotificationReceivedWithSyncCalendarNotificationAndInvalidCloudId(): void {
		$this->cloudIdManager->expects(self::once())
			->method('resolveCloudId')
			->with('invalid-cloud-id')
			->willThrowException(new \InvalidArgumentException());

		$this->federatedCalendarMapper->expects(self::never())
			->method('findByRemoteUrl');
		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ShareNotFound::class);
		$this->expectExceptionMessage('Invalid sharee cloud id');
		$this->calendarFederationProvider->notificationReceived(
			'SYNC_CALENDAR',
			'calendar',
			[
				'sharedSecret' => 'token',
				'shareWith' => 'invalid-cloud-id',
				'calendarUrl' => 'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
			],
		);
	}

	public function testNotificationReceivedWithSyncCalendarNotificationAndNoCalendars(): void {
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')
			->willReturn('remote1@nextcloud.remote');
		$cloudId->method('getUser')
			->willReturn('remote1');
		$cloudId->method('getRemote')
			->willReturn('nextcloud.remote');

		$this->cloudIdManager->expects(self::once())
			->method('resolveCloudId')
			->with('remote1@nextcloud.remote')
			->willReturn($cloudId);

		$this->federatedCalendarMapper->expects(self::once())
			->method('findByRemoteUrl')
			->with(
				'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
				'principals/users/remote1',
				'token',
				FederatedCalendarEntity::STATE_ACCEPTED,
			)
			->willReturn([]);

		$this->jobList->expects(self::never())
			->method('add');

		$this->expectException(ShareNotFound::class);
		$this->expectExceptionMessage('Calendar is not shared with the sharee');
		$this->calendarFederationProvider->notificationReceived(
			'SYNC_CALENDAR',
			'calendar',
			[
				'sharedSecret' => 'token',
				'shareWith' => 'remote1@nextcloud.remote',
				'calendarUrl' => 'https://nextcloud.host/remote.php/dav/remote-calendars/cmVtb3RlMUBuZXh0Y2xvdWQucmVtb3Rl/cal1_shared_by_host1',
			],
		);
	}

}
