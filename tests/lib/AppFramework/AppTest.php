<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\AppFramework;

use OC\AppFramework\App;
use OC\AppFramework\DependencyInjection\DIContainer;
use OC\AppFramework\Http\Dispatcher;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ISession;
use Psr\Log\LoggerInterface;

function rrmdir($directory) {
	$files = array_diff(scandir($directory), ['.','..']);
	foreach ($files as $file) {
		if (is_dir($directory . '/' . $file)) {
			rrmdir($directory . '/' . $file);
		} else {
			unlink($directory . '/' . $file);
		}
	}
	return rmdir($directory);
}

class AppTest extends \Test\TestCase {
	private DIContainer $container;
	private $io;
	private $api;
	private $controller;
	private $dispatcher;
	private $params;
	private $headers;
	private $output;
	private $controllerName;
	private $controllerMethod;
	private $appPath;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->container = new DIContainer('test', []);
		$this->controller = $this->createMock(Controller::class);
		$this->dispatcher = $this->createMock(Dispatcher::class);
		$this->io = $this->createMock(IOutput::class);

		$this->headers = ['key' => 'value'];
		$this->output = 'hi';
		$this->controllerName = 'Controller';
		$this->controllerMethod = 'method';

		$this->container->setInInternalContainer($this->controllerName, $this->controller);
		$this->container->setInInternalContainer(Dispatcher::class, $this->dispatcher);
		$this->container->setInInternalContainer(IOutput::class, $this->io);
		$this->container->registerParameter('urlParams', ['_route' => 'not-profiler']);

		$this->appPath = __DIR__ . '/../../../apps/namespacetestapp';
		$infoXmlPath = $this->appPath . '/appinfo/info.xml';
		mkdir($this->appPath . '/appinfo', 0777, true);

