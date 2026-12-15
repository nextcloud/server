<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\AppFramework\Http\Attributes;

use OC\AppFramework\Http\Attributes\FederationRateLimit;
use OCA\Federation\TrustedServers;
use OCP\IRequest;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\IIncomingSignedRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class FederationRateLimitTest extends TestCase {
	private IOCMDiscoveryService&MockObject $discoveryService;
	private TrustedServers&MockObject $trustedServers;
	private IRequest&MockObject $request;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->discoveryService = $this->createMock(IOCMDiscoveryService::class);
		$this->trustedServers = $this->createMock(TrustedServers::class);
		$this->request = $this->createMock(IRequest::class);
		$this->overwriteService(IOCMDiscoveryService::class, $this->discoveryService);
		$this->overwriteService(TrustedServers::class, $this->trustedServers);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->restoreAllServices();
		parent::tearDown();
	}

	public static function dataNoRemoteLookup(): array {
		return [
			'missing owner' => [null, false],
			'invalid owner' => ['not-a-cloud-id', false],
			'untrusted server' => ['alice@cloud.example.com', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataNoRemoteLookup')]
	public function testAppliesWithoutRemoteLookup(?string $owner, bool $isTrusted): void {
		$this->request->method('getParam')->with('owner')->willReturn($owner);
		$this->trustedServers->method('isTrustedServer')->willReturn($isTrusted);
		$this->discoveryService
			->expects($this->never())
			->method('getIncomingSignedRequest');

		$this->assertTrue((new FederationRateLimit(5, 1200))->shouldApply($this->request));
	}

	public function testSkippedForSignedRequestFromTrustedServer(): void {
		$this->request->method('getParam')->with('owner')->willReturn('alice@cloud.example.com');
		$this->trustedServers
			->method('isTrustedServer')
			->willReturnMap([
				['https://cloud.example.com', true],
				['cloud.example.com', true],
			]);
		$signedRequest = $this->createMock(IIncomingSignedRequest::class);
		$signedRequest->method('getOrigin')->willReturn('cloud.example.com');
		$this->discoveryService
			->expects($this->once())
			->method('getIncomingSignedRequest')
			->with('alice@cloud.example.com')
			->willReturn($signedRequest);

		$this->assertFalse((new FederationRateLimit(5, 1200))->shouldApply($this->request));
	}

	public function testAppliesForUnsignedRequestFromTrustedServer(): void {
		$this->request->method('getParam')->with('owner')->willReturn('alice@cloud.example.com');
		$this->trustedServers->method('isTrustedServer')->willReturn(true);
		$this->discoveryService
			->expects($this->once())
			->method('getIncomingSignedRequest')
			->willReturn(null);

		$this->assertTrue((new FederationRateLimit(5, 1200))->shouldApply($this->request));
	}
}
