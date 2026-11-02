<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\AppFramework\DependencyInjection;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\MiddlewareRegistration;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OC\AppFramework\DependencyInjection\DIContainer;
use OC\AppFramework\Http\Request;
use OC\AppFramework\Middleware\AdditionalScriptsMiddleware;
use OC\AppFramework\Middleware\Security\PasswordConfirmationMiddleware;
use OC\AppFramework\Middleware\Security\RateLimitingMiddleware;
use OC\AppFramework\Middleware\Security\SecurityMiddleware;
use OC\AppFramework\Middleware\Security\TokenScopeMiddleware;
use OC\FilesMetadata\Schema\MetadataSchemaRegistry;
use OCP\AppFramework\Middleware;
use OCP\AppFramework\QueryException;
use OCP\Files\Node;
use OCP\FilesMetadata\Schema\IMetadataSchemaManager;
use OCP\FilesMetadata\Schema\IMetadataSchemaProvider;
use OCP\FilesMetadata\Schema\MetadataField;
use OCP\FilesMetadata\Schema\MetadataFieldType;
use OCP\IConfig;
use OCP\IRequestId;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerExceptionInterface;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class DIContainerTest extends \Test\TestCase {
	private DIContainer&MockObject $container;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->container = $this->getMockBuilder(DIContainer::class)
			->onlyMethods([])
			->setConstructorArgs(['name'])
			->getMock();
	}

	public function testProvidesRequest(): void {
		$this->assertTrue($this->container->has('Request'));
	}

	public function testProvidesMiddlewareDispatcher(): void {
		$this->assertTrue($this->container->has('MiddlewareDispatcher'));
	}

	public function testProvidesAppName(): void {
		$this->assertTrue($this->container->has('AppName'));
		$this->assertTrue($this->container->has('appName'));
	}

	public function testAppNameIsSetCorrectly(): void {
		$this->assertEquals('name', $this->container->get('AppName'));
		$this->assertEquals('name', $this->container->get('appName'));
	}

	public function testProvidesMetadataSchemaManagerScopedToApp(): void {
		$field = new MetadataField('governance', 'label', MetadataFieldType::STRING, 'Label');
		$provider = $this->createMock(IMetadataSchemaProvider::class);
		$registry = $this->createMock(MetadataSchemaRegistry::class);
		$registry->method('getFields')->willReturn(['label' => $field]);
		$registry->method('getProvider')->with('label')->willReturn($provider);
		$this->container->registerService(MetadataSchemaRegistry::class, fn () => $registry);
		$node = $this->createMock(Node::class);
		$provider->expects($this->once())
			->method('canEdit')
			->with($field, $node, null, 'name')
			->willReturn(true);

		$manager = $this->container->get(IMetadataSchemaManager::class);

		$this->assertTrue($manager->canEdit('label', $node, null));
	}

	public function testMiddlewareDispatcherIncludesSecurityMiddleware(): void {
		$this->container->registerService('Request', fn () => new Request(
			['method' => 'GET'],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		));
		$dispatcher = $this->container->get('MiddlewareDispatcher');
		$middlewares = $dispatcher->getMiddlewares();

		$found = false;
		foreach ($middlewares as $middleware) {
			if ($middleware instanceof SecurityMiddleware) {
				$found = true;
			}
		}

		$this->assertTrue($found);
	}

	public function testTokenScopeMiddlewareRefusesPagesBeforeTheirListenersRun(): void {
		$this->container->registerService('Request', fn () => new Request(
			['method' => 'GET'],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		));
		$middlewares = $this->container->get('MiddlewareDispatcher')->getMiddlewares();
		$classes = array_map(get_class(...), $middlewares);

		// After-hooks run in reverse, so registering later means checking the page earlier
		$this->assertGreaterThan(
			array_search(AdditionalScriptsMiddleware::class, $classes, true),
			array_search(TokenScopeMiddleware::class, $classes, true),
		);
	}

	public function testTokenScopeMiddlewareRefusesRequestsBeforeTheyCountAgainstTheAccount(): void {
		$this->container->registerService('Request', fn () => new Request(
			['method' => 'GET'],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class)
		));
		$middlewares = $this->container->get('MiddlewareDispatcher')->getMiddlewares();
		$classes = array_map(get_class(...), $middlewares);

		$tokenScope = array_search(TokenScopeMiddleware::class, $classes, true);
		$this->assertLessThan(array_search(PasswordConfirmationMiddleware::class, $classes, true), $tokenScope);
		$this->assertLessThan(array_search(RateLimitingMiddleware::class, $classes, true), $tokenScope);
	}

	public function testMiddlewareDispatcherIncludesBootstrapMiddlewares(): void {
		$coordinator = $this->createMock(Coordinator::class);
		$this->container->registerService(Coordinator::class, fn () => $coordinator);
		$this->container->registerService('Request', fn () => $this->createMock(Request::class));
		$registrationContext = $this->createMock(RegistrationContext::class);
		$registrationContext->method('getMiddlewareRegistrations')
			->willReturn([
				new MiddlewareRegistration($this->container->get('appName'), 'foo', false),
				new MiddlewareRegistration('otherapp', 'bar', false),
			]);
		$this->container->registerService('foo', fn () => new class extends Middleware {
		});
		$this->container->registerService('bar', fn () => new class extends Middleware {
		});
		$coordinator->method('getRegistrationContext')->willReturn($registrationContext);

		$dispatcher = $this->container->get('MiddlewareDispatcher');

		$middlewares = $dispatcher->getMiddlewares();
		self::assertNotEmpty($middlewares);
		foreach ($middlewares as $middleware) {
			if ($middleware === $this->container->get('bar')) {
				$this->fail('Container must not register this middleware');
			}
			if ($middleware === $this->container->get('foo')) {
				// It is done
				return;
			}
		}
		$this->fail('Bootstrap registered middleware not found');
	}

	public function testMiddlewareDispatcherIncludesGlobalBootstrapMiddlewares(): void {
		$coordinator = $this->createMock(Coordinator::class);
		$this->container->registerService(Coordinator::class, fn () => $coordinator);
		$this->container->registerService('Request', fn () => $this->createMock(Request::class));
		$registrationContext = $this->createMock(RegistrationContext::class);
		$registrationContext->method('getMiddlewareRegistrations')
			->willReturn([
				new MiddlewareRegistration('otherapp', 'foo', true),
				new MiddlewareRegistration('otherapp', 'bar', false),
			]);
		$this->container->registerService('foo', fn () => new class extends Middleware {
		});
		$this->container->registerService('bar', fn () => new class extends Middleware {
		});
		$coordinator->method('getRegistrationContext')->willReturn($registrationContext);

		$dispatcher = $this->container->get('MiddlewareDispatcher');

		$middlewares = $dispatcher->getMiddlewares();
		self::assertNotEmpty($middlewares);
		foreach ($middlewares as $middleware) {
			if ($middleware === $this->container->get('bar')) {
				$this->fail('Container must not register this middleware');
			}
			if ($middleware === $this->container->get('foo')) {
				// It is done
				return;
			}
		}
		$this->fail('Bootstrap registered middleware not found');
	}

	public function testInvalidAppClass(): void {
		$this->expectException(ContainerExceptionInterface::class);
		$this->container->get('\OCA\Name\Foo');
	}
}
