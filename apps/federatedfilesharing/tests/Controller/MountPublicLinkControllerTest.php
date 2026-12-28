<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\FederatedFileSharing\Tests\Controller;

use OC\Federation\CloudIdManager;
use OC\Share20\Share;
use OCA\FederatedFileSharing\AddressHandler;
use OCA\FederatedFileSharing\Controller\MountPublicLinkController;
use OCA\FederatedFileSharing\FederatedShareProvider;
use OCP\AppFramework\Http;
use OCP\Contacts\IManager as IContactsManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudIdManager;
use OCP\Files\IRootFolder;
use OCP\HintException;
use OCP\Http\Client\IClientService;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\Events\ShareLinkAccessFailedEvent;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class MountPublicLinkControllerTest extends \Test\TestCase {
	protected IContactsManager&MockObject $contactsManager;
	private IRequest&MockObject $request;
	private FederatedShareProvider&MockObject $federatedShareProvider;
	private IManager&MockObject $shareManager;
	private AddressHandler&MockObject $addressHandler;
	private IRootFolder&MockObject $rootFolder;
	private IUserManager&MockObject $userManager;
	private ISession&MockObject $session;
	private IL10N&MockObject $l10n;
	private IUserSession&MockObject $userSession;
	private IClientService&MockObject $clientService;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IShare $share;
	private ICloudIdManager $cloudIdManager;
	private MountPublicLinkController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->federatedShareProvider = $this->createMock(FederatedShareProvider::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->addressHandler = $this->createMock(AddressHandler::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->share = new Share($this->rootFolder, $this->userManager);
		$this->share->setId('42');
		$this->session = $this->createMock(ISession::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->contactsManager = $this->createMock(IContactsManager::class);
		$this->cloudIdManager = new CloudIdManager(
			$this->createMock(ICacheFactory::class),
			$this->createMock(IEventDispatcher::class),
			$this->contactsManager,
			$this->createMock(IURLGenerator::class),
			$this->userManager,
		);

		$this->controller = new MountPublicLinkController(
			'federatedfilesharing', $this->request,
			$this->federatedShareProvider,
			$this->shareManager,
			$this->addressHandler,
			$this->session,
			$this->l10n,
			$this->userSession,
			$this->clientService,
			$this->cloudIdManager,
			$this->createMock(LoggerInterface::class),
			$this->eventDispatcher,
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestCreateFederatedShare')]
	public function testCreateFederatedShare(
		string $shareWith,
		bool $outgoingSharesAllowed,
		bool $validShareWith,
		string $token,
		bool $validToken,
		bool $createSuccessful,
		string $expectedReturnData,
		int $permissions,
	): void {
		$this->federatedShareProvider->expects($this->any())
			->method('isOutgoingServer2serverShareEnabled')
			->willReturn($outgoingSharesAllowed);

		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->with($shareWith)
			->willReturnCallback(
				function ($shareWith) use ($validShareWith, $expectedReturnData) {
					if ($validShareWith) {
						return ['user', 'server'];
					}
					throw new HintException($expectedReturnData, $expectedReturnData);
				}
			);

		$share = $this->share;
		$share->setPermissions($permissions);

		$this->shareManager->expects($this->any())->method('getShareByToken')
			->with($token)
			->willReturnCallback(
				function ($token) use ($validToken, $share, $expectedReturnData) {
					if ($validToken) {
						return $share;
					}
					throw new HintException($expectedReturnData, $expectedReturnData);
				}
			);

		$this->federatedShareProvider->expects($this->any())->method('create')
			->with($share)
			->willReturnCallback(
				function (IShare $share) use ($createSuccessful, $shareWith, $expectedReturnData) {
					$this->assertEquals($shareWith, $share->getSharedWith());
					if ($createSuccessful) {
						return $share;
					}
					throw new HintException($expectedReturnData, $expectedReturnData);
				}
			);

		$result = $this->controller->createFederatedShare($shareWith, $token);

		$errorCase = !$validShareWith || !$validToken || !$createSuccessful || !$outgoingSharesAllowed;

		if ($errorCase) {
			$this->assertSame(Http::STATUS_BAD_REQUEST, $result->getStatus());
			$this->assertTrue(isset($result->getData()['message']));
			$this->assertSame($expectedReturnData, $result->getData()['message']);
		} else {
			$this->assertSame(Http::STATUS_OK, $result->getStatus());
			$this->assertTrue(isset($result->getData()['remoteUrl']));
			$this->assertSame($expectedReturnData, $result->getData()['remoteUrl']);
		}
	}

	public function testCreateFederatedShareUnknownToken(): void {
		$this->federatedShareProvider->method('isOutgoingServer2serverShareEnabled')->willReturn(true);
		$this->addressHandler->method('splitUserRemote')->willReturn(['user', 'server']);
		$this->shareManager->method('getShareByToken')
			->with('token')
			->willThrowException(new ShareNotFound());
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with(new ShareLinkAccessFailedEvent('token', null, ShareLinkAccessFailedEvent::REASON_NOT_FOUND));

		$result = $this->controller->createFederatedShare('user@server', 'token');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $result->getStatus());
	}

	public function testCreateFederatedShareWrongPassword(): void {
		$this->federatedShareProvider->method('isOutgoingServer2serverShareEnabled')->willReturn(true);
		$this->addressHandler->method('splitUserRemote')->willReturn(['user', 'server']);
		$this->share->setPassword('passwordHash');
		$this->shareManager->method('getShareByToken')
			->with('token')
			->willReturn($this->share);
		$this->shareManager->method('checkPassword')
			->with($this->share, 'wrong')
			->willReturn(false);
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with(new ShareLinkAccessFailedEvent('token', $this->share, ShareLinkAccessFailedEvent::REASON_WRONG_PASSWORD));
		$this->federatedShareProvider->expects($this->never())->method('create');

		$result = $this->controller->createFederatedShare('user@server', 'token', 'wrong');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $result->getStatus());
	}

	public static function dataTestCreateFederatedShare(): array {
		return [
			//shareWith, outgoingSharesAllowed, validShareWith, token, validToken, createSuccessful, expectedReturnData
			['user@server', true, true, 'token', true, true, 'server', 31],
			['user@server', true, true, 'token', false, false, 'server', 4],
			['user@server', true, false, 'token', true, true, 'invalid federated cloud id', 31],
			['user@server', true, false, 'token', false, true, 'invalid federated cloud id', 31],
			['user@server', true, false, 'token', false, false, 'invalid federated cloud id', 31],
			['user@server', true, false, 'token', true, false, 'invalid federated cloud id', 31],
			['user@server', true, true, 'token', false, true, 'invalid token', 31],
			['user@server', true, true, 'token', false, false, 'invalid token', 31],
			['user@server', true, true, 'token', true, false, 'can not create share', 31],
			['user@server', false, true, 'token', true, true, 'This server doesn\'t support outgoing federated shares', 31],
		];
	}

	public static function dataCreateFederatedSharePasswordProtected(): array {
		return [
			'session for current password' => ['{"token":"password-hash"}', '', false, true],
			'session for changed password' => ['{"token":"old-password-hash"}', '', false, false],
			'session for other share' => ['{"other-token":"password-hash"}', '', false, false],
			'no session, valid password' => [null, 'password', true, true],
			'no session, invalid password' => [null, 'wrong', false, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataCreateFederatedSharePasswordProtected')]
	public function testCreateFederatedSharePasswordProtected(?string $sessionTokens, string $password, bool $passwordValid, bool $expectSuccess): void {
		$this->federatedShareProvider->method('isOutgoingServer2serverShareEnabled')->willReturn(true);
		$this->addressHandler->method('splitUserRemote')->willReturn(['user', 'server']);

		$this->share->setToken('token');
		$this->share->setPassword('password-hash');
		$this->share->setPermissions(31);
		$this->shareManager->method('getShareByToken')->with('token')->willReturn($this->share);
		$this->shareManager->method('checkPassword')->with($this->share, $password)->willReturn($passwordValid);
		$this->session->method('get')->with('public_link_authenticated_frontend')->willReturn($sessionTokens);

		$this->federatedShareProvider->expects($expectSuccess ? $this->once() : $this->never())
			->method('create')
			->willReturnArgument(0);

		$result = $this->controller->createFederatedShare('user@server', 'token', $password);

		$this->assertSame($expectSuccess ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST, $result->getStatus());
	}
}
