<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\OCM;

use OC\AppFramework\Bootstrap\RegistrationContext;
use OC\OCM\OCMDiscoveryService;
use OC\Security\Signature\Rfc9421\ContentDigest;
use OCA\CloudFederationAPI\Controller\OCMRequestController;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\OCM\Events\LocalOCMDiscoveryEvent;
use OCP\OCM\Events\OCMEndpointRequestEvent;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Test\OCM\Listeners\LocalOCMDiscoveryTestEvent;
use Test\OCM\Listeners\OCMEndpointRequestTestEvent;
use Test\TestCase;

class DiscoveryServiceTest extends TestCase {
	private LoggerInterface $logger;
	private RegistrationContext $context;
	private IEventDispatcher $dispatcher;
	private OCMDiscoveryService $discoveryService;
	private IConfig $config;
	private OCMRequestController $requestController;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->context = Server::get(RegistrationContext::class);
		$this->dispatcher = Server::get(IEventDispatcher::class);
		$this->discoveryService = Server::get(OCMDiscoveryService::class);
		$this->config = Server::get(IConfig::class);

		// reset $localProvider value between tests
		$reflection = new ReflectionClass($this->discoveryService);
		$localProvider = $reflection->getProperty('localProvider');
		$localProvider->setValue($this->discoveryService, null);

