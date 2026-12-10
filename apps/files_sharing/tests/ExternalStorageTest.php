<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */
namespace OCA\Files_Sharing\Tests;

use OC\Federation\CloudId;
use OC\Files\Mount\Manager as MountManager;
use OC\ForbiddenException;
use OCA\Files_Sharing\External\Manager as ExternalShareManager;
use OCA\Files_Sharing\External\Storage;
use OCP\Files\NotFoundException;
use OCP\Files\StorageInvalidException;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICertificateManager;
use OCP\IUser;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCM\IOCMProvider;
use OCP\Server;

/**
 * Tests for the external Storage class for remote shares.
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ExternalStorageTest extends \Test\TestCase {
	public static function optionsProvider(): array {
		return [
			[
				'http://remoteserver:8080/owncloud',
				'http://remoteserver:8080/owncloud/public.php/webdav/',
			],
			// extra slash
			[
				'http://remoteserver:8080/owncloud/',
				'http://remoteserver:8080/owncloud/public.php/webdav/',
			],
			// extra path
			[
				'http://remoteserver:8080/myservices/owncloud/',
				'http://remoteserver:8080/myservices/owncloud/public.php/webdav/',
			],
			// root path
			[
				'http://remoteserver:8080/',
				'http://remoteserver:8080/public.php/webdav/',
			],
			// without port
			[
				'http://remoteserver/oc.test',
				'http://remoteserver/oc.test/public.php/webdav/',
			],
			// https
			[
				'https://remoteserver/',
				'https://remoteserver/public.php/webdav/',
			],
		];
	}

	private function getTestStorage($uri) {
		$certificateManager = Server::get(ICertificateManager::class);
		$httpClientService = $this->createMock(IClientService::class);
		$manager = $this->createMock(ExternalShareManager::class);
		$client = $this->createMock(IClient::class);
		$response = $this->createMock(IResponse::class);
		$client
			->expects($this->any())
			->method('get')
			->willReturn($response);
		$client
			->expects($this->any())
			->method('post')
			->willReturn($response);
		$httpClientService
			->expects($this->any())
			->method('newClient')
			->willReturn($client);
		$user = $this->createMock(IUser::class);

		return new TestSharingExternalStorage(
			[
				'cloudId' => new CloudId('testOwner@' . $uri, 'testOwner', $uri),
				'remote' => $uri,
				'owner' => 'testOwner',
				'mountpoint' => 'remoteshare',
				'token' => 'abcdef',
				'password' => '',
				'manager' => $manager,
				'certificateManager' => $certificateManager,
				'HttpClientService' => $httpClientService,
				'recipient' => $user,
			]
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'optionsProvider')]
	public function testStorageMountOptions($inputUri, $baseUri): void {
		$storage = $this->getTestStorage($inputUri);
		$this->assertEquals($baseUri, $storage->getBaseUri());
	}

	public function testIfTestReturnsTheValue(): void {
		$storage = $this->getTestStorage('https://remoteserver');
		$result = $storage->test();
		$this->assertSame(true, $result);
	}

	/**
	 * @param list<string> $methods
	 */
	private function getAvailabilityStorage(ExternalShareManager $manager, IUser $recipient, array $methods): Storage&\PHPUnit\Framework\MockObject\MockObject {
		$uri = 'https://remoteserver';
		$discoveryService = $this->createMock(IOCMDiscoveryService::class);
		$discoveryService->method('discover')
			->willReturn($this->createMock(IOCMProvider::class));
		$this->overwriteService(IOCMDiscoveryService::class, $discoveryService);

		return $this->getMockBuilder(Storage::class)
			->setConstructorArgs([[
				'cloudId' => new CloudId('testOwner@' . $uri, 'testOwner', $uri),
				'remote' => $uri,
				'owner' => 'testOwner',
				'mountpoint' => '/recipient/files/remoteshare',
				'token' => 'abcdef',
				'password' => '',
				'manager' => $manager,
				'certificateManager' => Server::get(ICertificateManager::class),
				'HttpClientService' => $this->createMock(IClientService::class),
				'recipient' => $recipient,
			]])
			->onlyMethods($methods)
			->getMock();
	}

	public function testTestDoesNotCheckAvailabilityWhenRootIsReachable(): void {
		$storage = $this->getAvailabilityStorage(
			$this->createMock(ExternalShareManager::class),
			$this->createMock(IUser::class),
			['stat', 'checkStorageAvailability'],
		);
		$storage->method('stat')->with('')->willReturn(['mtime' => 1]);
		$storage->expects($this->never())->method('checkStorageAvailability');

		$this->assertTrue($storage->test());
	}

	public static function unreachableRootProvider(): array {
		return [
			'404 on the root' => [null],
			'401 on the root' => [new StorageInvalidException('401')],
			'503 on the root' => [new StorageNotAvailableException('503')],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'unreachableRootProvider')]
	public function testTestChecksAvailabilityWhenRootIsUnreachable(?\Exception $statException): void {
		$storage = $this->getAvailabilityStorage(
			$this->createMock(ExternalShareManager::class),
			$this->createMock(IUser::class),
			['stat', 'checkStorageAvailability'],
		);
		if ($statException === null) {
			$storage->method('stat')->willReturn(false);
		} else {
			$storage->method('stat')->willThrowException($statException);
		}
		$storage->expects($this->once())->method('checkStorageAvailability');

		// share still exists on the remote: keep it, but unavailable
		$this->assertFalse($storage->test());
	}

	public static function removedShareProvider(): array {
		return [
			'share not found' => [new NotFoundException()],
			'access denied' => [new ForbiddenException('denied', false)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'removedShareProvider')]
	public function testTestRemovesShareThatNoLongerExistsOnRemote(\Exception $shareInfoException): void {
		$recipient = $this->createMock(IUser::class);
		$mountManager = $this->createMock(MountManager::class);
		$mountManager->expects($this->once())->method('removeMount')->with('/recipient/files/remoteshare');
		$manager = $this->createMock(ExternalShareManager::class);
		$manager->expects($this->once())
			->method('removeShare')
			->with($recipient, '/recipient/files/remoteshare')
			->willReturn(true);
		$manager->method('getMountManager')->willReturn($mountManager);

		$storage = $this->getAvailabilityStorage($manager, $recipient, ['stat', 'getShareInfo', 'testRemote']);
		$storage->method('stat')->willReturn(false);
		$storage->method('getShareInfo')->willThrowException($shareInfoException);
		$storage->method('testRemote')->willReturn(true);

		$this->expectException(StorageInvalidException::class);
		$storage->test();
	}

	public function testTestKeepsShareWhenRemoteIsNotNextcloud(): void {
		$manager = $this->createMock(ExternalShareManager::class);
		$manager->expects($this->never())->method('removeShare');

		$storage = $this->getAvailabilityStorage($manager, $this->createMock(IUser::class), ['stat', 'getShareInfo', 'testRemote']);
		$storage->method('stat')->willReturn(false);
		$storage->method('getShareInfo')->willThrowException(new NotFoundException());
		$storage->method('testRemote')->willReturn(false);

		$this->expectException(StorageNotAvailableException::class);
		$storage->test();
	}
}

/**
 * Dummy subclass to make it possible to access private members
 */
class TestSharingExternalStorage extends Storage {
	public function getBaseUri() {
		return $this->createBaseUri();
	}

	public function stat(string $path): array|false {
		if ($path === '') {
			return ['key' => 'value'];
		}
		return parent::stat($path);
	}
}