		$xml = '<?xml version="1.0" encoding="UTF-8"?>'
		. '<info>'
			. '<id>namespacetestapp</id>'
			. '<namespace>NameSpaceTestApp</namespace>'
		. '</info>';
		file_put_contents($infoXmlPath, $xml);
	}

	public function testControllerNameAndMethodAreBeingPassed(): void {
		$return = ['HTTP/2.0 200 OK', [], [], null, new Response()];
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->with($this->equalTo($this->controller),
				$this->equalTo($this->controllerMethod))
			->willReturn($return);

		$this->io->expects($this->never())
			->method('setOutput');

		App::main($this->controllerName, $this->controllerMethod,
			$this->container);
	}

	public function testRequestIsNotFinishedEarlyByDefault(): void {
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->willReturn(['HTTP/2.0 200 OK', [], [], $this->output, new Response()]);

		$this->io->expects($this->never())
			->method('finishRequest');

		App::main($this->controllerName, $this->controllerMethod, $this->container, []);
	}

	public function testRequestIsFinishedEarlyWhenTheResponseAsksForIt(): void {
		$response = new Response();
		$response->setFlushEarly(true);

		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->willReturn(['HTTP/2.0 200 OK', [], [], $this->output, $response]);

		$session = $this->createMock(ISession::class);
		$session->expects($this->once())
			->method('close');
		$this->container->setInInternalContainer(ISession::class, $session);

		$connection = $this->createMock(IDBConnection::class);
		$connection->method('inTransaction')
			->willReturn(false);
		$this->container->setInInternalContainer(IDBConnection::class, $connection);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())
			->method('warning');
		$this->container->setInInternalContainer(LoggerInterface::class, $logger);

		$this->io->expects($this->once())
			->method('finishRequest');

		App::main($this->controllerName, $this->controllerMethod, $this->container, []);
	}

	public function testRequestIsNotFinishedEarlyWhenDisabledByTheAdmin(): void {
		$response = new Response();
		$response->setFlushEarly(true);

		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->willReturn(['HTTP/2.0 200 OK', [], [], $this->output, $response]);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')
			->with('flush_response_early', true)
			->willReturn(false);
		$this->container->setInInternalContainer(IConfig::class, $config);

		$this->io->expects($this->never())
			->method('finishRequest');

		App::main($this->controllerName, $this->controllerMethod, $this->container, []);
	}

	public function testOpenTransactionIsLoggedWhenFinishingEarly(): void {
		$response = new Response();
		$response->setFlushEarly(true);

		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->willReturn(['HTTP/2.0 200 OK', [], [], $this->output, $response]);

		$this->container->setInInternalContainer(ISession::class, $this->createMock(ISession::class));

		$connection = $this->createMock(IDBConnection::class);
		$connection->method('inTransaction')
			->willReturn(true);
		$this->container->setInInternalContainer(IDBConnection::class, $connection);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning');
		$this->container->setInInternalContainer(LoggerInterface::class, $logger);

		$this->io->expects($this->once())
			->method('finishRequest');

		App::main($this->controllerName, $this->controllerMethod, $this->container, []);
	}

	public function testBuildAppNamespace(): void {
		$ns = App::buildAppNamespace('someapp');
		$this->assertEquals('OCA\Someapp', $ns);
	}

	public function testBuildAppNamespaceCore(): void {
		$ns = App::buildAppNamespace('someapp', 'OC\\');
		$this->assertEquals('OC\Someapp', $ns);
	}

	public function testBuildAppNamespaceInfoXml(): void {
		$ns = App::buildAppNamespace('namespacetestapp', 'OCA\\');
		$this->assertEquals('OCA\NameSpaceTestApp', $ns);
	}

	#[\Override]
	protected function tearDown(): void {
		rrmdir($this->appPath);
		parent::tearDown();
	}

	public function testOutputIsPrinted(): void {
		$return = ['HTTP/2.0 200 OK', [], [], $this->output, new Response()];
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->with($this->equalTo($this->controller),
				$this->equalTo($this->controllerMethod))
			->willReturn($return);
		$this->io->expects($this->once())
			->method('setOutput')
			->with($this->equalTo($this->output));
		App::main($this->controllerName, $this->controllerMethod, $this->container, []);
	}

	public static function dataNoOutput(): array {
		return [
			['HTTP/2.0 204 No content'],
			['HTTP/2.0 304 Not modified'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataNoOutput')]
	public function testNoOutput(string $statusCode): void {
		$return = [$statusCode, [], [], $this->output, new Response()];
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->with($this->equalTo($this->controller),
				$this->equalTo($this->controllerMethod))
			->willReturn($return);
		$this->io->expects($this->once())
			->method('setHeader')
			->with($this->equalTo($statusCode));
		$this->io->expects($this->never())
			->method('setOutput');
		App::main($this->controllerName, $this->controllerMethod, $this->container, []);
	}

	public function testCallbackIsCalled(): void {
		// The dispatcher always hands back a Response, not a bare ICallbackResponse
		$mock = $this->getMockBuilder(StreamResponse::class)
			->disableOriginalConstructor()
			->getMock();

		$return = ['HTTP/2.0 200 OK', [], [], $this->output, $mock];
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->with($this->equalTo($this->controller),
				$this->equalTo($this->controllerMethod))
			->willReturn($return);
		$mock->expects($this->once())
			->method('callback');
		App::main($this->controllerName, $this->controllerMethod, $this->container, []);
	}

	public function testCoreApp(): void {
		self::invokePrivate($this->container, 'appName', ['core']);
		$this->container->setInInternalContainer('OC\Core\Controller\Foo', $this->controller);
		$this->container->registerParameter('urlParams', ['_route' => 'not-profiler']);

		$return = ['HTTP/2.0 200 OK', [], [], null, new Response()];
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->with($this->equalTo($this->controller),
				$this->equalTo($this->controllerMethod))
			->willReturn($return);

		$this->io->expects($this->never())
			->method('setOutput');

		App::main('Foo', $this->controllerMethod, $this->container);
	}

	public function testSettingsApp(): void {
		self::invokePrivate($this->container, 'appName', ['settings']);
		$this->container->setInInternalContainer('OCA\Settings\Controller\Foo', $this->controller);
		$this->container->registerParameter('urlParams', ['_route' => 'not-profiler']);

		$return = ['HTTP/2.0 200 OK', [], [], null, new Response()];
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->with($this->equalTo($this->controller),
				$this->equalTo($this->controllerMethod))
			->willReturn($return);

		$this->io->expects($this->never())
			->method('setOutput');

		App::main('Foo', $this->controllerMethod, $this->container);
	}

	public function testApp(): void {
		self::invokePrivate($this->container, 'appName', ['bar']);
		$this->container->setInInternalContainer('OCA\Bar\Controller\Foo', $this->controller);
		$this->container->registerParameter('urlParams', ['_route' => 'not-profiler']);

		$return = ['HTTP/2.0 200 OK', [], [], null, new Response()];
		$this->dispatcher->expects($this->once())
			->method('dispatch')
			->with($this->equalTo($this->controller),
				$this->equalTo($this->controllerMethod))
			->willReturn($return);

		$this->io->expects($this->never())
			->method('setOutput');

		App::main('Foo', $this->controllerMethod, $this->container);
	}
}
