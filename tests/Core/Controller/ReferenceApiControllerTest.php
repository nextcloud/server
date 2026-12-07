<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Controller;

use OC\AppFramework\Middleware\Security\BruteForceMiddleware;
use OC\AppFramework\Utility\ControllerMethodReflector;
use OC\Core\Controller\ReferenceApiController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\Collaboration\Reference\IReferenceManager;
use OCP\Collaboration\Reference\Reference;
use OCP\Collaboration\Reference\ReferenceLookupFailedException;
use OCP\IRequest;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReferenceApiControllerTest extends TestCase {
	public static function referenceEndpoints(): array {
		return [
			'extract' => ['extract', ['https://example.test/s/missing', true]],
			'extract public' => ['extractPublic', ['https://example.test/s/missing', 'page-token', true]],
			'resolve one' => ['resolveOne', ['https://example.test/s/missing']],
			'resolve one public' => ['resolveOnePublic', ['https://example.test/s/missing', 'page-token']],
			'resolve' => ['resolve', [['https://example.test/s/missing']]],
			'resolve public' => ['resolvePublic', [['https://example.test/s/missing'], 'page-token']],
		];
	}

	public static function batchEndpoints(): array {
		return [
			'extract' => ['extract', ['https://example.test/s/missing', true]],
			'extract public' => ['extractPublic', ['https://example.test/s/missing', 'page-token', true]],
			'resolve' => ['resolve', [['https://example.test/s/missing']]],
			'resolve public' => ['resolvePublic', [['https://example.test/s/missing'], 'page-token']],
		];
	}

	#[DataProvider('referenceEndpoints')]
	public function testFailedReferenceLookupReturnsThrottledNotFound(string $method, array $arguments): void {
		$manager = $this->createMock(IReferenceManager::class);
		$manager->method('extractReferences')->willReturn(['https://example.test/s/missing']);
		$manager->method('resolveReference')->willThrowException(new ReferenceLookupFailedException());
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('192.0.2.1');
		$controller = new ReferenceApiController('core', $request, $manager, null);
		$logger = $this->createMock(LoggerInterface::class);
		$reflector = new ControllerMethodReflector($logger);
		$reflector->reflect($controller, $method);
		$throttler = $this->createMock(IThrottler::class);
		$throttler->expects(self::once())
			->method('registerAttempt')
			->with('referenceResolution', '192.0.2.1', []);
		$middleware = new BruteForceMiddleware($reflector, $throttler, $request, $logger);

		$middleware->beforeController($controller, $method);
		$response = $controller->$method(...$arguments);
		$response = $middleware->afterController($controller, $method, $response);

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame([], $response->getData());
		self::assertTrue($response->isThrottled());
	}

	#[DataProvider('batchEndpoints')]
	public function testSuccessfulReferenceIsNotThrottled(string $method, array $arguments): void {
		$manager = $this->createMock(IReferenceManager::class);
		$manager->method('extractReferences')->willReturn(['https://example.test/s/missing']);
		$manager->method('resolveReference')->willReturn(new Reference('https://example.test/s/missing'));
		$controller = new ReferenceApiController('core', $this->createMock(IRequest::class), $manager, null);

		$response = $controller->$method(...$arguments);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertFalse($response->isThrottled());
		self::assertArrayHasKey('https://example.test/s/missing', $response->getData()['references']);
	}

	public function testOtherExceptionsAreNotMarkedAsFailedReferenceLookups(): void {
		$manager = $this->createMock(IReferenceManager::class);
		$manager->method('resolveReference')->willThrowException(new \RuntimeException('unexpected'));
		$controller = new ReferenceApiController('core', $this->createMock(IRequest::class), $manager, null);

		$this->expectException(\RuntimeException::class);
		$controller->resolveOne('https://example.test/s/missing');
	}

	public function testInaccessibleReferenceIsNotThrottled(): void {
		$reference = new Reference('https://example.test/resource');
		$reference->setAccessible(false);
		$manager = $this->createMock(IReferenceManager::class);
		$manager->method('resolveReference')->willReturn($reference);
		$controller = new ReferenceApiController('core', $this->createMock(IRequest::class), $manager, null);

		$response = $controller->resolve(['https://example.test/resource']);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertFalse($response->isThrottled());
		self::assertFalse($response->getData()['references']['https://example.test/resource']['accessible']);
	}

	public function testBatchWithFailedReferenceLookupIsRejected(): void {
		$manager = $this->createMock(IReferenceManager::class);
		$manager->method('resolveReference')->willReturnCallback(static function (string $reference): Reference {
			if ($reference === 'missing') {
				throw new ReferenceLookupFailedException();
			}
			return new Reference($reference);
		});
		$controller = new ReferenceApiController('core', $this->createMock(IRequest::class), $manager, null);

		$response = $controller->resolve(['valid', 'missing'], 2);

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertTrue($response->isThrottled());
		self::assertSame([], $response->getData());
	}

	public function testExtractWithoutResolvingDoesNotCountALookup(): void {
		$manager = $this->createMock(IReferenceManager::class);
		$manager->method('extractReferences')->willReturn(['https://example.test/s/missing']);
		$manager->expects(self::never())->method('resolveReference');
		$controller = new ReferenceApiController('core', $this->createMock(IRequest::class), $manager, null);

		$response = $controller->extract('https://example.test/s/missing');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertFalse($response->isThrottled());
		self::assertSame(['references' => ['https://example.test/s/missing' => null]], $response->getData());
	}

	public function testReachingBruteForceMaximumReturnsTooManyRequests(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('192.0.2.1');
		$request->method('getFormat')->willReturn('json');
		$controller = $this->getMockBuilder(ReferenceApiController::class)
			->setConstructorArgs(['core', $request, $this->createMock(IReferenceManager::class), null])
			->onlyMethods(['buildResponse'])
			->getMock();
		$controller->method('buildResponse')->willReturnCallback(static fn (DataResponse $response): DataResponse => $response);
		$logger = $this->createMock(LoggerInterface::class);
		$reflector = new ControllerMethodReflector($logger);
		$reflector->reflect($controller, 'resolveOne');
		$throttler = $this->createMock(IThrottler::class);
		$throttler->method('sleepDelayOrThrowOnMax')->willThrowException(new MaxDelayReached());
		$middleware = new BruteForceMiddleware($reflector, $throttler, $request, $logger);
		$response = new DataResponse([], Http::STATUS_NOT_FOUND);
		$response->throttle();

		$result = $middleware->afterController($controller, 'resolveOne', $response);

		self::assertSame(Http::STATUS_TOO_MANY_REQUESTS, $result->getStatus());
	}
}
