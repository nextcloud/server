<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Tests\OCM;

use OC\OCM\OCMSignatoryManager;
use OCA\FederatedFileSharing\OCM\StandardNotifier;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\ISignatureManager;
use OCP\Security\Signature\Model\Signatory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class StandardNotifierTest extends TestCase {
	private IOCMDiscoveryService&MockObject $discoveryService;
	private IAppConfig&MockObject $appConfig;
	private StandardNotifier $notifier;

	protected function setUp(): void {
		parent::setUp();

		$this->discoveryService = $this->createMock(IOCMDiscoveryService::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$signatureManager = $this->createMock(ISignatureManager::class);
		$signatureManager->method('extractIdentityFromUri')->willReturnCallback(Signatory::extractIdentityFromUri(...));
		$signatory = new Signatory(true);
		$signatory->setKeyId('https://local.example:8443/ocm#signature');
		$signatoryManager = $this->createMock(OCMSignatoryManager::class);
		$signatoryManager->method('getLocalSignatory')->willReturn($signatory);

		$this->notifier = new StandardNotifier(
			$this->discoveryService,
			$signatureManager,
			$signatoryManager,
			$this->appConfig,
			$this->createMock(IConfig::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function send(?array $permissions = null): bool {
		return $this->notifier->send('https://remote.example', 'SHARE_UNSHARED', 'folder', '42', 'gone', $permissions);
	}

	public static function dataBody(): array {
		return [
			[null, ['providerId' => '42']],
			[['read', 'update'], ['providerId' => '42', 'permissions' => ['read', 'update']]],
		];
	}

	#[DataProvider('dataBody')]
	public function testBody(?array $permissions, array $file): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(201);
		$this->discoveryService->expects($this->once())
			->method('requestRemoteOcmEndpoint')
			->with(null, 'https://remote.example', '/notifications', [
				'notificationType' => 'SHARE_UNSHARED',
				'resourceType' => 'folder',
				'notification' => ['message' => 'gone', 'file' => $file],
				'senderDomain' => 'local.example:8443',
			], 'post')
			->willReturn($response);

		$this->assertTrue($this->send($permissions));
	}

	public function testRefused(): void {
		$this->discoveryService->method('requestRemoteOcmEndpoint')->willThrowException(new OCMProviderException('501'));

		$this->assertFalse($this->send());
	}

	public function testNothingIsSentWithoutSignature(): void {
		$this->appConfig->method('getValueBool')->willReturn(true);
		$this->discoveryService->expects($this->never())->method('requestRemoteOcmEndpoint');

		$this->assertFalse($this->send());
	}
}