		$this->requestController = Server::get(OCMRequestController::class);
	}

	public static function dataTestOCMRequest(): array {
		return [
			['/inexistant-path/', 404, null],
			['/ocm-capability-test/', 404, null],
			['/ocm-capability-test/get', 200,
				[
					'capability' => 'ocm-capability-test',
					'path' => '/get',
					'args' => ['get'],
					'totalArgs' => 1,
					'typedArgs' => ['get'],
				]
			],
			['/ocm-capability-test/get/10/', 200,
				[
					'capability' => 'ocm-capability-test',
					'path' => '/get/10',
					'args' => ['get', '10'],
					'totalArgs' => 2,
					'typedArgs' => ['get', '10'],
				]
			],
			['/ocm-capability-test/get/random/10/', 200,
				[
					'capability' => 'ocm-capability-test',
					'path' => '/get/random/10',
					'args' => ['get', 'random', '10'],
					'totalArgs' => 3,
					'typedArgs' => ['get', 'random', 10],
				]
			],
			['/ocm-capability-test/get/random/10/1', 200,
				[
					'capability' => 'ocm-capability-test',
					'path' => '/get/random/10/1',
					'args' => ['get', 'random', '10', '1'],
					'totalArgs' => 4,
					'typedArgs' => ['get', 'random', 10, true],
				]
			],
			['/ocm-capability-test/get/random/10/true', 200,
				[
					'capability' => 'ocm-capability-test',
					'path' => '/get/random/10/true',
					'args' => ['get', 'random', '10', 'true'],
					'totalArgs' => 4,
					'typedArgs' => ['get', 'random', 10, true],
				]
			],
			['/ocm-capability-test/get/random/10/true/42', 200,
				[
					'capability' => 'ocm-capability-test',
					'path' => '/get/random/10/true/42',
					'args' => ['get', 'random', '10', 'true', '42'],
					'totalArgs' => 5,
					'typedArgs' => ['get', 'random', 10, true, 42],
				]
			],
		];
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestOCMRequest')]
	public function testOCMRequest(string $path, int $expectedStatus, ?array $expectedResult): void {
		$this->context->for('ocm-request-app')->registerEventListener(OCMEndpointRequestEvent::class, OCMEndpointRequestTestEvent::class);
		$this->context->delegateEventListenerRegistrations($this->dispatcher);

		$response = $this->requestController->manageOCMRequests($path);
		$this->assertSame($expectedStatus, $response->getStatus());
		if ($expectedResult !== null) {
			$this->assertSame($expectedResult, $response->getData());
		}
	}

	#[Group('DB')]
	#[\PHPUnit\Framework\Attributes\TestWith([true])]
	#[\PHPUnit\Framework\Attributes\TestWith([false])]
	public function testLocalBaseCapability(bool $fullDetails): void {
		$local = $this->discoveryService->getLocalOCMProvider($fullDetails);
		$this->assertEmpty(array_diff(['notifications', 'shares', 'exchange-token', 'protocol-object'], $local->getCapabilities()->toArray()));
	}

	#[Group('DB')]
	public function testLocalCapabilitiesAdvertiseHttpSigByDefault(): void {
		// `http-sig` is the OCM-spec flag signalling RFC 9421 support backed
		// by the JWK Set published at the URL in `jwksUri`. Advertised
		// whenever signing is not disabled outright.
		$local = $this->discoveryService->getLocalOCMProvider();
		$this->assertTrue($local->hasCapability('http-sig'));
	}

	#[Group('DB')]
	public function testLocalDiscoveryAdvertisesJwksUri(): void {
		// scheme follows the instance base URL
		$local = $this->discoveryService->getLocalOCMProvider();
		$jwksUri = $local->getJwksUri();
		$baseUrl = Server::get(IURLGenerator::class)->getBaseUrl();
		$expectedScheme = str_starts_with($baseUrl, 'http://') ? 'http://' : 'https://';
		$this->assertStringStartsWith($expectedScheme, $jwksUri);
		$this->assertStringContainsString('cloud_federation_api/api/v1/jwks', $jwksUri);
	}

	#[Group('DB')]
	public function testCreateSignedResponse(): void {
		Server::get(IAppConfig::class)->deleteKey('core', 'ocm_jwks_slot_active');

		$request = $this->createMock(IRequest::class);
		$requestHeaders = [
			'signature-input' => 'ocm=("@method");created=1;keyid="remote";nonce="nonce-1";tag="ocm"',
			'signature' => 'ocm=:' . base64_encode(random_bytes(64)) . ':',
		];
		$request->method('getHeader')
			->willReturnCallback(static fn (string $name) => $requestHeaders[strtolower($name)] ?? '');
		$request->method('getMethod')->willReturn('GET');
		$request->method('getServerProtocol')->willReturn('https');
		$request->method('getServerHost')->willReturn('cloud.example.org');
		$request->method('getRequestUri')->willReturn('/ocm/mls-key-packages?userId=alice');
		$incoming = $this->createMock(IIncomingSignedRequest::class);
		$incoming->method('getRequest')->willReturn($request);

		$response = $this->discoveryService->createSignedResponse(
			$incoming,
			'{"keyPackages":[]}',
		);
		$headers = $response->getHeaders();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('{"keyPackages":[]}', $response->render());
		$this->assertSame(
			ContentDigest::compute('{"keyPackages":[]}', ContentDigest::ALGO_SHA256),
			$headers['Content-Digest'],
		);
		$this->assertSame('application/json; charset=utf-8', $headers['Content-Type']);
		$this->assertArrayHasKey('Signature-Input', $headers);
		$this->assertArrayHasKey('Signature', $headers);
		$this->assertStringContainsString('"signature-input";key="ocm";req', $headers['Signature-Input']);
		$this->assertStringContainsString('"signature";key="ocm";req', $headers['Signature-Input']);
	}

	#[Group('DB')]
	public function testLocalAddedCapability(): void {
		$this->context->for('ocm-capability-app')->registerEventListener(LocalOCMDiscoveryEvent::class, LocalOCMDiscoveryTestEvent::class);
		$this->context->delegateEventListenerRegistrations($this->dispatcher);
		$local = $this->discoveryService->getLocalOCMProvider();
		$this->assertEmpty(array_diff(['notifications', 'shares', 'exchange-token', 'protocol-object', 'ocm-capability-test'], $local->getCapabilities()->toArray()));
	}

}
